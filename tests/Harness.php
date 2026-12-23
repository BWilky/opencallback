<?php
/**
 * Test rig for the engine: a real database (tables built from module.xml), a pretend phone system,
 * a pretend text provider and a clock the test moves by hand.
 *
 * Database: OCB_TEST_DSN / OCB_TEST_USER / OCB_TEST_PASS, default a local MariaDB database "ocb_test".
 */
use FreePBX\modules\Opencallback\ClockInterface;
use FreePBX\modules\Opencallback\Engine;
use FreePBX\modules\Opencallback\Flow;
use FreePBX\modules\Opencallback\Moves;
use FreePBX\modules\Opencallback\PbxInterface;
use FreePBX\modules\Opencallback\Profile;
use FreePBX\modules\Opencallback\QueueControlInterface;
use FreePBX\modules\Opencallback\Sms\ProviderInterface;
use FreePBX\modules\Opencallback\Store;
use FreePBX\modules\Opencallback\Texter;

class FakeClock implements ClockInterface
{
    /** Starts at 2026-12-22 12:00:00 in Vancouver. */
    public $t;

    public function __construct()
    {
        $this->t = (new DateTime('2026-12-22 12:00:00', new DateTimeZone('America/Vancouver')))->getTimestamp();
    }

    public function now()
    {
        return $this->t;
    }
}

class FakePbx implements PbxInterface, QueueControlInterface
{
    public $calls = [];

    /** true: behave as if the phone system could not be reached */
    public $refuse = false;

    public function originate(array $call)
    {
        if ($this->refuse) {
            return false;
        }
        $this->calls[] = $call;
        return true;
    }

    public function last()
    {
        return $this->calls ? $this->calls[count($this->calls) - 1] : null;
    }

    /** every place said to a caller on hold: id, channel, place */
    public $said = [];
    /** ids of the calls whose spoken place was cut short */
    public $stopped = [];

    public function say($callId, $channel, $place)
    {
        if ($this->refuse) {
            return false;
        }
        $this->said[] = ['id' => $callId, 'channel' => $channel, 'place' => $place];
        return true;
    }

    public function stopSaying($callId)
    {
        $this->stopped[] = $callId;
    }

    // ---- moving callers: requests wait here until Harness::pump() carries them out -------------

    /** requests not yet carried out: each has "do" (refresh | reseat | getvar | setvar | redirect) and its arguments */
    public $asked = [];
    /** every request ever made, in the same shape */
    public $log = [];
    /** events sent to listening programs: event, fields */
    public $emitted = [];
    /** channel => true: the phone system will not re-seat this caller */
    public $refuseReseat = [];
    /** channel => [variable => value] */
    public $vars = [];

    private function ask(array $request)
    {
        if ($this->refuse) {
            return false;
        }
        $this->asked[] = $request;
        $this->log[] = $request;
        return true;
    }

    public function refresh()
    {
        return $this->ask(['do' => 'refresh']);
    }

    public function reseat($queue, $channel, $priority, $tag)
    {
        return $this->ask(['do' => 'reseat', 'queue' => (string) $queue, 'channel' => $channel, 'priority' => $priority, 'tag' => $tag]);
    }

    public function getVar($channel, $name, $tag)
    {
        return $this->ask(['do' => 'getvar', 'channel' => $channel, 'name' => $name, 'tag' => $tag]);
    }

    public function setVar($channel, $name, $value, $tag)
    {
        return $this->ask(['do' => 'setvar', 'channel' => $channel, 'name' => $name, 'value' => $value, 'tag' => $tag]);
    }

    public function redirect($channel, $queue, $tag)
    {
        return $this->ask(['do' => 'redirect', 'channel' => $channel, 'queue' => (string) $queue, 'tag' => $tag]);
    }

    public function emit($event, array $fields)
    {
        if ($this->refuse) {
            return false;
        }
        $this->emitted[] = ['event' => $event, 'fields' => $fields];
        return true;
    }

    /** The requests of one kind made so far. */
    public function logged($do)
    {
        return array_values(array_filter($this->log, function ($a) use ($do) {
            return $a['do'] === $do;
        }));
    }
}

class FakeSms implements ProviderInterface
{
    public $sent = [];
    /** number => error class to answer with ('optout', 'landline', 'error', 'down') */
    public $failFor = [];

    /** number => how often a send was tried */
    public $tries = [];
    /** called at the start of every send, to stand in for things happening meanwhile */
    public $onSend = null;

