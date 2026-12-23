<?php
/* A call's queue priority travels with it on every way into a queue; calls that are placed. */

/** Three callers who have waited two minutes, with every agent busy. Returns their unique ids, 1 to 3. */
function waitedLine(Harness $h)
{
    $h->agents(0, 1);
    $u = [1 => $h->join('6045550001'), 2 => $h->join('6045550002'), 3 => $h->join('6045550003')];
    $h->tick(120);
    return $u;
}

function historyOf(Harness $h, $callId, $event)
{
    $out = [];
    foreach ($h->store->eventsForCall($callId) as $e) {
        if ($e['event'] === $event) {
            $out[] = $e['detail'];
        }
    }
    return $out;
}

function recordsWithLive(Harness $h, $uniqueid)
{
    $st = $h->store->pdo()->prepare('SELECT COUNT(*) FROM opencallback_calls WHERE live_uniqueid = ?');
    $st->execute([$uniqueid]);
    return (int) $st->fetchColumn();
}

test('a caller who returns in time carries their priority', function () {
    $h = new Harness();
    $u = waitedLine($h);
    $h->store->updateCall($h->call($u[2])['id'], ['priority' => 20]);
    $h->hangup($u[2]);
    eq('lost', $h->call($u[2])['state']);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok($r['found']);
    eq(20, $r['prio']);
});

test('a moved caller who drops gets the same place back', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = [1 => $h->join('6045550001'), 2 => $h->join('6045550002'), 3 => $h->join('6045550003')];
    // As the queue reports it after the third caller was moved to the front.
    $h->line['400'] = [$u[3], $u[1], $u[2]];
    $h->prio[$u[3]] = 10;
    $h->tick(120);
    eq(10, $h->call($u[3])['priority']);
    $h->hangup($u[3]);
    eq('lost', $h->call($u[3])['state']);
    $r = $h->flow->queueJoin('400', 'again1', '6045550003');
    ok($r['found']);
    eq(1, $r['position']);
    eq(10, $r['prio']);
});

test('a call sent to the front gets a record at the front priority', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'n1', '6045550009', 100000, 'front', '', 'Nina', 'PJSIP/x-1');
    eq(false, $r['found']);
    eq(100000, $r['prio']);
    $c = $h->store->callByLive('n1');
    eq($c['id'], $r['session']);
    eq('waiting', $c['state']);
    eq(100000, $c['priority']);
    eq('+16045550009', $c['number']);
    eq('Nina', $c['cidname']);
    eq('PJSIP/x-1', $c['channel']);
    eq(['sent to the front'], historyOf($h, $c['id'], 'placed'));
});

test('the next call sent to the front goes behind the first', function () {
    $h = new Harness();
    $h->flow->queueJoin('400', 'n1', '6045550009', 100000, 'front');
    $r = $h->flow->queueJoin('400', 'n2', '6045550010', 100000, 'front');
    eq(99999, $r['prio']);
    eq(99999, $h->store->callByLive('n2')['priority']);
});

test('the record made at the join step is the one the service uses', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'n1', '6045550009', 100000, 'front');
    $h->prio['n1'] = 100000;
    $h->join('6045550009', 'n1');
    $h->tick(1);
    eq(1, recordsWithLive($h, 'n1'));
    $c = $h->call('n1');
    eq($r['session'], $c['id'], 'the service carried on with the record the join step made');
    eq(['sent to the front'], historyOf($h, $c['id'], 'placed'));
    eq(100000, $c['priority']);
    eq(1, $c['position']);
    eq(1, count(historyOf($h, $c['id'], 'joined')));
});

test('a call put in takes up the caller\'s saved place', function () {
    $h = new Harness();
    $u = waitedLine($h);
    $h->hangup($u[2]);
    $r = $h->flow->queueJoin('400', 'x1', '6045550002', 30, 'put', 'Dana');
    ok($r['found']);
    eq(30, $r['prio']);
    eq(0, $r['welcome']);
    $c = $h->store->call($r['session']);
    eq(30, $c['priority']);
    eq('requeued', $c['state']);
    eq('x1', $c['live_uniqueid']);
    eq(1, count($h->store->activeForNumber('+16045550002')));
    eq(['put in by Dana; saved place taken up'], historyOf($h, $c['id'], 'placed'));
});

test('a caller with a saved place who comes in through the front destination goes to the front', function () {
    $h = new Harness();
    $u = waitedLine($h);
    $h->hangup($u[2]);
    $r = $h->flow->queueJoin('400', 'f1', '6045550002', 100000, 'front');
    ok($r['found']);
    eq(100000, $r['prio']);
    eq(1, $r['position']);
    eq(100000, $h->store->call($r['session'])['priority']);
    eq(['sent to the front; saved place taken up'], historyOf($h, $r['session'], 'placed'));
});

test('a caller with a queue priority gets their record at the join step', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'q1', '6045550008', 5);
    eq(false, $r['found']);
    eq('', $r['prio']);
    $c = $h->store->callByLive('q1');
    eq(5, $c['priority']);
    eq('waiting', $c['state']);
    eq([], historyOf($h, $c['id'], 'placed'));
});

test('an ordinary caller gets no record at the join step', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'p1', '6045550007');
    eq(false, $r['found']);
    eq('', $r['prio']);
    eq(null, $h->store->callByLive('p1'));
});

test('an unknown mark or a priority that is not a number is ignored', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'p2', '6045550007', 0, 'banana');
    eq(false, $r['found']);
    eq('', $r['prio']);
    eq(null, $h->store->callByLive('p2'));
    $r = $h->flow->queueJoin('400', 'p3', '6045550007', 'abc', '');
    eq('', $r['prio']);
    eq(null, $h->store->callByLive('p3'));
});

test('the name is cleaned on its way into the history', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'x2', '6045550006', 30, 'put', "Dana, \"boss\"\n" . str_repeat('x', 200));
    $detail = historyOf($h, $r['session'], 'placed')[0];
    eq('put in by Dana boss', substr($detail, 0, 19));
    ok(!preg_match('/[,"\r\n]/', $detail), 'no comma, quote or line break: ' . $detail);
    eq(strlen('put in by ') + 40, strlen($detail));
});

test('a call put in with no name says so plainly', function () {
    $h = new Harness();
    $r = $h->flow->queueJoin('400', 'x3', '6045550006', 30, 'put', '');
    eq(['put in'], historyOf($h, $r['session'], 'placed'));
    eq(30, $r['prio']);
});

test('back from the call back menu carries the priority', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $id = $h->call($a)['id'];
    $h->store->updateCall($id, ['priority' => 20]);
    $h->pressKey($a);
    $r = $h->flow->returnToQueue($id, 'u9');
    ok($r['ok']);
    eq(20, $r['prio']);
});

test('accepting a call back carries the priority', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->store->updateCall($r['session'], ['priority' => 20]);
    $h->tick(1);
    eq('calling', $h->store->call($r['session'])['state']);
    $h->flow->callbackAnswered($r['session']);
    $accepted = $h->flow->callbackAccept($r['session'], 'cb1');
    ok($accepted['ok']);
    eq(20, $accepted['prio']);
});

test('a caller with a queue priority who rings in again cancels the place that was being kept', function () {
    $h = new Harness(['rescue_rejoin' => 0]);
    $u = waitedLine($h);
    $h->hangup($u[2]);
    eq('lost', $h->call($u[2])['state']);
    $r = $h->flow->queueJoin('400', 'q1', '6045550002', 5);
    eq(false, $r['found']);
    eq('cancelled', $h->call($u[2])['state']);
    eq(1, count($h->store->activeForNumber('+16045550002')));
});
