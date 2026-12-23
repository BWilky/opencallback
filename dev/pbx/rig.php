<?php
/**
 * Drives the test phone system: pretend callers, agents and phones (see setup.php).
 *
 *   php rig.php call <caller id> [queue=400] [wait=60] [keys=] [after=1] [name=] [entry=call]
 *                                                  entry "front": through the Front of queue destination
 *                                                  entry "idle": a live call that is in no queue
 *   php rig.php agent <add|remove|free|busy|pause|unpause> <7001> [queue=400]
 *   php rig.php phone <keys|none|busy|silent>      how the pretend phone answers a call back
 *   php rig.php talk <seconds>                     how long a pretend agent talks
 *   php rig.php hangup <caller id>                 hang up that pretend caller
 *   php rig.php reset                              hang up everything, forget all calls
 */
$bootstrap_settings['freepbx_auth'] = false;
$restrict_mods = true;
include '/etc/freepbx.conf';
require_once $amp_conf['AMPWEBROOT'] . '/admin/modules/opencallback/lib/autoload.php';

use FreePBX\modules\Opencallback\Ami;

function rig_ami()
{
    global $amp_conf;
    static $ami;
    if (!$ami) {
        $ami = new Ami($amp_conf['ASTMANAGERHOST'], $amp_conf['ASTMANAGERPORT'], $amp_conf['AMPMGRUSER'], $amp_conf['AMPMGRPASS']);
        if (!$ami->connect(['Event: Nothing'])) {
            fwrite(STDERR, $ami->error . "\n");
            exit(1);
        }
    }
    return $ami;
}

function rig_cli($command)
{
    exec('asterisk -rx ' . escapeshellarg($command), $out);
    return implode("\n", $out);
}

function rig_call($cid, $queue = '400', $wait = 60, $keys = '', $after = 1, $name = '', $entry = 'call')
{
    $entry = in_array($entry, ['front', 'idle'], true) ? $entry : 'call';
    rig_ami()->send(['Action' => 'Originate', 'Channel' => 'Local/' . $queue . '@ocbtest-' . $entry . '/n', 'Context' => 'ocbtest-caller',
        'Exten' => 's', 'Priority' => '1', 'Async' => 'true', 'Timeout' => '30000', 'CallerID' => '"' . $name . '" <' . $cid . '>',
        'Variable' => ['__OCBT_CID=' . $cid, '__OCBT_NAME=' . $name, 'OCBT_WAIT=' . $wait, 'OCBT_KEYS=' . $keys, 'OCBT_AFTER=' . $after]]);
    rig_ami()->read(0.3);
}

/**
 * A caller who listens: their phone records what it hears to /tmp/ocbtest-heard-<caller id>.wav
 * (complete once they hang up). $music is the hold music they get; "none" is silence, which makes
 * anything spoken to them easy to measure.
 */
function rig_listener($cid, $queue = '400', $music = 'none')
{
    @unlink('/tmp/ocbtest-heard-' . $cid . '.wav');
    rig_ami()->send(['Action' => 'Originate', 'Channel' => 'Local/' . $queue . '@ocbtest-call/n', 'Context' => 'ocbtest-listener',
        'Exten' => 's', 'Priority' => '1', 'Async' => 'true', 'Timeout' => '30000', 'CallerID' => '"" <' . $cid . '>',
        'Variable' => ['__OCBT_CID=' . $cid, '__OCBT_NAME=', '__VQ_MOH=' . $music]]);
    rig_ami()->read(0.3);
}

/** How loud a stretch of a recording is (root mean square, 0 to 1). */
function rig_loudness($file, $from, $seconds)
{
    $out = (string) shell_exec('sox ' . escapeshellarg($file) . ' -n trim ' . (float) $from . ' ' . (float) $seconds . ' stat 2>&1');
    return preg_match('/RMS\s+amplitude:\s+([0-9.]+)/', $out, $m) ? (float) $m[1] : 0.0;
}

function rig_agent($what, $ext, $queue = '400')
{
    $iface = 'Local/' . $ext . '@ocbtest-agent/n';
    switch ($what) {
        case 'add':
            rig_cli('devstate change Custom:agent' . $ext . ' INUSE');
            return rig_cli("queue add member $iface to $queue penalty 0 as Agent$ext state_interface Custom:agent$ext");
        case 'remove':
            return rig_cli("queue remove member $iface from $queue");
        case 'free':
            return rig_cli('devstate change Custom:agent' . $ext . ' NOT_INUSE');
        case 'busy':
            return rig_cli('devstate change Custom:agent' . $ext . ' INUSE');
        case 'pause':
            return rig_cli("queue pause member $iface queue $queue");
        case 'unpause':
            return rig_cli("queue unpause member $iface queue $queue");
    }
    return 'unknown';
}

function rig_global($name, $value = null)
{
    if ($value === null) {
        return trim(preg_replace('/^.*=\s*/', '', rig_cli('dialplan show globals') . "\n" === '' ? '' :
            (preg_match('/^\s*' . preg_quote($name, '/') . '=(.*)$/m', rig_cli('dialplan show globals'), $m) ? $m[1] : '')));
    }
    return rig_cli('dialplan set global ' . $name . ' ' . $value);
}

function rig_hangup($cid)
{
    foreach (explode("\n", rig_cli('core show channels concise')) as $line) {
        $f = explode('!', $line);
        if (isset($f[7]) && $f[7] === $cid && preg_match('/ocbtest-(call|front|idle)/', $f[0])) {
            rig_cli('channel request hangup ' . $f[0]);
        }
    }
}

/** The phone-system side of a pretend caller's call (the channel a queue would name), or '' if there is none. */
function rig_channel($cid, $entry = 'call')
{
    foreach (explode("\n", rig_cli('core show channels concise')) as $line) {
        $f = explode('!', $line);
        if (isset($f[7]) && $f[7] === $cid && strpos($f[0], 'ocbtest-' . $entry . '-') !== false && substr($f[0], -2) === ';2') {
            return $f[0];
        }
    }
    return '';
}

function rig_reset()
{
    rig_cli('channel request hangup all');
    sleep(2);
    foreach (['400', '401'] as $q) {
        foreach (['7001', '7002'] as $a) {
            rig_agent('remove', $a, $q);
        }
    }
    $db = \FreePBX::Database();
    foreach (['calls', 'events', 'texts', 'numbers', 'inbox'] as $t) {
        $db->query('DELETE FROM opencallback_' . $t);
    }
    rig_global('OCBT_ANSWER', '1');
    rig_global('OCBT_TALK', '6');
    rig_global('OCBT_RANG', '-');
    rig_global('OCBT_LAST_7001', '-');
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $a = array_slice($argv, 1);
    switch ($a[0] ?? '') {
        case 'call':
            rig_call($a[1], $a[2] ?? '400', $a[3] ?? 60, $a[4] ?? '', $a[5] ?? 1, $a[6] ?? '', $a[7] ?? 'call');
            break;
        case 'agent':
            echo rig_agent($a[1], $a[2], $a[3] ?? '400') . "\n";
            break;
        case 'phone':
            rig_global('OCBT_ANSWER', $a[1]);
            break;
        case 'talk':
            rig_global('OCBT_TALK', $a[1]);
            break;
        case 'hangup':
            rig_hangup($a[1]);
            break;
        case 'reset':
            rig_reset();
            break;
        default:
            echo "see the top of this file\n";
    }
}
