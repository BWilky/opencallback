<?php
/* Telling callers on hold their place in line, counting saved places. */

function sayingHarness(array $over = [])
{
    return new Harness($over + ['say_place' => 1, 'say_first_after' => 30, 'say_every' => 90, 'texts' => 0]);
}

test('a caller on hold is told their place once they have waited long enough', function () {
    $h = sayingHarness();
    $u = $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(29);
    eq([], $h->pbx->said);
    $h->tick(1);
    eq([['id' => $h->call($u)['id'], 'channel' => 'PJSIP/trunk-' . $u, 'place' => 1]], $h->pbx->said);
});

test('the place they are told counts saved places ahead of them', function () {
    $h = sayingHarness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $h->tick(1);
    $h->requestCallback($a);
    // The second caller is now alone on the line, so the queue itself would call them number 1.
    $h->tick(30);
    $toB = array_values(array_filter($h->pbx->said, function ($s) use ($h, $b) {
        return $s['id'] === $h->call($b)['id'];
    }));
    eq(1, count($toB));
    eq(2, $toB[0]['place']);
});

test('it is said again after the interval, and not before', function () {
    $h = sayingHarness();
    $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(30);
    $h->tick(89);
    eq(1, count($h->pbx->said));
    $h->tick(1);
    eq(2, count($h->pbx->said));
});

test('nothing is said unless the profile asks for it', function () {
    $h = new Harness(['texts' => 0]);
    $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(600);
    eq([], $h->pbx->said);
});

test('a saved place has nobody on the line to tell', function () {
    $h = sayingHarness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $h->tick(1);
    $h->requestCallback($a);
    $h->tick(200);
    eq([], $h->pbx->said);
});

test('each time it is said is kept in the call\'s history', function () {
    $h = sayingHarness();
    $u = $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(30);
    $events = array_column($h->store->eventsForCall($h->call($u)['id']), 'detail', 'event');
    eq('place 1', $events['said'] ?? null);
});

test('it waits for the queue\'s own repeating announcement to pass', function () {
    $pdo = Harness::pdo();
    // FreePBX keeps a queue's settings in this table; this queue repeats its announcement every 60 seconds.
    $pdo->exec('CREATE TABLE IF NOT EXISTS queues_details (id VARCHAR(45), keyword VARCHAR(30), data VARCHAR(150), flags INT DEFAULT 0)');
    $pdo->exec("INSERT INTO queues_details (id, keyword, data) VALUES ('400', 'periodic-announce-frequency', '60')");
    try {
        $h = sayingHarness(['say_first_after' => 55]);
        $h->join('6045550001');
        $h->agents(0, 1);
        $h->tick(55);
        eq([], $h->pbx->said, 'it would run into the announcement at 60 seconds');
        $h->tick(10);
        eq([], $h->pbx->said, 'the announcement is playing');
        $h->tick(20);
        eq(1, count($h->pbx->said));
    } finally {
        $pdo->exec('DROP TABLE queues_details');
    }
});

test('an agent answering cuts it short', function () {
    $h = sayingHarness();
    $u = $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(30);
    $id = $h->call($u)['id'];
    $h->tick(2);
    $h->answer($u);
    eq([$id], $h->pbx->stopped);
});

test('an answer well after it was said stops nothing', function () {
    $h = sayingHarness();
    $u = $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(30);
    $h->tick(40);
    $h->answer($u);
    eq([], $h->pbx->stopped);
});

test('leaving for the call back menu cuts it short too', function () {
    $h = sayingHarness();
    $u = $h->join('6045550001');
    $h->agents(0, 1);
    $h->tick(30);
    $id = $h->call($u)['id'];
    $h->tick(3);
    $h->pressKey($u);
    eq([$id], $h->pbx->stopped);
});

test('a place the phone system could not be asked to say is tried again', function () {
    $h = sayingHarness();
    $h->join('6045550001');
    $h->agents(0, 1);
    $h->pbx->refuse = true;
    $h->tick(30);
    eq([], $h->pbx->said);
    $h->pbx->refuse = false;
    $h->tick(1);
    eq(1, count($h->pbx->said));
});
