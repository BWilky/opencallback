<?php
/**
 * Moving callers in the line, on the test phone system: real Asterisk calls between pretend
 * callers, with the real service running and commands sent to it the way another program would.
 *
 *   php moves.php            run them all
 *   php moves.php front put  run those whose name contains "front" or "put"
 */
require __DIR__ . '/lib.php';

use FreePBX\modules\Opencallback\Ami;
use FreePBX\modules\Opencallback\CommandClient;

/** Send a command to the service and return its answer: result and entries. */
function cmd(array $fields)
{
    global $amp_conf;
    static $ami;
    if (!$ami || !$ami->connected()) {
        $ami = new Ami($amp_conf['ASTMANAGERHOST'], $amp_conf['ASTMANAGERPORT'], $amp_conf['AMPMGRUSER'], $amp_conf['AMPMGRPASS']);
        if (!$ami->connect(CommandClient::FILTERS)) {
            throw new ScenarioFailed('could not sign in to Asterisk: ' . $ami->error);
        }
    }
    $out = CommandClient::ask($ami, $fields);
    if (!$out['result']) {
        throw new ScenarioFailed('the service did not answer ' . json_encode($fields));
    }
    say($fields['Do'] . ': ' . json_encode(array_diff_key($out['result'], ['Event' => 1, 'Privilege' => 1, 'UserEvent' => 1, 'ActionID' => 1, 'Ref' => 1])));
    return $out;
}

function moveCaller($cid, $place)
{
    return cmd(['Do' => 'move', 'Queue' => '400', 'Call' => (string) callOf($cid)['id'], 'Place' => (string) $place, 'By' => 'Scenario'])['result'];
}

/** The queue as Asterisk itself has it, front to back: caller ID number, channel, seconds waited, priority. */
function queueNow($queue = '400')
{
    $out = [];
    foreach (explode("\n", rig_cli('queue show ' . $queue)) as $line) {
        if (preg_match('/^\s*\d+\.\s+(\S+)\s+\(wait:\s*(\d+):(\d+),\s*prio:\s*(-?\d+)\)/', $line, $m)) {
            $c = row('SELECT cidnum FROM opencallback_calls WHERE channel = ? ORDER BY id DESC LIMIT 1', [$m[1]]);
            $out[] = ['cid' => $c ? $c['cidnum'] : $m[1], 'channel' => $m[1], 'wait' => $m[2] * 60 + $m[3], 'prio' => (int) $m[4]];
        }
    }
    return $out;
}

function queueOrder($queue = '400')
{
    return array_column(queueNow($queue), 'cid');
}

/** The true line as the module gives it to other programs: caller numbers, front to back. */
function lineOrder($queue = '400')
{
    return array_column(cmd(['Do' => 'line', 'Queue' => $queue])['entries'], 'Number');
}

/** Both the queue itself and the module's line have these callers in this order. */
function checkOrder(array $cids, $what)
{
    try {
        waitFor(function () use ($cids) {
            return queueOrder() === $cids;
        }, 8, $what . ': Asterisk has ' . implode(', ', $cids));
    } catch (ScenarioFailed $e) {
        throw new ScenarioFailed($what . ': Asterisk should have ' . implode(', ', $cids) . ' but has ' . json_encode(queueNow()));
    }
    check(lineOrder() === array_map('plus', $cids), $what . ': the module lists the same order');
}