    public function send($from, $to, $body)
    {
        $this->tries[$to] = ($this->tries[$to] ?? 0) + 1;
        if ($this->onSend) {
            call_user_func($this->onSend, $to, $body);
        }
        if (isset($this->failFor[$to])) {
            return ['ok' => false, 'sid' => '', 'error' => 'refused', 'class' => $this->failFor[$to]];
        }
        $this->sent[] = ['from' => $from, 'to' => $to, 'body' => $body];
        return ['ok' => true, 'sid' => 'SM' . count($this->sent), 'error' => '', 'class' => ''];
    }

    public function fetchInbound($to, $since)
    {
        return [];
    }

    public function name()
    {
        return 'fake';
    }
}

class Harness
{
    public static $pdo;
    public $store;
    public $pbx;
    public $sms;
    public $clock;
    public $engine;
    public $flow;
    /** commands from other programs */
    public $moves;
    /** true: a call sent to a queue does not get there (as when a long join message is playing) */
    public $slowJoin = false;
    /** live calls that are in no queue: channel => [unique id, caller ID number] */
    public $channels = [];
    /** unique id => channel, for calls whose channel is not the usual PJSIP/trunk-<unique id> */
    public $chan = [];
    public $profileId;
    public $queue;
    /** queue => uniqueids of callers on the line, in the queue's own order */
    public $line = [];
    /** queue => list of members */
    public $members = [];
    private $n = 0;

