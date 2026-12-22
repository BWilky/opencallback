<?php
/* Guards: which numbers may be called, a separate call back queue, and staying sound when things go wrong. */
use FreePBX\modules\Opencallback\Texter;

test('with no dial patterns, only numbers of the profile\'s own country can be keyed in', function () {
    foreach (['011442079460958', '00442079460958', '442079460958', '9005551234', '19765551234'] as $number) {
        $h = new Harness();
        $a = $h->join('6045550001');
        $h->tick(10);
        $r = $h->requestCallback($a, $number);
        ok(!$r['ok'], $number . ' was accepted');
        eq('pattern', $r['reason']);
    }
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    ok($h->requestCallback($a, '17785550123')['ok']);
});

test('a caller from another country is offered their own number only if the dial patterns allow it', function () {
    $h = new Harness();
    $a = $h->join('+442079460958');
    $h->tick(10);
    $h->pressKey($a);
    $r = $h->flow->requestInit($a, $h->profileId, '400', 0, '+442079460958', '');
    ok($r['ok']);
    eq('', $r['dial'], 'they are asked for a number instead');

    $h = new Harness(['patterns' => '44XXXXXXXXXX']);
    $a = $h->join('+442079460958');
    $h->tick(10);
    $h->pressKey($a);
    $r = $h->flow->requestInit($a, $h->profileId, '400', 0, '+442079460958', '');
    eq('442079460958', $r['dial']);
});

test('a call back asked for by text is refused for a number the profile may not call', function () {
    $h = new Harness(['text_patterns' => "+1NXXNXXXXXX\n+44."]);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('+442079460958');
    $h->tick(120);
    $h->hangup($b);
    eq('lost', $h->call($b)['state']);
    $h->text('+442079460958', '1');
    eq('lost', $h->call($b)['state'], 'the place stays kept, but no call back is saved');
    $c = $h->join('+442079460958');
    $h->tick(60);
    $h->text('+442079460958', '1');
    eq(0, (int) $h->call($c)['armed']);
});

test('with a separate call back queue, the place is still the one in the queue the caller left', function () {
    $h = new Harness(['cbqueue' => '401']);
    $h->agents(0, 1);
    $h->agents(1, 0, '401');
    $h->line['401'] = [];
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $r = $h->requestCallback($b);
    eq('400', $h->store->call($r['session'])['queue']);
    eq(2, $r['place']);
    $h->tick(30);
    eq([], $h->pbx->calls, 'someone is still ahead in the queue they left');
    $h->answer($a);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    $h->flow->callbackAnswered($r['session']);
    $acc = $h->flow->callbackAccept($r['session'], 'cbx');
    eq('401', $acc['queue']);
    eq(1, $acc['position']);
    eq('401', $h->store->call($r['session'])['queue']);
});

test('with a separate call back queue, ringing in to the queue they left still takes up the place', function () {
    $h = new Harness(['cbqueue' => '401']);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $c = $h->join('6045550003');
    $h->tick(10);
    $req = $h->requestCallback($b);
    $h->tick(1);
    $r = $h->flow->queueJoin('400', 'again1', '6045550002');
    ok($r['found']);
    eq(2, $r['position']);
});

