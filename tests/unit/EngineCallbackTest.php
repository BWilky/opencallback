<?php
/* Asking for a call back from the phone menu, and being called back. */

test('asking for a call back saves the place and confirms it by text', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $r = $h->requestCallback($b);
    ok($r['ok']);
    eq(2, $r['place']);
    $c = $h->call($b);
    eq('held', $c['state']);
    eq('ivr', $c['requested_via']);
    eq('6045550002', $c['dial']);
    eq('+16045550002', $c['number']);
    $h->tick(1);
    $t = $h->texts('+16045550002');
    eq(1, count($t));
    contains('number 2', $t[0]);
    $h->tick(5);
    eq(1, count($h->texts('+16045550002')), 'confirmed once');
});

test('nobody is called back while callers ahead are still waiting', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $h->requestCallback($b);
    $h->tick(60);
    eq([], $h->pbx->calls);
});

test('the caller is called back when they reach the front', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $r = $h->requestCallback($b);
    $h->tick(60);
    $h->answer($a);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $call = $h->pbx->last();
    eq($r['session'], $call['session']);
    eq('6045550002', $call['dial']);
    eq('Acme <6045550100>', $call['cid']);
    eq(30, $call['timeout']);
    eq('calling', $h->call($b)['state']);
    contains('calling you now', $h->lastText('+16045550002'));
    $h->tick(1);
    eq(1, count($h->pbx->calls), 'called once');
});

test('the number prepend is put in front of the number dialled', function () {
    $h = new Harness(['numprepend' => '9']);
    $a = $h->join('6045550001');
    $h->tick(5);
    $h->requestCallback($a);
    $h->tick(1);
    eq('96045550001', $h->pbx->last()['dial']);
});

