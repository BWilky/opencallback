<?php
namespace FreePBX\modules\Opencallback;

use FreePBX\modules\Opencallback\Sms\Factory;

/**
 * The background service: listens to Asterisk, feeds the engine, starts call backs, fetches replies.
 * Run with "fwconsole opencallback daemon"; "fwconsole opencallback start" puts it in the background.
 */
class Daemon implements PbxInterface
{
    /** Only these events are asked of Asterisk. */
    const EVENTS = [
        'Event: QueueCallerJoin', 'Event: QueueCallerLeave', 'Event: QueueCallerAbandon', 'Event: AgentConnect',
        'Event: OriginateResponse', 'Event: QueueParams', 'Event: QueueMember', 'Event: QueueEntry',
        'Event: QueueStatusComplete',
    ];
    const SYNC_SECONDS = 3;

    private $conf;
    private $logFile;
    private $clock;
    private $ami;
    private $pdo;
    private $store;
    private $engine;
    private $texter;
    private $settingsHash = '';
    private $settings = [];
    private $stop = false;
    /** ActionID of a QueueStatus => queue => [callers, members] */
    private $collecting = [];
    private $last = ['sync' => 0, 'tick' => 0, 'beat' => 0, 'settings' => 0, 'poll' => 0, 'delivery' => 0, 'clean' => 0,
        'ami' => 0];
    private $startedAt;

    /**
     * @param array  $conf    FreePBX's settings: AMPDB*, ASTMANAGERHOST, ASTMANAGERPORT, AMPMGRUSER, AMPMGRPASS
     * @param string $logFile where to write the log; '' for the screen
     */
    public function __construct(array $conf, $logFile = '')
    {
        $this->conf = $conf;
        $this->logFile = $logFile;
        $this->clock = new SystemClock();
        $this->startedAt = time();
    }

    public function log($message)
    {
        $line = date('Y-m-d H:i:s') . ' ' . $message . "\n";
        if ($this->logFile === '') {
            echo $line;
            return;
        }
        if (@filesize($this->logFile) > 5 * 1024 * 1024) {
            @rename($this->logFile, $this->logFile . '.1');
        }
        @file_put_contents($this->logFile, $line, FILE_APPEND);
    }

    public function stop()
    {
        $this->stop = true;
    }

    /** Is this a dropped database connection (as opposed to a statement the database refused)? */
    public static function connectionLost(\PDOException $e)
    {
        $code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
        return in_array($code, [2002, 2003, 2006, 2013, 1053, 1040], true)
            || stripos($e->getMessage(), 'gone away') !== false
            || stripos($e->getMessage(), 'Lost connection') !== false
            || stripos($e->getMessage(), "Can't connect") !== false
            || stripos($e->getMessage(), 'Connection refused') !== false
            || stripos($e->getMessage(), 'No such file or directory') !== false;
    }

