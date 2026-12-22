<?php
/* Callers who drop off the line, and what they can do by text. */

function threeWaiting(Harness $h)
{
    return [1 => $h->join('6045550001'), 2 => $h->join('6045550002'), 3 => $h->join('6045550003')];
}

test('a caller who hangs up after waiting keeps their place and is told so by text', function () {
    $h = new Harness(['rescue_minutes' => 10, 'rescue_delay' => 5]);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $s = $h->call($u[2]);
    eq('lost', $s['state']);
    eq('hangup', $s['lost_reason']);
    eq($h->clock->now() + 600, $s['hold_until']);
    $h->tick(4);
    eq([], $h->texts('+16045550002'));
    $h->tick(1);
    $t = $h->texts('+16045550002');
    eq(1, count($t));
    contains('number 2', $t[0]);
    contains('12:12 PM', $t[0]);
    $h->tick(30);
    eq(1, count($h->texts('+16045550002')), 'told once');
});

test('a caller who hangs up straight away is not chased', function () {
    $h = new Harness(['rescue_min_wait' => 30]);
    $u = threeWaiting($h);
    $h->tick(10);
    $h->hangup($u[2]);
    $s = $h->call($u[2]);
    eq('abandoned', $s['state']);
    $h->tick(60);
    eq([], $h->texts('+16045550002'));
});

test('with lost-call saving off, hanging up ends it', function () {
    $h = new Harness(['rescue' => 0]);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    eq('abandoned', $h->call($u[2])['state']);
});

test('calling in again within the time puts the caller back in their place', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $later = $h->join('6045550004');
    $h->tick(30);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok($r['found']);
    eq(2, $r['position']);
    $h->join('6045550002', 'again1', $r['position']);
    eq([$u[1], 'again1', $u[3], $later], $h->line['400']);
    $h->tick(1);
    $active = $h->store->activeCalls();
    eq(4, count($active), 'no second record for the same caller');
    $s = $h->call('again1');
    eq('requeued', $s['state']);
    eq(2, $s['position']);
    eq($h->call($u[2])['id'], $s['id']);
});

test('calling in again before the text is due means no text', function () {
    $h = new Harness(['rescue_delay' => 20]);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $h->tick(5);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    $h->join('6045550002', 'again1', $r['position']);
    $h->tick(60);
    eq([], $h->texts('+16045550002'));
});

test('a new caller gets no saved place', function () {
    $h = new Harness();
    threeWaiting($h);
    $r = $h->flow->queueJoin('400', 'new1', '6045550099');
    ok(!$r['found']);
});

test('after the time runs out the place is gone', function () {
    $h = new Harness(['rescue_minutes' => 10]);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $h->tick(601);
    eq('abandoned', $h->call($u[2])['state']);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok(!$r['found']);
});

test('calling in again can be switched off while texts still offer a call back', function () {
    $h = new Harness(['rescue_rejoin' => 0]);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    eq('lost', $h->call($u[2])['state']);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok(!$r['found']);
});

test('a lost caller who replies 1 gets a call back when it is their turn', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $h->tick(10);
    $h->text('+16045550002', '1');
    $s = $h->call($u[2]);
    eq('held', $s['state']);
    eq('lost', $s['requested_via']);
    $h->tick(1);
    contains("We'll call you", $h->lastText('+16045550002'));
    eq([], $h->pbx->calls, 'someone is still ahead');
    $h->answer($u[1]);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    eq('6045550002', $h->pbx->last()['dial']);
});

test('a lost caller who replies 2 is called straight away and returns to their place', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $h->tick(10);
    $h->text('+16045550002', '2');
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $id = $h->call($u[2])['id'];
    $live = $h->acceptCallback($id);
    eq([$u[1], $live, $u[3]], $h->line['400']);
});

test('a caller on the line can reply to switch to a call back, then hang up', function () {
    $h = new Harness(['first_after' => 60, 'comeback_place' => 1]);
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->text('+16045550003', 'C');
    $s = $h->call($u[3]);
    eq('waiting', $s['state']);
    eq(1, (int) $s['armed']);
    contains('hang up', $h->lastText('+16045550003'));
    $h->hangup($u[3]);
    $s = $h->call($u[3]);
    eq('held', $s['state']);
    eq('sms', $s['requested_via']);
    $h->tick(10);
    $last = $h->lastText('+16045550003');
    contains("We'll call you", $last);
    ok(strpos($last, 'lost your call') === false, 'no lost-call text');
});

