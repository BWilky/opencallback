<?php
/* Moving a caller, or a saved place, to the front or to a place. */
use FreePBX\modules\Opencallback\Engine;
use FreePBX\modules\Opencallback\Texter;

/** Four callers who joined ten seconds apart, every agent busy, commands on. Returns [harness, unique ids 1 to 4]. */
function moveLine(array $profile = [])
{
    $h = new Harness($profile);
    $h->store->setSetting('commands', '1');
    $h->agents(0, 1);
    $u = [];
    foreach ([1 => '6045550001', 2 => '6045550002', 3 => '6045550003', 4 => '6045550004'] as $n => $cid) {
        $u[$n] = $h->join($cid);
        $h->tick(10);
    }
    return [$h, $u];
}

function move(Harness $h, $uid, $place, array $more = [])
{
    return $h->command($more + ['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($uid)['id'], 'Place' => (string) $place]);
}

/** The place each of these callers has in the module's records. */
function placesOf(Harness $h, array $uids)
{
    $out = [];
    foreach ($uids as $uid) {
        $out[] = $h->call($uid)['position'];
    }
    return $out;
}

function reseats(Harness $h)
{
    $out = [];
    foreach ($h->pbx->logged('reseat') as $a) {
        $out[] = [$a['channel'], $a['priority']];
    }
    return $out;
}

/** Caller ID numbers of the pretend callers with these last digits. */
function numbers(...$digits)
{
    $out = [];
    foreach ($digits as $n) {
        $out[] = '604555000' . $n;
    }
    return $out;
}

test('a caller is moved to an exact place and the queue itself agrees', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[4], 2, ['By' => 'Dana', 'Ref' => 'm1']);
    eq(['Ref' => 'm1', 'Do' => 'move', 'Queue' => '400', 'Ok' => '1', 'Call' => (string) $h->call($u[4])['id'], 'Uniqueid' => $u[4],
        'From' => '4', 'Place' => '2', 'By' => 'Dana'], $r);
    eq(numbers(1, 4, 2, 3), $h->order());
    $h->tick(0);
    eq([1, 3, 4, 2], placesOf($h, $u));
});

test('the places in the records are right as soon as a move is answered', function () {
    list($h, $u) = moveLine();
    move($h, $u[4], 2);
    eq([1, 3, 4, 2], placesOf($h, $u), 'no waiting for the service\'s next round');
});

test('a caller is moved down', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[1], 3);
    eq(['1', '3'], [$r['From'], $r['Place']]);
    eq(numbers(2, 3, 1, 4), $h->order());
});

test('the changes go front to back with the moved caller last', function () {
    list($h, $u) = moveLine();
    move($h, $u[4], 3);
    eq([['PJSIP/trunk-' . $u[1], 30], ['PJSIP/trunk-' . $u[2], 20], ['PJSIP/trunk-' . $u[4], 10]], reseats($h));
    eq(numbers(1, 2, 4, 3), $h->order());
});

test('front keeps the order callers were sent in', function () {
    list($h, $u) = moveLine();
    eq('1', move($h, $u[3], 'front')['Place']);
    eq('2', move($h, $u[4], 'front')['Place']);
    eq(numbers(3, 4, 1, 2), $h->order());
    eq('1', move($h, $u[3], 'FRONT')['Place'], 'already at the front: left where they are');
    eq(numbers(3, 4, 1, 2), $h->order());
});

test('place 1 goes ahead of callers sent to the front', function () {
    list($h, $u) = moveLine();
    move($h, $u[3], 'front');
    eq('1', move($h, $u[4], 1)['Place']);
    eq(numbers(4, 3, 1, 2), $h->order());
});

test('a caller can be named by unique id', function () {
    list($h, $u) = moveLine();
    $r = $h->command(['Do' => 'move', 'Queue' => '400', 'Uniqueid' => $u[4], 'Place' => '1']);
    eq('1', $r['Ok']);
    eq((string) $h->call($u[4])['id'], $r['Call']);
    eq(numbers(4, 1, 2, 3), $h->order());
});