    private function connectDb()
    {
        $c = $this->conf;
        $where = !empty($c['AMPDBSOCK']) ? 'unix_socket=' . $c['AMPDBSOCK']
            : 'host=' . ($c['AMPDBHOST'] ?? 'localhost') . ';port=' . (!empty($c['AMPDBPORT']) ? $c['AMPDBPORT'] : 3306);
        $this->pdo = new \PDO('mysql:' . $where . ';dbname=' . $c['AMPDBNAME'] . ';charset=utf8mb4', $c['AMPDBUSER'], $c['AMPDBPASS'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->store = new Store($this->pdo, $this->clock);
        $this->texter = new Texter($this->store, null, $this->clock);
        $this->engine = new Engine($this->store, $this, $this->texter, $this->clock, [$this, 'log']);
        $this->settingsHash = '';
        $this->loadSettings();
    }

    private function loadSettings()
    {
        $all = $this->store->settings();
        unset($all['daemon_heartbeat'], $all['daemon_started'], $all['daemon_pid'], $all['daemon_ami']);
        $hash = md5(json_encode($all));
        if ($hash !== $this->settingsHash) {
            $this->settingsHash = $hash;
            $this->settings = $all;
            $provider = Factory::make($all);
            $this->texter->setProvider($provider);
            $this->log('settings loaded; texts: ' . ($provider ? $provider->name() : 'not set up'));
        }
    }

    private function connectAmi()
    {
        $c = $this->conf;
        $this->ami = new Ami($c['ASTMANAGERHOST'] ?? '127.0.0.1', $c['ASTMANAGERPORT'] ?? 5038, $c['AMPMGRUSER'], $c['AMPMGRPASS']);
        if ($this->ami->connect(self::EVENTS)) {
            $this->log('connected to Asterisk');
            $this->collecting = [];
            $this->last['sync'] = 0;
            return true;
        }
        $this->log('Asterisk: ' . $this->ami->error);
        return false;
    }

    public function run()
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, [$this, 'stop']);
            pcntl_signal(SIGINT, [$this, 'stop']);
        }
        $this->log('service starting, pid ' . getmypid());
        while (!$this->stop) {
            try {
                if (!$this->pdo) {
                    $this->connectDb();
                    $this->store->setSetting('daemon_started', (string) time());
                    $this->store->setSetting('daemon_pid', (string) getmypid());
                }
                $this->round();
            } catch (\PDOException $e) {
                if (self::connectionLost($e)) {
                    $this->log('database: ' . $e->getMessage() . '; reconnecting');
                    $this->pdo = null;
                    sleep(2);
                } else {
                    // A statement the database refused. Keep the connection and what is known of the queues.
                    $this->log('database refused a statement: ' . $e->getMessage());
                    sleep(1);
                }
            } catch (\Throwable $e) {
                $this->log('error: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
                sleep(1);
            }
        }
        try {
            if ($this->store) {
                $this->store->setSetting('daemon_heartbeat', '0');
            }
        } catch (\Throwable $e) {
        }
        $this->log('service stopped');
    }

    /** One pass of the loop: about half a second. */
    private function round()
    {
        $now = time();
        if (!$this->ami || !$this->ami->connected()) {
            if ($now - $this->last['ami'] >= 5) {
                $this->last['ami'] = $now;
                $this->connectAmi();
            }
            if (!$this->ami || !$this->ami->connected()) {
                usleep(500000);
            }
        }
        if ($this->ami && $this->ami->connected()) {
            foreach ($this->ami->read(0.5) as $m) {
                try {
                    $this->dispatch($m);
                } catch (\PDOException $e) {
                    if (self::connectionLost($e)) {
                        throw $e;
                    }
                    $this->log('could not record ' . ($m['Event'] ?? 'an answer') . ': ' . $e->getMessage());
                }
            }
            if ($now - $this->last['sync'] >= self::SYNC_SECONDS) {
                $this->last['sync'] = $now;
                $id = $this->ami->send(['Action' => 'QueueStatus']);
                if ($id) {
                    $this->collecting = [$id => []];
                }
            }
        }
        if ($now - $this->last['settings'] >= 10) {
            $this->last['settings'] = $now;
            $this->loadSettings();
        }
        if ($now !== $this->last['tick']) {
            $this->last['tick'] = $now;
            $this->engine->tick();
        }
        if ($now - $this->last['beat'] >= 5) {
            $this->last['beat'] = $now;
            $this->store->setSetting('daemon_heartbeat', (string) $now);
            $this->store->setSetting('daemon_ami', ($this->ami && $this->ami->connected()) ? '1' : '0');
        }
        $pollEvery = max(3, (int) ($this->settings['poll_seconds'] ?? 5));
        if (($this->settings['inbound_mode'] ?? 'poll') === 'poll' && $now - $this->last['poll'] >= $pollEvery) {
            $this->last['poll'] = $now;
            $this->fetchReplies($now);
        }
        if ($now - $this->last['delivery'] >= 10) {
            $this->last['delivery'] = $now;
            $this->texter->checkDeliveries();
        }
        if ($now - $this->last['clean'] >= 3600) {
            $this->last['clean'] = $now;
            $this->engine->cleanUp();
            $this->removeOldRecordings();
        }
    }

