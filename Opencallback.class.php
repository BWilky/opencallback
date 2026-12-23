<?php
/**
 * Open Queue Callback - a FreePBX module.
 * Copyright (C) the Open Queue Callback contributors. Licensed under the GNU GPL v3 or later; see LICENSE.
 */
namespace FreePBX\modules;

require_once __DIR__ . '/lib/autoload.php';

use FreePBX\modules\Opencallback\Calls;
use FreePBX\modules\Opencallback\Dialplan;
use FreePBX\modules\Opencallback\Phone;
use FreePBX\modules\Opencallback\Profile;
use FreePBX\modules\Opencallback\Sms\Factory;
use FreePBX\modules\Opencallback\Sms\Twilio;
use FreePBX\modules\Opencallback\Store;
use FreePBX\modules\Opencallback\SystemClock;
use FreePBX\modules\Opencallback\Texter;

class Opencallback extends \FreePBX_Helpers implements \BMO
{
    /** Settings a form may save, with the value each starts at. */
    const SETTINGS = [
        'sms_provider' => '', 'sms_from' => '', 'sms_inbound' => '',
        'twilio_account_sid' => '', 'twilio_key_sid' => '', 'twilio_secret' => '', 'twilio_auth_token' => '',
        'http_url' => '', 'http_auth_header' => '',
        'inbound_mode' => 'poll', 'poll_seconds' => '5',
        'country' => 'US', 'timezone' => '', 'retention_days' => '30',
        'commands' => '0',
    ];
    /** Settings that are secrets: never sent back to the browser. */
    const SECRETS = ['twilio_secret', 'twilio_auth_token', 'http_auth_header'];

    private $freepbx;
    private $store;

    public function __construct($freepbx = null)
    {
        if ($freepbx == null) {
            throw new \Exception('Not given a FreePBX Object');
        }
        parent::__construct($freepbx);
        $this->freepbx = $freepbx;
    }

    /** @return Store */
    public function store()
    {
        if (!$this->store) {
            $this->store = new Store($this->freepbx->Database, new SystemClock());
        }
        return $this->store;
    }

    // ---- install / remove ---------------------------------------------------------------------

    public function install()
    {
        $store = $this->store();
        if ($store->setting('webhook_token', '') === '') {
            $store->setSetting('webhook_token', bin2hex(random_bytes(16)));
        }
        foreach (self::SETTINGS as $key => $default) {
            if ($store->setting($key, null) === null) {
                $store->setSetting($key, $key === 'timezone' ? '' : $default);
            }
        }
        $dir = $this->spoolDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $this->giveToAsterisk($dir);
        $this->freepbx->Job->addClass('opencallback', 'watchdog', 'FreePBX\modules\Opencallback\Job', '* * * * *');
        if ($this->daemonPid()) {
            // An upgrade puts new code under a running service: start it afresh so it runs that code.
            $this->stopDaemon();
            $this->startDaemon();
            if (function_exists('out')) {
                out(_('Open Queue Callback is installed and its service was restarted.'));
            }
        } elseif (function_exists('out')) {
            out(_('Open Queue Callback is installed. Its service starts within a minute, or at once with: fwconsole opencallback start'));
        }
    }