test('a place past the end is the last place', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[1], '999999999999');
    eq(['1', '4'], [$r['Ok'], $r['Place']]);
    eq(numbers(2, 3, 4, 1), $h->order());
});

test('a caller moved to the back who drops and rings back is still at the back', function () {
    list($h, $u) = moveLine();
    move($h, $u[1], 4);
    $h->tick(120);
    $h->hangup($u[1]);
    eq('lost', $h->call($u[1])['state']);
    $h->tick(5);
    eq(4, $h->call($u[1])['position'], 'their saved place is the last');
    $r = $h->flow->queueJoin('400', 'again1', '6045550001');
    eq(4, $r['position']);
    $h->prio['again1'] = $r['prio'];
    $h->join('6045550001', 'again1', $r['position']);
    eq(numbers(2, 3, 4, 1), $h->order());
});

test('a caller ahead of someone moved to the back stays ahead when they ask for a call back', function () {
    list($h, $u) = moveLine();
    move($h, $u[1], 4);
    $saved = $h->requestCallback($u[4])['session'];
    $ids = array_column($h->flow->lineRows('400'), 'id');
    eq([$h->call($u[2])['id'], $h->call($u[3])['id'], $saved, $h->call($u[1])['id']], $ids);
});

test('a caller ahead who is answered as the change is made does not spoil the answer', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '3', 'By' => 'Dana']);
    $h->pump(1);
    $h->answer($u[1]);
    $h->pump();
    $r = $h->results()[0];
    eq(['1', '4', '2'], [$r['Ok'], $r['From'], $r['Place']], 'they are behind 02 as asked; 01 has gone');
    eq(numbers(2, 4, 3), $h->order());
    eq(['from place 4 to place 2 by Dana'], historyOf($h, $h->call($u[4])['id'], 'moved'));
});

test('a move that could not be checked in time is still written down', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '1', 'By' => 'Dana']);
    $h->pump(1);
    $h->pbx->asked = [];
    $h->clock->t += 5;
    $h->moves->tick();
    eq('timeout', $h->results()[0]['Error']);
    eq(['asked to go from place 4 to place 1 by Dana; not confirmed'], historyOf($h, $h->call($u[4])['id'], 'moved'));
});

test('a call id too long to be one is not cut down to another call\'s', function () {
    $h = new Harness();
    $h->store->setSetting('commands', '1');
    $h->store->insertCall(['id' => 123456789, 'queue' => '400', 'state' => 'waiting', 'uniqueid' => 'big1', 'live_uniqueid' => 'big1',
        'cidnum' => '6045550001', 'number' => '+16045550001', 'joined_at' => $h->clock->now(), 'position' => 1]);
    $h->line['400'] = ['big1'];
    $h->cids['big1'] = ['6045550001', ''];
    $h->joined['big1'] = $h->clock->now();
    $h->tick(1);
    eq(123456789, $h->call('big1')['id']);
    $r = $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => '1234567890123', 'Place' => '1']);
    eq(['0', 'no_such_call'], [$r['Ok'], $r['Error']]);
});

test('moving to the place they already have changes nothing', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[2], 2);
    eq(['1', '2', '2'], [$r['Ok'], $r['From'], $r['Place']]);
    eq([], reseats($h));
    eq([], historyOf($h, $h->call($u[2])['id'], 'moved'));
});

test('each change is stored at once and the history says who', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '2',
        'By' => "Dana, \"boss\"\n"]);
    $h->pump(1);
    eq([20, 0, 0, 10], [$h->call($u[1])['priority'], $h->call($u[2])['priority'], $h->call($u[3])['priority'], $h->call($u[4])['priority']],
        'saved as soon as the phone system is asked');
    $h->pump();
    eq('Dana boss', $h->results()[0]['By']);
    eq(['from place 4 to place 2 by Dana boss'], historyOf($h, $h->call($u[4])['id'], 'moved'));
    eq([], historyOf($h, $h->call($u[1])['id'], 'moved'), 'those who only made room have nothing in their history');
});