test('with a separate call back queue, agents are looked for in that queue', function () {
    $h = new Harness(['cbqueue' => '401']);
    $h->agents(1, 0);
    $h->agents(0, 0, '401');
    $h->line['401'] = [];
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(30);
    eq([], $h->pbx->calls, 'nobody is logged in to the call back queue');
    $h->agents(1, 0, '401');
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('a call back saved from the phone menu is not dialled while the caller is still hearing the goodbye', function () {
    $h = new Harness();
    $h->flow->settleSeconds = 8;
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->tick(1);
    eq([], $h->pbx->calls);
    contains('saved', $h->lastText('+16045550001'));
    $h->tick(6);
    eq([], $h->pbx->calls);
    $h->tick(2);
    eq(1, count($h->pbx->calls));
});

test('a recorded name can be added after the place is saved', function () {
    $h = new Harness();
    $h->agents(0, 0);
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->flow->requestName($r['session'], '/var/spool/asterisk/opencallback/x-1');
    eq('/var/spool/asterisk/opencallback/x-1', $h->store->call($r['session'])['recname']);
    eq('held', $h->store->call($r['session'])['state']);
});

test('when the phone system cannot take the call, no try is used up and no text says we are calling', function () {
    $h = new Harness();
    $h->pbx->refuse = true;
    $a = $h->join('6045550001');
    $h->tick(10);
    $r = $h->requestCallback($a);
    $h->tick(1);
    $h->tick(1);
    $s = $h->store->call($r['session']);
    eq('held', $s['state']);
    eq(0, $s['attempts']);
    foreach ($h->texts('+16045550001') as $t) {
        ok(strpos($t, 'calling you now') === false && strpos($t, 'tried to call') === false, 'sent: ' . $t);
    }
    $h->pbx->refuse = false;
    $h->tick(1);
    eq(1, $h->store->call($r['session'])['attempts']);
});

test('a caller who came back on the line while the service was busy is not dialled', function () {
    $h = new Harness(['comeback_place' => 0, 'first_after' => 60]);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(10);
    $r = $h->requestCallback($b);
    $h->tick(1);
    eq([], $h->pbx->calls);
    // Two agents come free, so b is due; but in the same round, while a's text is being sent,
    // b rings in again through the phone menu steps.
    $h->agents(2, 0);
    $h->sms->onSend = function () use ($h) {
        $h->sms->onSend = null;
        $h->flow->queueJoin('400', 'again1', '6045550002');
    };
    $h->tick(60);
    eq([], $h->pbx->calls);
    eq('requeued', $h->store->call($r['session'])['state']);
});

test('after the text service fails to answer, texts are held back for a minute rather than tried one by one', function () {
    $h = new Harness();
    $texter = new Texter($h->store, $h->sms, $h->clock);
    $p = $h->store->profile($h->profileId);
    $h->sms->failFor['+16045550001'] = 'down';
    ok(!$texter->send($p, null, '+16045550001', 'status', ['place' => 1]));
    ok(!$texter->send($p, null, '+16045550002', 'status', ['place' => 2]));
    eq(null, $h->sms->tries['+16045550002'] ?? null, 'not tried while the service is down');
    $h->clock->t += 61;
    ok($texter->send($p, null, '+16045550002', 'status', ['place' => 2]));
});

test('a refusal for one number does not hold back texts to others', function () {
    $h = new Harness();
    $texter = new Texter($h->store, $h->sms, $h->clock);
    $p = $h->store->profile($h->profileId);
    $h->sms->failFor['+16045550001'] = 'error';
    ok(!$texter->send($p, null, '+16045550001', 'status', ['place' => 1]));
    ok($texter->send($p, null, '+16045550002', 'status', ['place' => 2]));
});

test('a failed moving-up text to someone waiting for a call back is not retried every second', function () {
    $h = new Harness(['min_gap' => 30, 'min_places' => 1]);
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $c = $h->join('6045550003');
    $h->tick(60);
    $h->requestCallback($c);
    $h->tick(1);
    $before = $h->sms->tries['+16045550003'];
    $h->sms->failFor['+16045550003'] = 'error';
    $h->answer($a);
    $h->tick(40);
    $h->tick(1);
    $h->tick(1);
    $h->tick(1);
    eq($before + 1, $h->sms->tries['+16045550003']);
});

test('over-long or badly encoded caller details are cut to fit, not refused', function () {
    $h = new Harness();
    $uid = $h->join(str_repeat('6', 60), null, null, null, str_repeat('N', 300) . "\xC3\x28");
    $c = $h->call($uid);
    eq(40, strlen($c['cidnum']));
    ok(strlen($c['cidname']) <= 80, 'name is ' . strlen($c['cidname']) . ' long');
    ok(mb_check_encoding($c['cidname'], 'UTF-8'));
    $h->engine->onCallerJoin(str_repeat('q', 50), str_repeat('u', 90), 1, '6045550001', 'x', str_repeat('c', 300));
    $h->engine->onAgentConnect(str_repeat('q', 50), str_repeat('u', 90), str_repeat('A', 200));
    ok(true);
});

test('a caller\'s queue priority is picked up from the full picture of the queue', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->prio[$a] = 5;
    $h->tick(1);
    eq(5, $h->call($a)['priority']);
});

test('a setting can be read at any moment while it is being saved again', function () {
    $h = new Harness();
    $h->store->setSetting('daemon_heartbeat', '123');
    $h->store->setSetting('daemon_heartbeat', '456');
    eq('456', $h->store->setting('daemon_heartbeat'));
    eq(1, (int) $h->store->pdo()->query("SELECT COUNT(*) FROM opencallback_settings WHERE keyword = 'daemon_heartbeat'")->fetchColumn());
});