/** Nothing in the queue's own log says this caller hung up or left. */
function noHangupLogged($cid)
{
    $log = (string) @file_get_contents('/var/log/asterisk/queue_log');
    $st = $GLOBALS['db']->prepare('SELECT uniqueid FROM opencallback_calls WHERE cidnum = ?');
    $st->execute([$cid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uniqueid) {
        if (preg_match('/^\d+\|' . preg_quote($uniqueid, '/') . '\|[^|]*\|[^|]*\|(ABANDON|EXITWITHKEY|EXITWITHTIMEOUT|EXITEMPTY)\|/m', $log)) {
            return false;
        }
    }
    return true;
}

/** Pretend callers 6045550001.. ring queue 400 two seconds apart and stay on the line. */
function callersWaiting($count = 4)
{
    $cids = [];
    for ($i = 1; $i <= $count; $i++) {
        $cids[] = '604555000' . $i;
        rig_call('604555000' . $i, '400', 300);
        sleep(2);
    }
    waitFor(function () use ($cids) {
        return queueOrder() === $cids && count(lineOrder()) === count($cids);
    }, 15, $count . ' callers are waiting, in the order they rang');
    return $cids;
}

function historyHas($callId, $event, $words)
{
    $st = $GLOBALS['db']->prepare('SELECT detail FROM opencallback_events WHERE call_id = ? AND event = ?');
    $st->execute([$callId, $event]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $detail) {
        if (strpos($detail, $words) !== false) {
            return true;
        }
    }
    return false;
}

$store = \FreePBX::Opencallback()->store();
$commandsBefore = $store->setting('commands', '0');
$store->setSetting('commands', '1');

$scenarios = [];

$scenarios['move up: a caller goes to an exact place, stays in the queue and keeps their wait'] = function () {
    callersWaiting();
    sleep(3);
    $before = queueNow()[3];
    $r = moveCaller('6045550004', 2);
    check($r['Ok'] === '1' && $r['From'] === '4' && $r['Place'] === '2', 'the service says: from place 4 to place 2');
    checkOrder(['6045550001', '6045550004', '6045550002', '6045550003'], 'after the move');
    $after = queueNow()[1];
    check($after['channel'] === $before['channel'] && $after['wait'] >= $before['wait'],
        'the same call, and its wait carried on (' . $before['wait'] . ' s before, ' . $after['wait'] . ' s after)');
    check(noHangupLogged('6045550004'), 'the queue\'s own log has no hang-up for the moved caller');
    check(noHangupLogged('6045550001'), '... nor for the caller who was passed');
    check(callOf('6045550004')['state'] === 'waiting', 'the module still has them waiting');
    check((int) row("SELECT COUNT(*) n FROM opencallback_calls WHERE cidnum = '6045550004'")['n'] === 1, 'one record for the caller, not two');
    check(historyHas(callOf('6045550004')['id'], 'moved', 'from place 4 to place 2 by Scenario'), 'the history says who moved them');
    sleep(3);
    check((int) callOf('6045550004')['position'] === 2 && (int) callOf('6045550002')['position'] === 3, 'the saved places follow: 2 and 3');
};

$scenarios['move down: the first caller goes to place 3'] = function () {
    callersWaiting();
    $r = moveCaller('6045550001', 3);
    check($r['Ok'] === '1' && $r['Place'] === '3', 'the service says place 3');
    checkOrder(['6045550002', '6045550003', '6045550001', '6045550004'], 'after the move');
    check(noHangupLogged('6045550001'), 'no hang-up in the queue\'s log');
};

$scenarios['front twice: callers sent to the front keep the order they were sent in'] = function () {
    callersWaiting();
    check(moveCaller('6045550003', 'front')['Place'] === '1', 'the first is at place 1');
    check(moveCaller('6045550004', 'front')['Place'] === '2', 'the second is behind them, at place 2');
    checkOrder(['6045550003', '6045550004', '6045550001', '6045550002'], 'after both');
    $r = moveCaller('6045550002', 1);
    check($r['Place'] === '1', 'a caller sent to place 1 goes ahead even of those');
    checkOrder(['6045550002', '6045550003', '6045550004', '6045550001'], 'after place 1');
};

$scenarios['answered next: a caller moved to the front gets the next free agent'] = function () {
    callersWaiting();
    moveCaller('6045550004', 1);
    checkOrder(['6045550004', '6045550001', '6045550002', '6045550003'], 'after the move');
    rig_agent('add', '7001');
    rig_agent('free', '7001');
    $c = waitState('6045550004', 'done', 25);
    check($c['result'] === 'answered', 'the moved caller was answered');
    check(callOf('6045550001')['state'] === 'waiting', 'while the caller who was first is still waiting');
};

$scenarios['put: a live call that is not in the queue is put in at a place'] = function () {
    callersWaiting();
    rig_call('6045550005', '400', 300, '', 1, '', 'idle');
    $channel = waitFor(function () {
        return rig_channel('6045550005', 'idle');
    }, 10, 'a fifth call is live, in no queue');
    $r = cmd(['Do' => 'put', 'Queue' => '400', 'Channel' => $channel, 'Place' => '2', 'By' => 'Scenario'])['result'];
    check($r['Ok'] === '1' && $r['Joined'] === '1' && $r['Place'] === '2', 'the service says: in the queue, at place 2');
    checkOrder(['6045550001', '6045550005', '6045550002', '6045550003', '6045550004'], 'after the put');
    $c = callOf('6045550005');
    check($c['queue'] === '400' && (string) $c['id'] === $r['Call'], 'its record is in queue 400');
    check(historyHas($c['id'], 'placed', 'put in by Scenario') && historyHas($c['id'], 'placed', 'at place 2'),
        'the history says who put it in, and where');
    check(noHangupLogged('6045550001'), 'nobody in queue 400 was logged as hanging up');
    $r = cmd(['Do' => 'put', 'Queue' => '400', 'Channel' => 'Local/nobody@nowhere-00000000;2', 'Place' => '1'])['result'];
    check($r['Ok'] === '0' && $r['Error'] === 'no_channel', 'a channel that does not exist is refused');
};

$scenarios['other queue: a call waiting in another queue is left where it is'] = function () {
    callersWaiting(2);
    rig_call('6045550005', '401', 300);
    $elsewhere = waitState('6045550005', 'waiting', 15);
    check($elsewhere['queue'] === '401' && $elsewhere['channel'] !== '', 'a call is waiting in queue 401');
    $r = cmd(['Do' => 'put', 'Queue' => '400', 'Channel' => $elsewhere['channel'], 'Place' => '1'])['result'];
    check($r['Ok'] === '0' && $r['Error'] === 'in_other_queue', 'putting it into queue 400 is refused');
    sleep(2);
    check(queueOrder('401') === ['6045550005'], 'it is still in queue 401');
    check(queueOrder() === ['6045550001', '6045550002'], 'and queue 400 is as it was');
    check(noHangupLogged('6045550005') && callOf('6045550005')['state'] === 'waiting', 'nothing was logged as a hang-up');
};

$scenarios['destination: calls routed to Front of queue go in at the front, in the order they came'] = function () {
    callersWaiting(3);
    rig_call('6045550005', '400', 300, '', 1, '', 'front');
    checkOrder(['6045550005', '6045550001', '6045550002', '6045550003'], 'after the first');
    rig_call('6045550006', '400', 300, '', 1, '', 'front');
    checkOrder(['6045550005', '6045550006', '6045550001', '6045550002', '6045550003'], 'after the second');
    check(historyHas(callOf('6045550005')['id'], 'placed', 'sent to the front'), 'the history says how they came in');
    $prios = array_column(queueNow(), 'prio');
    check($prios[0] === 100000 && $prios[1] === 99999, 'Asterisk has them at priorities 100000 and 99999');
};

$scenarios['back: a moved caller who drops and rings back gets the same place'] = function () {
    callersWaiting();
    moveCaller('6045550004', 1);
    checkOrder(['6045550004', '6045550001', '6045550002', '6045550003'], 'after the move');
    sleep(4);
    rig_hangup('6045550004');
    $c = waitState('6045550004', 'lost', 25);
    waitFor(function () {
        return (int) callOf('6045550004')['position'] === 1;
    }, 8, 'their saved place is still the first');
    rig_call('6045550004', '400', 300);
    waitState('6045550004', 'requeued', 15);
    checkOrder(['6045550004', '6045550001', '6045550002', '6045550003'], 'after ringing back');
    check((int) row("SELECT COUNT(*) n FROM opencallback_calls WHERE cidnum = '6045550004'")['n'] === 1, 'one record for the caller');
};

$scenarios['saved: a saved place moved to the front is called back and waits at the front'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 300);
    sleep(2);
    rig_call('6045550002', '400', 300);
    sleep(2);
    rig_call('6045550003', '400', 6, '1' . str_repeat('w', 28) . '1', 8, 'Pat Test');
    $c = waitState('6045550003', 'held', 60);
    sleep(5);
    $c = callOf('6045550003');
    check($c['state'] === 'held' && (int) $c['attempts'] === 0 && (int) $c['position'] === 3, 'third in line: not called yet');
    $r = moveCaller('6045550003', 'front');
    check($r['Ok'] === '1' && $r['Place'] === '1' && $r['Uniqueid'] === '', 'the saved place is now first');
    $c = waitState('6045550003', 'requeued', 60);
    waitFor(function () use ($c) {
        $q = queueNow();
        return $q && strpos($q[0]['channel'], 'Local/' . $c['id'] . '@ocb-dial') === 0 && $q[0]['prio'] === 100000 ? $q : null;
    }, 10, 'called back, they wait at the front of the queue with their priority');
};