test('a move with no name says so plainly', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[4], 1);
    eq('', $r['By']);
    eq(['from place 4 to place 1'], historyOf($h, $h->call($u[4])['id'], 'moved'));
});

test('between a change and the next picture the service holds off', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '1']);
    $h->pump(1);
    ok($h->engine->queueFacts('400')[1] > 3600, 'the queue is not trusted while the change is on its way');
    $h->pump();
    eq(0, $h->engine->queueFacts('400')[1]);
});

test('a saved place can be moved to the front', function () {
    list($h, $u) = moveLine();
    $saved = $h->requestCallback($u[2])['session'];
    $h->tick(1);
    eq([], $h->pbx->calls);
    $r = $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $saved, 'Place' => 'front']);
    eq(['1', '2', '1', ''], [$r['Ok'], $r['From'], $r['Place'], $r['Uniqueid']]);
    eq(100000, $h->store->call($saved)['priority']);
    eq([], reseats($h));
    eq($saved, $h->flow->lineRows('400')[0]['id']);
    eq(numbers(1, 3, 4), $h->order(), 'nobody on the line was touched');
});

test('a saved place moved to the front is called back', function () {
    list($h, $u) = moveLine();
    $saved = $h->requestCallback($u[2])['session'];
    $h->tick(1);
    eq([], $h->pbx->calls, 'second in line with no agent free: not yet');
    $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $saved, 'Place' => 'front']);
    $h->agents(1);
    $h->tick(1);
    eq(1, count($h->pbx->calls));
    eq($saved, $h->pbx->last()['session']);
});

test('on an Asterisk that cannot re-seat nothing is changed', function () {
    list($h, $u) = moveLine();
    $h->moves->setAsterisk('18.19.0');
    $r = move($h, $u[4], 2);
    eq(['0', 'unsupported'], [$r['Ok'], $r['Error']]);
    eq([], reseats($h));
    foreach ($u as $uid) {
        eq(0, $h->call($uid)['priority']);
    }
    eq(numbers(1, 2, 3, 4), $h->order());
});

test('a saved place still moves on such an Asterisk', function () {
    list($h, $u) = moveLine();
    $h->moves->setAsterisk('18.19.0');
    $saved = $h->requestCallback($u[2])['session'];
    $r = $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $saved, 'Place' => 'front']);
    eq(['1', '1'], [$r['Ok'], $r['Place']]);
});

test('old place: a late returner is put where they would be', function () {
    list($h, $u) = moveLine(['rescue' => 0]);
    $first = $h->call($u[2])['id'];
    $h->hangup($u[2]);
    $h->tick(30);
    $again = $h->join('6045550002');
    $h->tick(1);
    eq(numbers(1, 3, 4, 2), $h->order());
    $r = move($h, $again, 'old', ['By' => 'Dana']);
    eq(['1', '4', '2', (string) $first], [$r['Ok'], $r['From'], $r['Place'], $r['Old']]);
    eq(numbers(1, 2, 3, 4), $h->order());
    eq(['from place 4 to place 2 by Dana; their old place, from call ' . $first], historyOf($h, $h->call($again)['id'], 'moved'));
});

test('old place with nothing to go by is refused', function () {
    list($h, $u) = moveLine();
    $r = move($h, $u[4], 'old');
    eq(['0', 'no_old_place'], [$r['Ok'], $r['Error']]);
    eq([], reseats($h));
});