    public static function pdo()
    {
        if (!self::$pdo) {
            $dsn = getenv('OCB_TEST_DSN') ?: 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=ocb_test;charset=utf8mb4';
            $pdo = new PDO($dsn, getenv('OCB_TEST_USER') ?: 'root', getenv('OCB_TEST_PASS') ?: '');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            foreach (self::ddl() as $sql) {
                $pdo->exec($sql);
            }
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    /** CREATE TABLE statements built from module.xml, so the tests use the schema that ships. */
    public static function ddl()
    {
        $xml = simplexml_load_file(__DIR__ . '/../module.xml');
        $out = [];
        foreach ($xml->database->table as $table) {
            $name = (string) $table['name'];
            $cols = [];
            $keys = [];
            foreach ($table->field as $f) {
                $type = (string) $f['type'];
                $sql = '`' . $f['name'] . '` ';
                if ($type === 'integer') {
                    $sql .= 'INT';
                } elseif ($type === 'string') {
                    $sql .= 'VARCHAR(' . (int) $f['length'] . ')';
                } else {
                    $sql .= 'TEXT';
                }
                $auto = (string) $f['autoincrement'] === 'true';
                $nullable = (string) $f['notnull'] === 'false';
                $sql .= $nullable ? ' NULL' : ' NOT NULL';
                if (isset($f['default'])) {
                    $sql .= ' DEFAULT ' . ($type === 'integer' ? (int) $f['default'] : "'" . $f['default'] . "'");
                }
                if ($auto) {
                    $sql .= ' AUTO_INCREMENT';
                }
                $cols[] = $sql;
                if ((string) $f['primarykey'] === 'true') {
                    $keys[] = 'PRIMARY KEY (`' . $f['name'] . '`)';
                }
            }
            foreach ($table->key as $k) {
                $kc = [];
                foreach ($k->column as $c) {
                    $kc[] = '`' . $c['name'] . '`';
                }
                $keys[] = ((string) $k['type'] === 'unique' ? 'UNIQUE ' : '') . 'KEY `' . $k['name'] . '` (' . implode(',', $kc) . ')';
            }
            $out[] = "DROP TABLE IF EXISTS `$name`";
            $out[] = "CREATE TABLE `$name` (" . implode(', ', array_merge($cols, $keys)) . ') DEFAULT CHARSET=utf8mb4';
        }
        return $out;
    }

    public static function tables()
    {
        $xml = simplexml_load_file(__DIR__ . '/../module.xml');
        $names = [];
        foreach ($xml->database->table as $table) {
            $names[] = (string) $table['name'];
        }
        return $names;
    }

    /**
     * @param array  $profile settings that differ from the defaults (texts are on unless you say otherwise)
     * @param string $queue   the queue linked to the profile
     */
    public function __construct(array $profile = [], $queue = '400')
    {
        $pdo = self::pdo();
        foreach (self::tables() as $t) {
            $pdo->exec("DELETE FROM `$t`");
        }
        $this->clock = new FakeClock();
        $this->store = new Store($pdo, $this->clock);
        $this->pbx = new FakePbx();
        $this->sms = new FakeSms();
        $this->store->setSetting('sms_from', '+16045550100');
        $this->store->setSetting('timezone', 'America/Vancouver');
        $settings = $profile + ['texts' => 1, 'country' => 'CA', 'brand' => 'Acme', 'cid' => 'Acme <6045550100>',
            'public_number' => '604-555-0100'];
        $this->profileId = $this->store->saveProfile(null, 'Main', $settings);
        $this->queue = $queue;
        $this->store->linkQueue($queue, $this->profileId);
        $texter = new Texter($this->store, $this->sms, $this->clock);
        $this->engine = new Engine($this->store, $this->pbx, $texter, $this->clock);
        $this->flow = new Flow($this->store, $this->clock);
        $this->moves = new Moves($this->store, $this->engine, $this->pbx, $this->clock, '0.11.0');
        $this->moves->setAsterisk('22.12.0');
        // Most tests want the call back straight away; the pause after saving has its own tests.
        $this->flow->settleSeconds = 0;
        $this->line[$queue] = [];
        $this->members[$queue] = [];
        $this->agents(1);
        $this->store->setSetting('daemon_heartbeat', (string) $this->clock->now());
    }

    /** Change the profile's settings. */
    public function profile(array $settings)
    {
        $p = $this->store->profile($this->profileId);
        $this->store->saveProfile($this->profileId, $p['name'], $settings + $p);
        $this->engine->reload();
    }

    /** Set how many agents are free and how many are on calls. */
    public function agents($free, $busy = 0, $queue = null)
    {
        $m = [];
        for ($i = 0; $i < $free; $i++) {
            $m[] = ['status' => 1, 'paused' => false, 'incall' => false];
        }
        for ($i = 0; $i < $busy; $i++) {
            $m[] = ['status' => 2, 'paused' => false, 'incall' => true];
        }
        $this->members[$queue ?: $this->queue] = $m;
    }

    /** A caller joins the queue. Returns the call's unique id. */
    public function join($cid, $uid = null, $position = null, $queue = null, $name = '')
    {
        $queue = $queue ?: $this->queue;
        $uid = $uid ?: 'u' . (++$this->n);
        if (!isset($this->line[$queue])) {
            $this->line[$queue] = [];
        }
        if (isset($this->prio[$uid])) {
            // They come with a queue priority: seated as Asterisk would.
            $this->seat($queue, $uid, $position);
        } elseif ($position === null || $position > count($this->line[$queue])) {
            $this->line[$queue][] = $uid;
        } else {
            array_splice($this->line[$queue], max(0, $position - 1), 0, [$uid]);
        }
        $this->cids[$uid] = [$cid, $name];
        $this->joined[$uid] = $this->clock->now();
        $pos = array_search($uid, $this->line[$queue]) + 1;
        $this->engine->onCallerJoin($queue, $uid, $pos, $cid, $name, $this->channelOf($uid), 0);
        return $uid;
    }

    public $cids = [];
    public $joined = [];
    /** unique id => queue priority, as the queue reports it */
    public $prio = [];

    private function drop($uid)
    {
        foreach ($this->line as $q => $list) {
            $i = array_search($uid, $list, true);
            if ($i !== false) {
                array_splice($this->line[$q], $i, 1);
                return $q;
            }
        }
        return null;
    }

    /** An agent answers the caller. */
    public function answer($uid, $agent = 'Agent One')
    {
        $q = $this->drop($uid);
        $this->engine->onCallerLeave($q, $uid);
        $this->engine->onAgentConnect($q, $uid, $agent);
    }

    /** The caller hangs up while waiting. */
    public function hangup($uid)
    {
        $q = $this->drop($uid);
        $this->engine->onCallerAbandon($q, $uid);
        $this->engine->onCallerLeave($q, $uid);
    }

    /** The caller leaves the queue by pressing a key (to a menu, or to the call back offer). */
    public function pressKey($uid)
    {
        $q = $this->drop($uid);
        $this->engine->onCallerLeave($q, $uid);
    }

    /**
     * Give the engine a fresh picture of every queue, as the daemon does every few seconds.
     *
     * @return array the pictures: queue => callers
     */
    public function sync()
    {
        $pictures = [];
        foreach ($this->line as $q => $list) {
            $callers = [];
            foreach ($list as $i => $uid) {
                $callers[] = ['uniqueid' => $uid, 'position' => $i + 1,
                    'wait' => $this->clock->now() - $this->joined[$uid],
                    'cidnum' => $this->cids[$uid][0], 'cidname' => $this->cids[$uid][1],
                    'channel' => $this->channelOf($uid), 'priority' => $this->prio[$uid] ?? 0];
            }
            $this->engine->syncQueue($q, $callers, $this->members[$q] ?? []);
            $pictures[$q] = $callers;
        }
        return $pictures;
    }

    /** A fresh picture for everything that takes one: the engine first, then the commands. */
    public function picture()
    {
        $pictures = $this->sync();
        $this->moves->onPicture($pictures);
        return $pictures;
    }

    /** Let time pass, then run the service once. */
    public function tick($seconds = 0)
    {
        $this->clock->t += $seconds;
        $this->store->setSetting('daemon_heartbeat', (string) $this->clock->now());
        $this->moves->tick();
        $this->picture();
        $this->engine->tick();
    }

    // ---- moving callers ---------------------------------------------------------------------

    public function channelOf($uid)
    {
        return $this->chan[$uid] ?? 'PJSIP/trunk-' . $uid;
    }

    /** A live call that is in no queue (talking to someone, say). Returns its channel. */
    public function live($cid)
    {
        $n = ++$this->n;
        $channel = 'PJSIP/live-' . $n;
        $this->channels[$channel] = ['live' . $n, $cid];
        $this->chan['live' . $n] = $channel;
        return $channel;
    }

    /** Who is on a channel: [unique id, caller ID number, the queue they wait in or null]. Null if there is no such channel. */
    private function who($channel)
    {
        if (isset($this->channels[$channel])) {
            return [$this->channels[$channel][0], $this->channels[$channel][1], null];
        }
        foreach ($this->line as $q => $list) {
            foreach ($list as $uid) {
                if ($this->channelOf($uid) === $channel) {
                    return [$uid, $this->cids[$uid][0], (string) $q];
                }
            }
        }
        return null;
    }

    /**
     * Seat a caller in a queue the way Asterisk does: ahead of the first caller of lower priority;
     * a position that was asked for is taken only where the callers from there on are not of
     * higher priority.
     */
    private function seat($queue, $uid, $position = null)
    {
        $list = array_values(array_diff($this->line[$queue] ?? [], [$uid]));
        $mine = $this->prio[$uid] ?? 0;
        $at = count($list);
        foreach ($list as $i => $other) {
            $theirs = $this->prio[$other] ?? 0;
            if ($mine > $theirs || ($position !== null && $mine >= $theirs && $position <= $i + 1)) {
                $at = $i;
                break;
            }
        }
        array_splice($list, $at, 0, [$uid]);
        $this->line[$queue] = $list;
    }

    /**
     * Carry out what the pretend phone system was asked, in order, as Asterisk would, until nothing
     * is left (or, with $steps, that many requests).
     */
    public function pump($steps = null)
    {
        $done = 0;
        while ($this->pbx->asked && ($steps === null || $done < $steps)) {
            if (++$done > 500) {
                fail('the requests to the phone system never settle');
            }
            $a = array_shift($this->pbx->asked);
            $who = isset($a['channel']) ? $this->who($a['channel']) : null;
            switch ($a['do']) {
                case 'refresh':
                    $this->picture();
                    break;
                case 'reseat':
                    if (!$who || $who[2] !== $a['queue'] || !empty($this->pbx->refuseReseat[$a['channel']])) {
                        $this->moves->onReply($a['tag'], false, 'Caller not found');
                        break;
                    }
                    $this->prio[$who[0]] = (int) $a['priority'];
                    $this->seat($a['queue'], $who[0]);
                    $this->moves->onReply($a['tag'], true, '');
                    break;
                case 'getvar':
                    if (!$who) {
                        $this->moves->onReply($a['tag'], false, 'No such channel');
                    } elseif ($a['name'] === 'CALLERID(num)') {
                        $this->moves->onReply($a['tag'], true, $who[1]);
                    } else {
                        $this->moves->onReply($a['tag'], true, (string) ($this->pbx->vars[$a['channel']][$a['name']] ?? ''));
                    }
                    break;
                case 'setvar':
                    if ($who) {
                        $this->pbx->vars[$a['channel']][$a['name']] = $a['value'];
                    }
                    $this->moves->onReply($a['tag'], (bool) $who, $who ? '' : 'No such channel');
                    break;
                case 'redirect':
                    $this->moves->onReply($a['tag'], (bool) $who, $who ? '' : 'No such channel');
                    if ($who && !$this->slowJoin) {
                        $this->arrive($a['channel'], $who, $a['queue']);
                    }
                    break;
            }
        }
    }

    /** A redirected call reaches the queue's entry: the join step runs, then the queue seats it. */
    private function arrive($channel, array $who, $queue)
    {
        list($uid, $cid, $from) = $who;
        if ($from !== null) {
            // Taken out of the queue it was waiting in, which that queue reports as a hang-up.
            $this->drop($uid);
            $this->engine->onCallerAbandon($from, $uid);
            $this->engine->onCallerLeave($from, $uid);
        }
        unset($this->channels[$channel]);
        $vars = $this->pbx->vars[$channel] ?? [];
        $r = $this->flow->queueJoin($queue, $uid, $cid, $vars['QUEUE_PRIO'] ?? 0, $vars['OCB_PLACED'] ?? '', $vars['OCB_BY'] ?? '',
            '', $channel);
        unset($this->pbx->vars[$channel]['OCB_PLACED']);
        $this->prio[$uid] = (int) ($r['prio'] !== '' ? $r['prio'] : ($vars['QUEUE_PRIO'] ?? 0));
        $this->cids[$uid] = [$cid, ''];
        $this->joined[$uid] = $this->clock->now();
        $this->seat($queue, $uid, !empty($r['found']) ? $r['position'] : null);
        $this->engine->onCallerJoin($queue, $uid, array_search($uid, $this->line[$queue]) + 1, $cid, '', $channel, 0);
        $this->moves->onJoin($queue, $channel);
    }

    /** Send a command as another program would, let the phone system carry out what follows, and return the answer. */
    public function command(array $fields)
    {
        $before = count($this->results());
        $this->moves->onCommand(['Event' => 'UserEvent', 'UserEvent' => 'OpenCallback'] + $fields);
        $this->pump();
        $all = $this->results();
        return count($all) > $before ? $all[count($all) - 1] : null;
    }

    private function emittedAs($event)
    {
        $out = [];
        foreach ($this->pbx->emitted as $e) {
            if ($e['event'] === $event) {
                $out[] = $e['fields'];
            }
        }
        return $out;
    }

    /** The answers to commands so far. */
    public function results()
    {
        return $this->emittedAs('OpenCallbackResult');
    }

    /** The lines of every "line" answer so far. */
    public function entries()
    {
        return $this->emittedAs('OpenCallbackEntry');
    }

    /** Caller ID numbers in the queue's own order. */
    public function order($queue = null)
    {
        $out = [];
        foreach ($this->line[$queue ?: $this->queue] as $uid) {
            $out[] = $this->cids[$uid][0];
        }
        return $out;
    }

    /** A text arrives from a caller. */
    public function text($from, $body)
    {
        $this->engine->onInboundSms($from, $body, 'IN' . (++$this->n));
    }

    /** Bodies of the texts sent so far, optionally only those to one number. */
    public function texts($to = null)
    {
        $out = [];
        foreach ($this->sms->sent as $m) {
            if ($to === null || $m['to'] === $to) {
                $out[] = $m['body'];
            }
        }
        return $out;
    }

    public function lastText($to = null)
    {
        $t = $this->texts($to);
        return $t ? $t[count($t) - 1] : null;
    }

    /** The saved record for a call, by the unique id it has (or had) in the queue. */
    public function call($uid)
    {
        $c = $this->store->callByLive($uid);
        return $c ?: $this->store->callByUniqueid($uid);
    }

    /** The caller presses the key for the call back offer and confirms their own number. */
    public function requestCallback($uid, $otherNumber = null)
    {
        $this->pressKey($uid);
        $r = $this->flow->requestInit($uid, $this->profileId, $this->queue, 0, $this->cids[$uid][0], $this->cids[$uid][1]);
        if (!$r['ok']) {
            return $r;
        }
        $dial = $r['dial'];
        if ($otherNumber !== null) {
            $n = $this->flow->requestNumber($r['session'], $otherNumber);
            if (!$n['ok']) {
                return $n;
            }
            $dial = $n['dial'];
        }
        return $this->flow->requestCommit($r['session'], $dial, '') + ['session' => $r['session']];
    }

    /** The person called back picks up and presses 1; they join the queue again. Returns the new unique id. */
    public function acceptCallback($sessionId)
    {
        $a = $this->flow->callbackAnswered($sessionId);
        if (!$a['ok']) {
            return null;
        }
        $uid = 'cb' . (++$this->n);
        $r = $this->flow->callbackAccept($sessionId, $uid);
        $c = $this->store->call($sessionId);
        $this->join($c['dial'], $uid, $r['position'], $r['queue']);
        return $uid;
    }
}