$scenarios['last: a caller moved to the back stays there if they drop and ring back'] = function () {
    callersWaiting();
    $r = moveCaller('6045550001', 4);
    check($r['Ok'] === '1' && $r['Place'] === '4', 'the service says place 4');
    checkOrder(['6045550002', '6045550003', '6045550004', '6045550001'], 'after the move');
    sleep(4);
    rig_hangup('6045550001');
    waitState('6045550001', 'lost', 25);
    waitFor(function () {
        return (int) callOf('6045550001')['position'] === 4;
    }, 8, 'their saved place is the last');
    rig_call('6045550001', '400', 300);
    waitState('6045550001', 'requeued', 15);
    checkOrder(['6045550002', '6045550003', '6045550004', '6045550001'], 'after ringing back');
};

$scenarios['old: a caller who rings back too late is put where they would be'] = function () {
    callersWaiting();
    sleep(4);
    rig_hangup('6045550002');
    $lost = waitState('6045550002', 'lost', 25);
    exec('fwconsole opencallback cancel ' . (int) $lost['id']);
    waitState('6045550002', 'cancelled', 10);
    rig_call('6045550002', '400', 300);
    waitFor(function () use ($lost) {
        $c = callOf('6045550002');
        return $c && (int) $c['id'] !== (int) $lost['id'] && $c['state'] === 'waiting';
    }, 15, 'they ring again and are a new caller');
    checkOrder(['6045550001', '6045550003', '6045550004', '6045550002'], 'before');
    $line = cmd(['Do' => 'line', 'Queue' => '400'])['entries'];
    check($line[3]['OldPlace'] === '2', 'the line shows their old place: 2');
    $r = moveCaller('6045550002', 'old');
    check($r['Ok'] === '1' && $r['Place'] === '2' && $r['Old'] === (string) $lost['id'], 'the service says: place 2, from their earlier call');
    checkOrder(['6045550001', '6045550002', '6045550003', '6045550004'], 'after');
};

$scenarios['off: with the switch off nothing is taken but hello'] = function () use ($store) {
    callersWaiting(2);
    $store->setSetting('commands', '0');
    try {
        $r = cmd(['Do' => 'move', 'Queue' => '400', 'Call' => (string) callOf('6045550002')['id'], 'Place' => '1'])['result'];
        check($r['Ok'] === '0' && $r['Error'] === 'off', 'a move is refused');
        check(cmd(['Do' => 'line', 'Queue' => '400'])['result']['Error'] === 'off', 'the line is not listed');
        $hello = cmd(['Do' => 'hello'])['result'];
        check($hello['Ok'] === '1' && $hello['Commands'] === '0' && $hello['Moves'] === '1', 'hello still answers, and says commands are off');
        check(queueOrder() === ['6045550001', '6045550002'], 'nobody was moved');
    } finally {
        $store->setSetting('commands', '1');
    }
};

$failed = run_scenarios($scenarios, array_slice($argv, 1), 'rig_reset');
$store->setSetting('commands', $commandsBefore);
exit($failed ? 1 : 0);