    /** Callers' recorded names are only needed until they are called back. */
    private function removeOldRecordings()
    {
        $dir = rtrim($this->conf['ASTSPOOLDIR'] ?? '/var/spool/asterisk', '/') . '/opencallback';
        foreach (glob($dir . '/*.wav') ?: [] as $file) {
            if (filemtime($file) < time() - 2 * 86400) {
                @unlink($file);
            }
        }
    }

    /** Ask the provider for replies, but only while someone could be replying. */
    private function fetchReplies($now)
    {
        $provider = Factory::make($this->settings);
        $to = ($this->settings['sms_inbound'] ?? '') !== '' ? $this->settings['sms_inbound'] : ($this->settings['sms_from'] ?? '');
        if (!$provider || $to === '' || strncmp($to, 'MG', 2) === 0 || !$this->store->activeCalls()) {
            return;
        }
        try {
            foreach ($provider->fetchInbound($to, max($this->startedAt - 60, $now - 1800)) as $m) {
                if ($this->store->inboxAdd($m['sid'], $m['from'], $m['to'], $m['body'], $m['at'])) {
                    $this->log('reply from ' . $m['from']);
                }
            }
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->log('fetching replies failed: ' . $e->getMessage());
        }
    }

    private function dispatch(array $m)
    {
        $event = $m['Event'] ?? '';
        $id = $m['ActionID'] ?? '';
        if ($event === '') {
            if (($m['Response'] ?? '') === 'Error' && preg_match('/^ocbcall-(\d+)-(\d+)$/', $id, $x)) {
                $this->log('call back ' . $x[1] . ' refused by Asterisk: ' . ($m['Message'] ?? ''));
                $this->engine->onOriginateResponse((int) $x[1], (int) $x[2], false, '0');
            }
            return;
        }
        switch ($event) {
            case 'QueueCallerJoin':
                $this->engine->onCallerJoin($m['Queue'], $m['Uniqueid'], (int) ($m['Position'] ?? 1), $m['CallerIDNum'] ?? '',
                    self::name($m['CallerIDName'] ?? ''), $m['Channel'] ?? '');
                break;
            case 'QueueCallerLeave':
                $this->engine->onCallerLeave($m['Queue'], $m['Uniqueid']);
                break;
            case 'QueueCallerAbandon':
                $this->engine->onCallerAbandon($m['Queue'], $m['Uniqueid']);
                break;
            case 'AgentConnect':
                $this->engine->onAgentConnect($m['Queue'], $m['Uniqueid'], $m['MemberName'] ?? ($m['Interface'] ?? ''));
                break;
            case 'OriginateResponse':
                if (preg_match('/^ocbcall-(\d+)-(\d+)$/', $id, $x)) {
                    $this->engine->onOriginateResponse((int) $x[1], (int) $x[2], ($m['Response'] ?? '') === 'Success', $m['Reason'] ?? '');
                }
                break;
            case 'QueueParams':
                if (isset($this->collecting[$id])) {
                    $this->collecting[$id][$m['Queue']] = ['callers' => [], 'members' => []];
                }
                break;
            case 'QueueMember':
                if (isset($this->collecting[$id][$m['Queue']])) {
                    $this->collecting[$id][$m['Queue']]['members'][] = ['status' => (int) ($m['Status'] ?? 0),
                        'paused' => ($m['Paused'] ?? '0') === '1', 'incall' => ($m['InCall'] ?? '0') === '1'];
                }
                break;
            case 'QueueEntry':
                if (isset($this->collecting[$id][$m['Queue']])) {
                    $this->collecting[$id][$m['Queue']]['callers'][] = ['uniqueid' => $m['Uniqueid'],
                        'position' => (int) ($m['Position'] ?? 0), 'wait' => (int) ($m['Wait'] ?? 0),
                        'cidnum' => $m['CallerIDNum'] ?? '', 'cidname' => self::name($m['CallerIDName'] ?? ''),
                        'channel' => $m['Channel'] ?? '', 'priority' => (int) ($m['Priority'] ?? 0)];
                }
                break;
            case 'QueueStatusComplete':
                if (isset($this->collecting[$id])) {
                    foreach ($this->collecting[$id] as $queue => $q) {
                        $this->engine->syncQueue($queue, $q['callers'], $q['members']);
                    }
                    unset($this->collecting[$id]);
                }
                break;
        }
    }

