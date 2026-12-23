<?php
/* The place a caller would have had, had they never left the line. */
use FreePBX\modules\Opencallback\Calls;

/** Three callers join ten seconds apart; with lost-call saving off, a hang-up simply ends a call. */
function oldPlaceLine()
{
    $h = new Harness(['rescue' => 0]);
    $u = [];
    foreach ([1 => '6045550001', 2 => '6045550002', 3 => '6045550003'] as $n => $cid) {
        $u[$n] = $h->join($cid);
        $h->tick(10);
    }
    return [$h, $u];
}

test('a caller who hung up and rang again has an old place', function () {
    list($h, $u) = oldPlaceLine();
    $first = $h->call($u[2])['id'];
    $h->hangup($u[2]);
    $h->tick(60);
    $again = $h->join('6045550002');
    $h->tick(1);
    $new = $h->call($again)['id'];
    $old = $h->flow->oldCall('+16045550002', '400', $new);
    eq($first, $old['id']);
    eq(2, $h->flow->oldPlace($old, $h->flow->lineEntries('400'), $new));
});

test('when everyone ahead has been answered the old place is 1', function () {
    list($h, $u) = oldPlaceLine();
    $h->hangup($u[2]);
    $h->tick(60);
    $again = $h->join('6045550002');
    $h->answer($u[1]);
    $h->tick(1);
    $new = $h->call($again)['id'];
    $old = $h->flow->oldCall('+16045550002', '400', $new);
    eq(1, $h->flow->oldPlace($old, $h->flow->lineEntries('400'), $new));
});

test('after four hours there is no old place', function () {
    list($h, $u) = oldPlaceLine();
    $h->hangup($u[2]);
    $h->tick(14401);
    $again = $h->join('6045550002');
    eq(null, $h->flow->oldCall('+16045550002', '400', $h->call($again)['id']));
});

test('just inside four hours there still is one', function () {
    list($h, $u) = oldPlaceLine();
    $h->hangup($u[2]);
    $h->tick(14400);
    $again = $h->join('6045550002');
    ok($h->flow->oldCall('+16045550002', '400', $h->call($again)['id']) !== null);
});

test('a caller with no number has none', function () {
    list($h) = oldPlaceLine();
    eq(null, $h->flow->oldCall('', '400'));
});

test('a call an agent answered since wipes it', function () {
    list($h, $u) = oldPlaceLine();
    $h->hangup($u[2]);
    $h->tick(30);
    $second = $h->join('6045550002');
    $h->tick(30);
    $h->answer($second);
    $h->tick(30);
    $third = $h->join('6045550002');
    eq(null, $h->flow->oldCall('+16045550002', '400', $h->call($third)['id']));
});

test('cut off twice: the place of the first call', function () {
    list($h, $u) = oldPlaceLine();
    $first = $h->call($u[2])['id'];
    $h->hangup($u[2]);
    $h->tick(30);
    $second = $h->join('6045550002');
    $h->tick(30);
    $h->hangup($second);
    $h->tick(30);
    $third = $h->join('6045550002');
    eq($first, $h->flow->oldCall('+16045550002', '400', $h->call($third)['id'])['id']);
});

test('a call to another queue does not count', function () {
    $h = new Harness(['rescue' => 0]);
    $other = $h->join('6045550002', null, null, '401');
    $h->tick(10);
    $h->hangup($other);
    $h->tick(10);
    $here = $h->join('6045550002');
    eq(null, $h->flow->oldCall('+16045550002', '400', $h->call($here)['id']));
});

test('a name is cleaned', function () {
    $name = Calls::cleanName("Dana, \"boss\"\n" . str_repeat('x', 200));
    eq('Dana boss', substr($name, 0, 9));
    eq(40, strlen($name));
    ok(!preg_match('/[,"\r\n]/', $name), 'no comma, quote or line break is left');
    eq('', Calls::cleanName(" \t\n"));
    eq('a.b_c@d-e 9', Calls::cleanName('a.b_c@d-e   9'));
    eq('Zoë Müller', Calls::cleanName('Zoë Müller'));
    eq('caf', Calls::cleanName("caf\xE9"), 'bytes that are not UTF-8 are dropped');
});

test('the line as rows', function () {
    $h = new Harness();
    $h->agents(0, 1);
    $a = $h->join('6045550001');
    $h->tick(10);
    $b = $h->join('6045550002');
    $h->tick(10);
    $h->requestCallback($a);
    $rows = $h->flow->lineRows('400');
    eq([$h->call($a)['id'], $h->call($b)['id']], array_column($rows, 'id'));
    eq([false, true], array_column($rows, 'real'));
    eq([1, 2], array_column($rows, 'place'));
    eq(['held', 'waiting'], array_column($rows, 'state'));
    eq([0, 0], array_column($rows, 'prio'));
    eq($h->call($a)['id'], $rows[0]['call']['id']);
});