    /**
     * An install from the command line runs as root, and Asterisk cannot write to what root makes.
     * FreePBX's permission pass after an install only covers the module's own folder, so the
     * folder for recorded names is handed over here.
     */
    private function giveToAsterisk($path)
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !file_exists($path)) {
            return;
        }
        $user = $this->freepbx->Config->get('AMPASTERISKUSER') ?: 'asterisk';
        $group = $this->freepbx->Config->get('AMPASTERISKGROUP') ?: $user;
        @chown($path, $user);
        @chgrp($path, $group);
        @chmod($path, 0775);
    }

    public function uninstall()
    {
        $this->stopDaemon();
        $this->freepbx->Job->removeAllByModule('opencallback');
        // Callers' recorded names go with the module.
        $dir = $this->spoolDir();
        foreach (glob($dir . '/*.wav') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
        foreach (['config', 'queues', 'settings', 'calls', 'events', 'texts', 'numbers', 'inbox'] as $t) {
            $this->freepbx->Database->query('DROP TABLE IF EXISTS opencallback_' . $t);
        }
    }

    public function doTests($db)
    {
        return true;
    }

    private function spoolDir()
    {
        return rtrim($this->freepbx->Config->get('ASTSPOOLDIR'), '/') . '/opencallback';
    }

    // ---- data for the pages -------------------------------------------------------------------

    /** Every queue: number => name. */
    public function queues()
    {
        $out = [];
        try {
            foreach ($this->freepbx->Queues->listQueues(true) as $q) {
                $out[(string) $q[0]] = (string) $q[1];
            }
        } catch (\Exception $e) {
        }
        return $out;
    }

    /** The queues that have a Front of queue destination: the watched ones FreePBX has. number => name. */
    public function frontQueues()
    {
        return array_intersect_key($this->queues(), $this->store()->watchedQueues());
    }

    /**
     * Of these queues, the ones FreePBX has announcing positions itself. With the module saying
     * the place too, their callers would hear two different numbers.
     *
     * @return string[] queue numbers
     */
    public function queuesAnnouncingPosition(array $queues)
    {
        $out = [];
        if (!$queues) {
            return $out;
        }
        try {
            $marks = implode(',', array_fill(0, count($queues), '?'));
            $st = $this->freepbx->Database->prepare("SELECT id, keyword, data FROM queues_details"
                . " WHERE keyword IN ('announce-position', 'announce-frequency') AND id IN ($marks)");
            $st->execute(array_map('strval', array_values($queues)));
            $set = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $set[$r['id']][$r['keyword']] = $r['data'];
            }
            foreach ($set as $id => $q) {
                $says = in_array(strtolower((string) ($q['announce-position'] ?? 'no')), ['yes', 'limit', 'more'], true);
                if ($says && (int) ($q['announce-frequency'] ?? 0) > 0) {
                    $out[] = (string) $id;
                }
            }
        } catch (\Exception $e) {
        }
        return $out;
    }

    /** System Recordings: id => name. */
    public function recordings()
    {
        $out = [];
        try {
            foreach ($this->freepbx->Recordings->getAllRecordings() as $r) {
                $out[(int) $r['id']] = (string) $r['displayname'];
            }
        } catch (\Exception $e) {
        }
        return $out;
    }

    public function profiles()
    {
        return $this->store()->profiles();
    }

    public function profile($id)
    {
        return $this->store()->profile($id);
    }

    /** The settings, with secrets replaced by whether one is saved. */
    public function settings()
    {
        $saved = $this->store()->settings();
        $out = [];
        foreach (self::SETTINGS as $key => $default) {
            $out[$key] = isset($saved[$key]) ? $saved[$key] : $default;
        }
        foreach (self::SECRETS as $key) {
            $out[$key . '_set'] = $out[$key] !== '';
            $out[$key] = '';
        }
        $out['webhook_url'] = $this->webhookUrl();
        return $out;
    }

    public function webhookUrl()
    {
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'YOUR-PBX';
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return ($https ? 'https' : 'http') . '://' . $host . '/admin/ajax.php?module=opencallback&command=sms&token='
            . $this->store()->setting('webhook_token', '');
    }

    // ---- saving forms ---------------------------------------------------------------------------

    public function doConfigPageInit($page)
    {
        $request = $_REQUEST;
        if ($page !== 'opencallback') {
            return;
        }
        $action = isset($request['action']) ? $request['action'] : '';
        if ($action === 'save') {
            $name = trim((string) ($request['name'] ?? ''));
            if ($name === '') {
                $name = _('Call back');
            }
            $id = !empty($request['id']) ? (int) $request['id'] : null;
            $settings = [];
            foreach (Profile::defaults() as $key => $default) {
                if (isset($request[$key])) {
                    $settings[$key] = is_int($default) ? (int) $request[$key] : trim((string) $request[$key]);
                }
            }
            $id = $this->store()->saveProfile($id, $name, $settings);
            $queues = isset($request['queues']) && is_array($request['queues']) ? $request['queues'] : [];
            $this->store()->setProfileQueues($id, $queues);
            needreload();
            $_REQUEST['id'] = $id;
        } elseif ($action === 'delete' && !empty($request['id'])) {
            $this->store()->deleteProfile((int) $request['id']);
            needreload();
            unset($_REQUEST['id']);
        } elseif ($action === 'settings') {
            $this->saveSettings($request);
        }
    }

    public function saveSettings(array $request)
    {
        $store = $this->store();
        foreach (self::SETTINGS as $key => $default) {
            if (!isset($request[$key])) {
                continue;
            }
            $value = trim((string) $request[$key]);
            if (in_array($key, self::SECRETS, true) && $value === '') {
                continue; // an empty secret field means "keep what is saved"
            }
            if ($key === 'sms_from' || $key === 'sms_inbound') {
                $value = strncmp($value, 'MG', 2) === 0 ? $value : ($value === '' ? '' : (Phone::e164($value, $request['country'] ?? 'US') ?: $value));
            } elseif ($key === 'retention_days') {
                $value = (string) max(1, min(365, (int) $value));
            } elseif ($key === 'poll_seconds') {
                $value = (string) max(3, min(300, (int) $value));
            } elseif ($key === 'inbound_mode' && !in_array($value, ['poll', 'webhook', 'off'], true)) {
                $value = 'poll';
            } elseif ($key === 'timezone' && $value !== '' && !in_array($value, timezone_identifiers_list(), true)) {
                $value = '';
            } elseif ($key === 'commands') {
                $value = $value === '1' ? '1' : '0';
            }
            $store->setSetting($key, $value);
        }
        foreach (self::SECRETS as $key) {
            if (!empty($request[$key . '_clear'])) {
                $store->setSetting($key, '');
            }
        }
    }

    public function getActionBar($request)
    {
        $buttons = [];
        if (($request['display'] ?? '') !== 'opencallback') {
            return $buttons;
        }
        $view = isset($request['view']) ? $request['view'] : '';
        if ($view === 'form') {
            $buttons = [
                'delete' => ['name' => 'delete', 'id' => 'delete', 'value' => _('Delete')],
                'reset' => ['name' => 'reset', 'id' => 'reset', 'value' => _('Reset')],
                'submit' => ['name' => 'submit', 'id' => 'submit', 'value' => _('Submit')],
            ];
            if (empty($request['id'])) {
                unset($buttons['delete']);
            }
        } elseif ($view === 'settings') {
            $buttons = [
                'reset' => ['name' => 'reset', 'id' => 'reset', 'value' => _('Reset')],
                'submit' => ['name' => 'submit', 'id' => 'submit', 'value' => _('Submit')],
            ];
        }
        return $buttons;
    }

    public function getRightNav($request)
    {
        if (($request['display'] ?? '') === 'opencallback' && !empty($request['view'])) {
            return load_view(__DIR__ . '/views/rnav.php', []);
        }
        return '';
    }

    // ---- requests from the pages, and the texts webhook -------------------------------------------

    public function ajaxRequest($req, &$setting)
    {
        if ($req === 'sms') {
            // The text provider calls this from outside; it proves itself with the token (and signature).
            $setting['authenticate'] = false;
            $setting['allowremote'] = true;
            return true;
        }
        return in_array($req, ['getJSON', 'report', 'trace', 'cancel', 'callnow', 'clear', 'testtext', 'checkprovider',
            'status', 'service'], true);
    }

    /** Raw answers (no JSON wrapper): the texts webhook. */
    public function ajaxCustomHandler()
    {
        if (($_REQUEST['command'] ?? '') !== 'sms') {
            return false;
        }
        $code = $this->receiveText($_GET, $_POST, isset($_SERVER['HTTP_X_TWILIO_SIGNATURE']) ? $_SERVER['HTTP_X_TWILIO_SIGNATURE'] : '',
            file_get_contents('php://input'));
        http_response_code($code);
        header('Content-Type: text/xml');
        echo '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';
        return true;
    }

    /**
     * Take in a text a provider posted to the webhook.
     *
     * @return int the HTTP status to answer with
     */
    public function receiveText(array $query, array $post, $signature = '', $rawBody = '')
    {
        $store = $this->store();
        $token = $store->setting('webhook_token', '');
        if ($token === '' || !hash_equals($token, (string) ($query['token'] ?? ''))) {
            return 403;
        }
        if ($store->setting('inbound_mode', 'poll') !== 'webhook') {
            return 200; // accepted and ignored: replies are being fetched instead, or are off
        }
        $fields = $post;
        if (!$fields && $rawBody !== '') {
            $json = json_decode($rawBody, true);
            $fields = is_array($json) ? $json : [];
        }
        $authToken = $store->setting('twilio_auth_token', '');
        if ($authToken !== '' && $store->setting('sms_provider', '') === 'twilio') {
            if (!Twilio::validSignature($authToken, $this->webhookUrl(), $post, $signature)) {
                return 403;
            }
        }
        $pick = function (array $names) use ($fields) {
            foreach ($names as $n) {
                if (isset($fields[$n]) && is_scalar($fields[$n]) && $fields[$n] !== '') {
                    return (string) $fields[$n];
                }
            }
            return '';
        };
        $from = $pick(['From', 'from', 'sender', 'msisdn']);
        $body = $pick(['Body', 'body', 'text', 'message']);
        if ($from === '') {
            return 400;
        }
        $store->inboxAdd($pick(['MessageSid', 'SmsSid', 'id', 'message_id', 'sid']), $from, $pick(['To', 'to', 'recipient']), $body, time());
        return 200;
    }

    public function ajaxHandler()
    {
        $request = $_REQUEST;
        $store = $this->store();
        switch ($request['command']) {
            case 'getJSON':
                $links = $store->queueLinks();
                $rows = [];
                foreach ($store->profiles() as $p) {
                    $rows[] = ['id' => $p['id'], 'name' => $p['name'],
                        'queues' => implode(', ', array_keys($links, $p['id'], true)),
                        'texts' => $p['texts'] ? _('On') : _('Off'), 'rescue' => $p['rescue'] ? _('On') : _('Off'),
                        'pending' => $store->countPending($p['id'])];
                }
                return $rows;
            case 'report':
                return $this->reportRows(isset($request['kind']) ? $request['kind'] : 'pending');
            case 'trace':
                $id = (int) ($request['id'] ?? 0);
                return ['call' => $store->call($id), 'events' => $store->eventsForCall($id), 'texts' => $store->textsForCall($id)];
            case 'cancel':
                return ['status' => $this->cancelCall((int) ($request['id'] ?? 0))];
            case 'callnow':
                return ['status' => $this->callNow((int) ($request['id'] ?? 0))];
            case 'clear':
                $kind = ($request['kind'] ?? '') === 'success' ? 'success' : 'failed';
                return ['status' => true, 'removed' => $store->clearReport($kind)];
            case 'testtext':
                list($ok, $message) = $this->sendTestText((string) ($request['number'] ?? ''));
                return ['status' => $ok, 'message' => $message];
            case 'checkprovider':
                list($ok, $message) = $this->checkProvider();
                return ['status' => $ok, 'message' => $message];
            case 'status':
                return $this->daemonStatus();
            case 'service':
                $this->stopDaemon();
                $ok = $this->startDaemon();
                return ['status' => (bool) $ok] + $this->daemonStatus();
        }
        return false;
    }

    public function reportRows($kind)
    {
        $store = $this->store();
        if ($kind === 'texts') {
            $rows = [];
            foreach ($store->recentTexts(500) as $t) {
                $rows[] = ['at' => date('Y-m-d H:i:s', $t['at']), 'direction' => $t['direction'], 'number' => $t['number'],
                    'kind' => $t['kind'], 'body' => $t['body'], 'status' => $t['status'], 'error' => (string) $t['error'],
                    'call_id' => $t['call_id']];
            }
            return $rows;
        }
        $names = [];
        foreach ($store->profiles() as $p) {
            $names[$p['id']] = $p['name'];
        }
        $rows = [];
        foreach ($store->report(in_array($kind, ['pending', 'success', 'failed'], true) ? $kind : 'pending') as $c) {
            $rows[] = [
                'id' => $c['id'], 'queue' => $c['queue'], 'profile' => isset($names[$c['cbid']]) ? $names[$c['cbid']] : '',
                'number' => $c['dial'] !== '' ? $c['dial'] : $c['cidnum'], 'name' => $c['cidname'], 'state' => $c['state'],
                'position' => $c['position'], 'first_position' => $c['first_position'],
                'joined' => date('Y-m-d H:i:s', $c['joined_at']),
                'requested' => $c['requested_at'] ? date('Y-m-d H:i:s', $c['requested_at']) : '',
                'via' => (string) $c['requested_via'], 'attempts' => $c['attempts'],
                'next_try' => $c['next_attempt_at'] ? date('H:i:s', $c['next_attempt_at']) : '',
                'hold_until' => ($c['state'] === 'lost' && $c['hold_until']) ? date('H:i:s', $c['hold_until']) : '',
                'ended' => $c['ended_at'] ? date('Y-m-d H:i:s', $c['ended_at']) : '',
                'reason' => (string) $c['reason'], 'agent' => (string) $c['agent'], 'texts' => $c['texts_sent'],
            ];
        }
        return $rows;
    }

    public function cancelCall($id)
    {
        $store = $this->store();
        $call = $store->call($id);
        if (!$call || !in_array($call['state'], ['held', 'calling', 'lost'], true)) {
            return false;
        }
        $calls = new Calls($store, new SystemClock());
        $calls->close($call, 'cancelled', 'cancelled by staff', 'cancelled');
        return true;
    }

    public function callNow($id)
    {
        $store = $this->store();
        $call = $store->call($id);
        if (!$call || !in_array($call['state'], ['held', 'lost'], true)) {
            return false;
        }
        $calls = new Calls($store, new SystemClock());
        $profile = $calls->profileFor($call);
        if (!$profile) {
            return false;
        }
        if ($call['state'] === 'lost') {
            $calls->hold($call, $profile, 'staff', ['call_now' => 1, 'notify' => null]);
        } else {
            $store->updateCall($id, ['call_now' => 1]);
            $store->event($id, 'call-now', 'asked for by staff');
        }
        return true;
    }

    public function sendTestText($number)
    {
        $store = $this->store();
        $settings = $store->settings();
        $to = Phone::e164($number, isset($settings['country']) ? $settings['country'] : 'US');
        if ($to === '') {
            return [false, _('That is not a full phone number.')];
        }
        $provider = Factory::make($settings);
        if (!$provider || $store->setting('sms_from', '') === '') {
            return [false, _('Choose a text provider and a number to send from first, and save.')];
        }
        $texter = new Texter($store, $provider, new SystemClock());
        $body = _('Test from Open Queue Callback: texts are working.');
        $r = $texter->sendRaw($to, $body);
        $store->logText(null, 'out', $to, 'test', $body, $r['ok'] ? 'sent' : 'failed', $r['sid'], $r['error']);
        return [$r['ok'], $r['ok'] ? sprintf(_('Sent to %s.'), $to) : sprintf(_('Not sent: %s'), $r['error'])];
    }

    public function checkProvider()
    {
        $provider = Factory::make($this->store()->settings());
        if (!$provider) {
            return [false, _('No text provider is set up.')];
        }
        if (method_exists($provider, 'check')) {
            return $provider->check();
        }
        return [true, _('Nothing to check for this provider.')];
    }

    // ---- destinations and the dialplan ------------------------------------------------------------

    public static function myDialplanHooks()
    {
        return 600; // after the queues module has written its part
    }

    public function doDialplanHook(&$ext, $engine, $priority)
    {
        if ($engine !== 'asterisk') {
            return;
        }
        $store = $this->store();
        $profiles = $store->profiles();
        // queue => profile: linked queues, and queues that profiles send returning callers to.
        $queues = array_intersect_key($store->watchedQueues(), $this->queues());
        Dialplan::generate($ext, $profiles, $queues, function ($id) {
            return function_exists('recordings_get_file') ? (string) recordings_get_file($id) : '';
        });
    }

    // ---- the background service -------------------------------------------------------------------

    private function pidFile()
    {
        return rtrim($this->freepbx->Config->get('ASTRUNDIR'), '/') . '/opencallback.pid';
    }

    public function logFile()
    {
        return rtrim($this->freepbx->Config->get('ASTLOGDIR'), '/') . '/opencallback.log';
    }

    /** @return int the service's process id, or 0 when it is not running */
    public function daemonPid()
    {
        $pid = (int) @file_get_contents($this->pidFile());
        if ($pid > 1 && is_dir('/proc/' . $pid)) {
            // A finished process nobody has collected yet still has an entry; it is not running.
            if (preg_match('/^\d+ \(.*\) Z /', (string) @file_get_contents('/proc/' . $pid . '/stat'))) {
                return 0;
            }
            $cmd = (string) @file_get_contents('/proc/' . $pid . '/cmdline');
            if ($cmd === '' || strpos($cmd, 'opencallback') !== false) {
                return $pid;
            }
        } elseif ($pid > 1 && !is_dir('/proc') && function_exists('posix_kill') && @posix_kill($pid, 0)) {
            return $pid;
        }
        return 0;
    }

    public function daemonStatus()
    {
        $store = $this->store();
        $pid = $this->daemonPid();
        $beat = (int) $store->setting('daemon_heartbeat', '0');
        $started = (int) $store->setting('daemon_started', '0');
        $today = strtotime('today');
        return [
            'running' => $pid > 0 && time() - $beat <= 60,
            'pid' => $pid,
            'since' => ($pid && $started) ? date('Y-m-d H:i:s', $started) : '',
            'asterisk' => $pid > 0 && $store->setting('daemon_ami', '0') === '1',
            'texts_today' => $store->textCounts($today),
            'pending' => count($store->report('pending')),
        ];
    }

    /** Start the service in the background. Returns its process id, or 0. */
    public function startDaemon($output = null)
    {
        $pid = $this->daemonPid();
        if ($pid) {
            return $pid;
        }
        $fwconsole = rtrim($this->freepbx->Config->get('AMPSBIN'), '/') . '/fwconsole';
        $user = $this->freepbx->Config->get('AMPASTERISKWEBUSER');
        $cmd = escapeshellarg($fwconsole) . ' opencallback daemon >> ' . escapeshellarg($this->logFile()) . ' 2>&1 & echo $!';
        if (function_exists('posix_geteuid') && posix_geteuid() === 0 && $user !== 'root') {
            $cmd = 'runuser -u ' . escapeshellarg($user) . ' -- sh -c ' . escapeshellarg('nohup ' . $cmd);
        } else {
            $cmd = 'nohup ' . $cmd;
        }
        exec($cmd, $out);
        for ($i = 0; $i < 20 && !$this->daemonPid(); $i++) {
            usleep(250000);
        }
        return $this->daemonPid();
    }

    public function stopDaemon()
    {
        $pid = $this->daemonPid();
        if (!$pid) {
            return true;
        }
        if (function_exists('posix_kill')) {
            @posix_kill($pid, 15);
        } else {
            exec('kill ' . (int) $pid);
        }
        for ($i = 0; $i < 40 && $this->daemonPid(); $i++) {
            usleep(250000);
        }
        if ($this->daemonPid()) {
            function_exists('posix_kill') ? @posix_kill($pid, 9) : exec('kill -9 ' . (int) $pid);
        }
        @unlink($this->pidFile());
        return true;
    }

    private $daemonLock;

    /**
     * Called by the daemon command as it starts: take the lock that says "the service is me" and
     * note the process id. Returns false when another copy holds it.
     */
    public function lockDaemon()
    {
        $handle = @fopen($this->pidFile(), 'c+');
        if (!$handle) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid());
        fflush($handle);
        $this->daemonLock = $handle; // held until the process ends
        return true;
    }

    public function startFreepbx($output = null)
    {
        $pid = $this->startDaemon();
        if (is_object($output)) {
            $output->writeln($pid ? sprintf(_('Open Queue Callback service running, PID %s'), $pid)
                : _('Open Queue Callback service did not start; see ') . $this->logFile());
        }
        return $pid;
    }

    public function stopFreepbx($output = null)
    {
        $this->stopDaemon();
        if (is_object($output)) {
            $output->writeln(_('Open Queue Callback service stopped'));
        }
    }

    public function chownFreepbx()
    {
        return [
            ['type' => 'rdir', 'path' => $this->spoolDir(), 'perms' => 0775],
            ['type' => 'file', 'path' => $this->logFile(), 'perms' => 0664],
        ];
    }

    public function dashboardService()
    {
        $status = $this->daemonStatus();
        $service = ['title' => _('Open Queue Callback'), 'order' => 999, 'glyph-class' => ''];
        if ($status['running'] && $status['asterisk']) {
            $service['type'] = 'ok';
            $service['tooltip'] = sprintf(_('Running since %s'), $status['since']);
        } elseif ($status['running']) {
            $service['type'] = 'warning';
            $service['tooltip'] = _('Running, but not connected to Asterisk');
        } else {
            $service['type'] = 'error';
            $service['tooltip'] = _('Not running. Start it with: fwconsole opencallback start');
        }
        $glyphs = ['ok' => 'glyphicon-ok text-success', 'warning' => 'glyphicon-warning-sign text-warning',
            'error' => 'glyphicon-remove text-danger'];
        $service['glyph-class'] = $glyphs[$service['type']];
        return [$service];
    }
}