    private static function name($name)
    {
        return ($name === 'unknown' || $name === '<unknown>') ? '' : $name;
    }

    /** Split "Name <number>" (or just a number) into [name, number]. */
    public static function splitCallerId($cid)
    {
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]*)>\s*$/', (string) $cid, $m)) {
            return [trim($m[1]), preg_replace('/[^0-9+*#]/', '', $m[2])];
        }
        $digits = preg_replace('/[^0-9+*#]/', '', (string) $cid);
        return $digits !== '' && $digits === preg_replace('/[\s().-]/', '', (string) $cid) ? ['', $digits] : [trim((string) $cid), ''];
    }

    public function originate(array $call)
    {
        if (!$this->ami || !$this->ami->connected()) {
            return false;
        }
        list($name, $number) = self::splitCallerId($call['cid']);
        $session = (int) $call['session'];
        $dial = preg_replace('/[^0-9+*#]/', '', (string) $call['dial']);
        $context = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $call['context']);
        if ($dial === '') {
            return false;
        }
        $id = $this->ami->send([
            'Action' => 'Originate',
            'ActionID' => 'ocbcall-' . $session . '-' . (int) $call['attempt'],
            'Channel' => 'Local/' . $session . '@ocb-dial/n',
            'Context' => 'ocb-answered',
            'Exten' => (string) $session,
            'Priority' => '1',
            'Timeout' => (string) (max(5, (int) $call['timeout']) * 1000),
            'CallerID' => ($name !== '' ? '"' . $name . '" ' : '') . '<' . $number . '>',
            'Async' => 'true',
            'Variable' => [
                '__OCB_SESSION=' . $session,
                '__OCB_DIAL=' . $dial,
                '__OCB_CONTEXT=' . ($context !== '' ? $context : 'from-internal'),
                '__OCB_CIDNUM=' . $number,
                '__OCB_CIDNAME=' . $name,
            ],
        ]);
        $this->log('call back ' . $session . ' try ' . $call['attempt'] . ': dialling ' . $dial);
        return $id !== null;
    }

    /**
     * Speak a place into a waiting caller's ear. A short-lived pair of channels does it: one end
     * (ocb-spy) whispers to the caller, the other (ocb-say) plays the words. The caller stays in
     * the queue and their hold music carries on underneath.
     */
    public function say($callId, $channel, $place)
    {
        if (!$this->ami || !$this->ami->connected()) {
            return false;
        }
        // The name goes into the dialplan as it is: keep to what channel names are made of.
        $channel = preg_replace('/[^A-Za-z0-9_.@\/;:+=-]/', '', (string) $channel);
        if ($channel === '' || (int) $place < 1) {
            return false;
        }
        $id = $this->ami->send([
            'Action' => 'Originate',
            'ActionID' => 'ocbsay-' . (int) $callId,
            'Channel' => 'Local/' . (int) $callId . '@ocb-spy/n',
            'Context' => 'ocb-say',
            'Exten' => (string) (int) $place,
            'Priority' => '1',
            'Timeout' => '10000',
            'CallerID' => '"Place in line" <' . (int) $place . '>',
            'Async' => 'true',
            'Variable' => ['__OCB_SPY=' . $channel],
        ]);
        return $id !== null;
    }

    public function stopSaying($callId)
    {
        if ($this->ami && $this->ami->connected()) {
            $this->ami->send(['Action' => 'Hangup', 'ActionID' => 'ocbhush-' . (int) $callId,
                'Channel' => '/^Local\/' . (int) $callId . '@ocb-spy-/']);
        }
    }
}