test('with a free agent a saved place just behind a ringing caller is called too', function () {
    $h = new Harness();
    $h->agents(2, 0);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $h->requestCallback($b);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('nobody is called back when no agent is logged in', function () {
    $h = new Harness();
    $h->agents(0, 0);
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(30);
    eq([], $h->pbx->calls);
    $h->agents(1);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('a paused agent does not count as logged in', function () {
    $h = new Harness();
    $h->members['400'] = [['status' => 1, 'paused' => true, 'incall' => false]];
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(30);
    eq([], $h->pbx->calls);
});

test('the profile can ask for a free agent before calling back', function () {
    $h = new Harness(['agents' => 'free']);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(30);
    eq([], $h->pbx->calls);
    $h->agents(1, 0);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('the profile can call back without looking at agents', function () {
    $h = new Harness(['agents' => 'none']);
    $h->agents(0, 0);
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('call backs wait for the allowed hours', function () {
    $h = new Harness(['cbtiming' => 1, 'cbstarttime' => '13:00', 'cbendtime' => '17:00']);
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(60);
    eq([], $h->pbx->calls, 'it is noon in Vancouver');
    $h->tick(3600);
    eq(1, count($h->pbx->calls));
});

test('a call back can start a few places before the front', function () {
    $h = new Harness(['call_at_place' => 2]);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $h->requestCallback($b);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('accepting the call back joins the queue at the saved place and ends with an agent', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $r = $h->requestCallback($b);
    $c = $h->join('6045550003');
    $d = $h->join('6045550004');
    $h->tick(60);
    $h->answer($a);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $h->engine->onOriginateResponse($r['session'], 1, true, '4');
    $live = $h->acceptCallback($r['session']);
    eq([$live, $c, $d], $h->line['400']);
    $s = $h->store->call($r['session']);
    eq('requeued', $s['state']);
    eq($live, $s['live_uniqueid']);
    $h->tick(1);
    eq(1, $h->store->call($r['session'])['position']);
    $h->answer($live, 'Agent Two');
    $s = $h->store->call($r['session']);
    eq('done', $s['state']);
    eq('answered', $s['result']);
    eq('Agent Two', $s['agent']);
    eq(1, count($h->pbx->calls));
});

test('a failed call is tried again after the retry delay, with a text', function () {
    $h = new Harness(['retries' => 2, 'retrydelay' => 120]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $h->engine->onOriginateResponse($r['session'], 1, false, '1');
    $s = $h->store->call($r['session']);
    eq('held', $s['state']);
    eq(1, $s['attempts']);
    $h->tick(1);
    contains('tried to call', $h->lastText('+16045550001'));
    $h->tick(118);
    eq(1, count($h->pbx->calls));
    $h->tick(1);
    eq(2, count($h->pbx->calls));
    eq(2, $h->pbx->last()['attempt']);
});

test('after the last try the place is kept for a while so the caller can ring in', function () {
    $h = new Harness(['retries' => 1, 'retrydelay' => 60, 'rescue_minutes' => 10]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->engine->onOriginateResponse($r['session'], 1, false, '1');
    $h->tick(60);
    $h->engine->onOriginateResponse($r['session'], 2, false, '1');
    $s = $h->store->call($r['session']);
    eq('lost', $s['state']);
    eq('missed', $s['lost_reason']);
    $h->tick(1);
    contains("couldn't reach you", $h->lastText('+16045550001'));
    $h->tick(601);
    $s = $h->store->call($r['session']);
    eq('failed', $s['state']);
    eq(2, count($h->pbx->calls));
});

test('with lost-call saving off, the last failed try ends the call back', function () {
    $h = new Harness(['retries' => 0, 'rescue' => 0]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->engine->onOriginateResponse($r['session'], 1, false, '5');
    eq('failed', $h->store->call($r['session'])['state']);
});

test('an old answer to an earlier try is ignored', function () {
    $h = new Harness(['retries' => 3, 'retrydelay' => 60]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->engine->onOriginateResponse($r['session'], 1, false, '1');
    $h->tick(60);
    eq(2, count($h->pbx->calls));
    $h->engine->onOriginateResponse($r['session'], 1, false, '1');
    eq('calling', $h->store->call($r['session'])['state']);
    eq(2, $h->store->call($r['session'])['attempts']);
});

test('picking up without pressing a key counts as a failed try', function () {
    $h = new Harness(['retries' => 2, 'retrydelay' => 60]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->engine->onOriginateResponse($r['session'], 1, true, '4');
    $ans = $h->flow->callbackAnswered($r['session']);
    ok($ans['ok']);
    $h->flow->callbackHangup($r['session']);
    $s = $h->store->call($r['session']);
    eq('held', $s['state']);
    eq($h->clock->now() + 60, $s['next_attempt_at']);
});

test('a call back that nobody resolves is given up as a failed try', function () {
    $h = new Harness(['retries' => 2, 'retrydelay' => 60, 'timeout' => 30]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->tick(30 + 200);
    eq('held', $h->store->call($r['session'])['state']);
});

test('declining the call back cancels it', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->flow->callbackAnswered($r['session']);
    $h->flow->callbackDecline($r['session']);
    $s = $h->store->call($r['session']);
    eq('cancelled', $s['state']);
    $h->tick(300);
    eq(1, count($h->pbx->calls));
});

test('two saved places and one agent are called one after the other', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $ra = $h->requestCallback($a);
    $rb = $h->requestCallback($b);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    eq($ra['session'], $h->pbx->last()['session']);
    $h->tick(5);
    eq(1, count($h->pbx->calls));
    $live = $h->acceptCallback($ra['session']);
    $h->answer($live);
    $h->agents(0, 1);
    $h->tick(1);
    eq(2, count($h->pbx->calls));
    eq($rb['session'], $h->pbx->last()['session']);
});

test('a saved place waiting for its next try does not hold up the next one', function () {
    $h = new Harness(['retries' => 3, 'retrydelay' => 300]);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $ra = $h->requestCallback($a);
    $rb = $h->requestCallback($b);
    $h->tick(1);
    $h->engine->onOriginateResponse($ra['session'], 1, false, '1');
    $h->tick(1);
    eq(2, count($h->pbx->calls));
    eq($rb['session'], $h->pbx->last()['session']);
});

test('call backs are refused once the profile has its maximum waiting', function () {
    $h = new Harness(['maxcallbacks' => 1]);
    $h->agents(0, 1);
    $x = $h->join('6045550009');
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    ok($h->requestCallback($a)['ok']);
    $r = $h->requestCallback($b);
    ok(!$r['ok']);
    eq('full', $r['reason']);
});

test('call backs are refused while the service is not running', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->clock->t += 120;
    $r = $h->requestCallback($a);
    ok(!$r['ok']);
    eq('down', $r['reason']);
});

test('a saved place is given up after the longest time allowed, with a text', function () {
    $h = new Harness(['max_hold_minutes' => 60]);
    $h->agents(0, 0);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(3599);
    eq('held', $h->store->call($r['session'])['state']);
    $h->tick(2);
    eq('expired', $h->store->call($r['session'])['state']);
    $h->tick(1);
    contains('call us again', $h->lastText('+16045550001'));
});

test('a different number can be given, if it fits the allowed patterns', function () {
    $h = new Harness(['patterns' => "NXXNXXXXXX\n1NXXNXXXXXX"]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a, '911');
    ok(!$r['ok']);
    eq('pattern', $r['reason']);

    $h = new Harness(['patterns' => "NXXNXXXXXX\n1NXXNXXXXXX"]);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a, '7785550123');
    ok($r['ok']);
    $s = $h->store->call($r['session']);
    eq('7785550123', $s['dial']);
    eq('+17785550123', $s['number']);
    $h->tick(1);
    eq(1, count($h->texts('+17785550123')));
    eq('7785550123', $h->pbx->last()['dial']);
});

test('a caller with a hidden number is asked for one', function () {
    $h = new Harness();
    $a = $h->join('anonymous');
    $h->tick(10);
    $h->pressKey($a);
    $r = $h->flow->requestInit($a, $h->profileId, '400', 0, 'anonymous', '');
    ok($r['ok']);
    eq('', $r['dial']);
});

test('a caller who changes their mind goes back to their place in the queue', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $c = $h->join('6045550003');
    $h->tick(10);
    $h->pressKey($b);
    $r = $h->flow->requestInit($b, $h->profileId, '400', 0, '6045550002', '');
    $back = $h->flow->returnToQueue($r['session'], $b);
    eq('400', $back['queue']);
    eq(2, $back['position']);
    $h->join('6045550002', $b, $back['position']);
    $h->tick(1);
    $s = $h->call($b);
    eq('requeued', $s['state']);
    eq(2, $s['position']);
    eq(3, count($h->store->activeCalls()));
});

test('a call back can be made to another queue than the one the caller left', function () {
    $h = new Harness(['cbqueue' => '401']);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->agents(1, 0, '401');
    $h->line['401'] = [];
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $h->flow->callbackAnswered($r['session']);
    $acc = $h->flow->callbackAccept($r['session'], 'cbx');
    eq('401', $acc['queue']);
});

test('the request works for a caller the service has not seen in a queue', function () {
    $h = new Harness();
    $r = $h->flow->requestInit('fresh1', $h->profileId, '400', 0, '6045550007', 'Pat');
    ok($r['ok']);
    eq('6045550007', $r['dial']);
    $done = $h->flow->requestCommit($r['session'], $r['dial'], '');
    ok($done['ok']);
    $s = $h->store->call($r['session']);
    eq('held', $s['state']);
    eq('400', $s['queue']);
    eq($h->clock->now(), $s['joined_at']);
});

test('every step of a call back is written to the call history', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $events = array_column($h->store->eventsForCall($r['session']), 'event');
    ok(in_array('joined', $events), 'joined');
    ok(in_array('requested', $events), 'requested');
    ok(in_array('calling', $events), 'calling');
});

test('a call back cannot be saved when there is no queue to come back to', function () {
    $h = new Harness();
    $r = $h->flow->requestInit('fresh2', $h->profileId, '', 0, '6045550007', 'Pat');
    ok(!$r['ok']);
    eq('noqueue', $r['reason']);
});

test('the number is dialled in the format the profile asks for', function () {
    $h = new Harness(['dial_format' => 'e164', 'numprepend' => '']);
    $a = $h->join('6045550001');
    $h->tick(5);
    $h->requestCallback($a);
    $h->tick(1);
    eq('+16045550001', $h->pbx->last()['dial']);

    $h = new Harness(['dial_format' => 'national', 'numprepend' => '9']);
    $a = $h->join('+16045550001');
    $h->tick(5);
    $h->requestCallback($a);
    $h->tick(1);
    eq('96045550001', $h->pbx->last()['dial']);
});

test('a caller who hangs up in the call back menu keeps their place like any lost caller', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $h->pressKey($b);
    $r = $h->flow->requestInit($b, $h->profileId, '400', 0, '6045550002', '');
    $h->flow->menuHangup($r['session']);
    $s = $h->store->call($r['session']);
    eq('lost', $s['state']);
    eq('hangup', $s['lost_reason']);
    $h->tick(10);
    contains('lost your call', $h->lastText('+16045550002'));
});

test('hanging up in the menu after saving a call back changes nothing', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $r = $h->requestCallback($b);
    $h->flow->menuHangup($r['session']);
    eq('held', $h->store->call($r['session'])['state']);
});