test('a caller on the line who asked for a call back but stays is simply answered', function () {
    $h = new Harness(['first_after' => 60, 'comeback_place' => 1]);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->text('+16045550003', '1');
    $h->answer($u[3]);
    eq('done', $h->call($u[3])['state']);
    $h->tick(60);
    eq([], $h->pbx->calls);
});

test('the reply to switch to a call back can be switched off', function () {
    $h = new Harness(['sms_callback' => 0, 'first_after' => 60, 'comeback_place' => 1]);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->text('+16045550003', 'C');
    eq(0, (int) $h->call($u[3])['armed']);
});

test('replying X cancels a waiting call back', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $r = $h->requestCallback($u[3]);
    $h->tick(1);
    $h->text('+16045550003', 'x');
    eq('cancelled', $h->store->call($r['session'])['state']);
    $h->tick(1);
    contains('cancelled', $h->lastText('+16045550003'));
    $h->answer($u[1]);
    $h->answer($u[2]);
    $h->tick(60);
    eq([], $h->pbx->calls);
});

test('replying ? gives the place in line', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->requestCallback($u[3]);
    $h->tick(1);
    $h->answer($u[1]);
    $h->tick(1);
    $h->text('+16045550003', '?');
    $h->tick(1);
    contains('number 2', $h->lastText('+16045550003'));
});

test('replying 2 to a waiting call back calls right away', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->requestCallback($u[3]);
    $h->tick(1);
    eq([], $h->pbx->calls);
    $h->text('+16045550003', 'now');
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('replying STOP ends the texts but keeps the call back', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $r = $h->requestCallback($u[3]);
    $h->tick(1);
    $n = count($h->texts('+16045550003'));
    $h->text('+16045550003', 'STOP');
    $h->answer($u[1]);
    $h->answer($u[2]);
    $h->tick(1);
    eq($n, count($h->texts('+16045550003')));
    eq(1, count($h->pbx->calls));
    eq('optout', $h->store->numberStatus('+16045550003'));
});

test('replying START lets texts go out again', function () {
    $h = new Harness();
    $h->text('+16045550003', 'STOP');
    $h->text('+16045550003', 'start');
    eq('', $h->store->numberStatus('+16045550003'));
});

test('a reply that makes no sense gets one short help text', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $h->requestCallback($u[3]);
    $h->tick(1);
    $n = count($h->texts('+16045550003'));
    $h->text('+16045550003', 'what is this');
    $h->tick(1);
    eq($n + 1, count($h->texts('+16045550003')));
    $h->text('+16045550003', 'hello??');
    $h->tick(1);
    eq($n + 1, count($h->texts('+16045550003')), 'help is not repeated straight away');
});

test('a text from a number with nothing going on is ignored', function () {
    $h = new Harness();
    $h->text('+16045550077', '1');
    $h->tick(1);
    eq([], $h->texts());
});

test('incoming texts are kept in the log', function () {
    $h = new Harness();
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $h->text('+16045550002', '1');
    $rows = $h->store->textsForCall($h->call($u[2])['id']);
    $in = array_values(array_filter($rows, function ($r) {
        return $r['direction'] === 'in';
    }));
    eq(1, count($in));
    eq('1', $in[0]['body']);
});

test('a caller is saved at most as often as the profile allows', function () {
    $h = new Harness(['max_rescues' => 1]);
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    $h->join('6045550002', 'again1', $r['position']);
    $h->tick(60);
    $h->hangup('again1');
    eq('abandoned', $h->call('again1')['state']);
});

test('someone with a call back waiting who rings in themselves goes back to their place', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $u = threeWaiting($h);
    $h->tick(60);
    $req = $h->requestCallback($u[2]);
    $h->tick(1);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok($r['found']);
    eq(2, $r['position']);
    $h->join('6045550002', 'again1', $r['position']);
    $h->answer($u[1]);
    $h->tick(5);
    eq([], $h->pbx->calls, 'no call back: they are on the line again');
    eq('requeued', $h->store->call($req['session'])['state']);
});

test('a lost caller who rings in without the queue hook starts again and the old place is dropped', function () {
    $h = new Harness();
    $u = threeWaiting($h);
    $h->tick(120);
    $h->hangup($u[2]);
    $new = $h->join('6045550002');
    $old = $h->call($u[2]);
    eq('cancelled', $old['state']);
    eq('waiting', $h->call($new)['state']);
});