test('a call that does not exist or is in another queue is not found', function () {
    list($h, $u) = moveLine();
    eq('no_such_call', $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => '99999', 'Place' => '1'])['Error']);
    eq('no_such_call', $h->command(['Do' => 'move', 'Queue' => '400', 'Uniqueid' => 'nobody', 'Place' => '1'])['Error']);
    $other = $h->join('6045550009', null, null, '401');
    $h->tick(1);
    eq('no_such_call', move($h, $other, 1)['Error']);
    eq([], reseats($h));
});

test('a caller answered before the picture is reported gone', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '1']);
    $h->answer($u[4]);
    $h->pump();
    eq(['0', 'gone'], [$h->results()[0]['Ok'], $h->results()[0]['Error']]);
    eq([], reseats($h));
});

test('a caller answered between the change and the check is reported gone', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '1']);
    $h->pump(1);
    eq(1, count(reseats($h)), 'the change has been asked for');
    $h->answer($u[4]);
    $h->pump();
    eq(['0', 'gone'], [$h->results()[0]['Ok'], $h->results()[0]['Error']]);
    $h->tick(0);
    foreach ($h->store->activeCalls() as $c) {
        eq(0, $c['priority'], 'no priority is left behind on anyone still in line');
    }
    eq([], historyOf($h, $h->call($u[4])['id'], 'moved'));
});

test('a change the phone system refuses is reported with their real place', function () {
    list($h, $u) = moveLine();
    $h->pbx->refuseReseat['PJSIP/trunk-' . $u[4]] = true;
    $r = move($h, $u[4], 1);
    eq(['0', 'refused', '4', '4'], [$r['Ok'], $r['Error'], $r['From'], $r['Place']]);
    eq([], historyOf($h, $h->call($u[4])['id'], 'moved'));
    $h->tick(0);
    eq(0, $h->call($u[4])['priority'], 'the saved priority is put right');
    eq(numbers(1, 2, 3, 4), $h->order());
});

test('two commands in a row: the second is planned on the line the first left', function () {
    list($h, $u) = moveLine();
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[4])['id'], 'Place' => '1', 'Ref' => 'a']);
    $h->moves->onCommand(['Do' => 'move', 'Queue' => '400', 'Call' => (string) $h->call($u[3])['id'], 'Place' => '1', 'Ref' => 'b']);
    $h->pump();
    eq([['a', '1', '1'], ['b', '1', '1']], array_map(function ($r) {
        return [$r['Ref'], $r['Ok'], $r['Place']];
    }, $h->results()));
    eq(numbers(3, 4, 1, 2), $h->order());
});

test('a moved caller who drops and rings back in time gets the same place', function () {
    list($h, $u) = moveLine();
    move($h, $u[4], 1);
    $h->tick(120);
    $h->hangup($u[4]);
    eq('lost', $h->call($u[4])['state']);
    $h->tick(5);
    eq(1, $h->call($u[4])['position'], 'their saved place is still the first');
    $r = $h->flow->queueJoin('400', 'again1', '6045550004');
    eq([true, 1, 10], [$r['found'], $r['position'], $r['prio']]);
    $h->prio['again1'] = $r['prio'];
    $h->join('6045550004', 'again1', $r['position']);
    $h->tick(1);
    eq(numbers(4, 1, 2, 3), $h->order());
    eq(1, $h->call('again1')['position']);
});

test('a restarted service reads the raised priorities from the queue', function () {
    list($h, $u) = moveLine();
    move($h, $u[4], 2);
    $h->tick(0);
    $before = placesOf($h, $u);
    eq([1, 3, 4, 2], $before);
    $fresh = new Engine($h->store, $h->pbx, new Texter($h->store, $h->sms, $h->clock), $h->clock);
    foreach ($h->sync() as $queue => $callers) {
        $fresh->syncQueue($queue, $callers, $h->members[$queue] ?? []);
    }
    $fresh->tick();
    eq($before, placesOf($h, $u));
    eq([20, 0, 0, 10], [$h->call($u[1])['priority'], $h->call($u[2])['priority'], $h->call($u[3])['priority'], $h->call($u[4])['priority']]);
});
