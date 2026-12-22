<?php
/* Keeping in step with the phone system. */

test('callers already waiting when the service starts are picked up with their wait so far', function () {
    $h = new Harness();
    $h->line['400'] = ['old1', 'old2'];
    $h->cids['old1'] = ['6045550001', ''];
    $h->cids['old2'] = ['6045550002', ''];
    $h->joined['old1'] = $h->clock->now() - 500;
    $h->joined['old2'] = $h->clock->now() - 100;
    $h->tick(0);
    $a = $h->call('old1');
    eq('waiting', $a['state']);
    eq($h->clock->now() - 500, $a['joined_at']);
    eq(1, $a['position']);
    eq('+16045550002', $h->call('old2')['number']);
});

test('a caller who disappears without a goodbye is closed after a while', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->line['400'] = [];
    $h->tick(30);
    eq('waiting', $h->call($a)['state']);
    $h->tick(120);
    eq('exited', $h->call($a)['state']);
});

test('an agent answering is recorded whichever order the news arrives in', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->engine->onAgentConnect('400', $a, 'Agent One');
    $h->engine->onCallerLeave('400', $a);
    eq('done', $h->call($a)['state']);
});

test('leaving by key press is not a lost call', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(120);
    $h->pressKey($a);
    eq('exited', $h->call($a)['state']);
    $h->tick(60);
    eq([], $h->texts());
});

test('no call backs are made on an out-of-date picture of the queue', function () {
    $h = new Harness();
    $a = $h->join('6045550001');
    $h->tick(10);
    $h->requestCallback($a);
    $h->clock->t += 120;
    $h->store->setSetting('daemon_heartbeat', (string) $h->clock->now());
    $h->engine->tick();
    eq([], $h->pbx->calls);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
});

test('texts arriving through the inbox are handled once', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(60);
    $r = $h->requestCallback($b);
    $h->tick(1);
    ok($h->store->inboxAdd('SMabc', '+16045550002', '+16045550100', 'X', $h->clock->now()));
    ok(!$h->store->inboxAdd('SMabc', '+16045550002', '+16045550100', 'X', $h->clock->now()), 'same text twice');
    $h->tick(1);
    eq('cancelled', $h->store->call($r['session'])['state']);
    eq([], $h->store->inboxPending());
});

test('old finished calls are cleared out after the days set', function () {
    $h = new Harness();
    $h->store->setSetting('retention_days', '30');
    $a = $h->join('6045550001');
    $h->answer($a);
    $id = $h->call($a)['id'];
    $h->clock->t += 31 * 86400;
    $h->engine->cleanUp();
    eq(null, $h->store->call($id));
});

test('the profiles and their queues can be read back', function () {
    $h = new Harness(['timeout' => 45]);
    $p = $h->store->queueProfile('400');
    eq('Main', $p['name']);
    eq(45, $p['timeout']);
    eq(2, $p['retries'], 'a setting that was not given has its default');
    eq(null, $h->store->queueProfile('999'));
});

test('no place-in-line texts are sent on an out-of-date picture of the queue', function () {
    $h = new Harness();
    foreach ([1, 2, 3, 4, 5] as $i) {
        $h->join('604555000' . $i);
    }
    $h->tick(10);
    $h->clock->t += 600;
    $h->engine->tick();
    eq([], $h->texts());
    $h->tick(1);
    eq(2, count($h->texts()));
});
