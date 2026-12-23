<?php
/* Putting a live call that is not in the queue into it, at the front or at a place. */

/** Three callers who joined ten seconds apart, every agent busy, commands on. Returns [harness, unique ids 1 to 3]. */
function putLine(array $profile = [])
{
    $h = new Harness($profile);
    $h->store->setSetting('commands', '1');
    $h->agents(0, 1);
    $u = [];
    foreach ([1 => '6045550001', 2 => '6045550002', 3 => '6045550003'] as $n => $cid) {
        $u[$n] = $h->join($cid);
        $h->tick(10);
    }
    return [$h, $u];
}

function put(Harness $h, $channel, $place, array $more = [])
{
    return $h->command($more + ['Do' => 'put', 'Queue' => '400', 'Channel' => $channel, 'Place' => (string) $place]);
}

/** The requests of these kinds made of the phone system so far. */
function asked(Harness $h, array $kinds)
{
    return array_values(array_filter($h->pbx->log, function ($a) use ($kinds) {
        return in_array($a['do'], $kinds, true);
    }));
}

test('a live call is put in at an exact place', function () {
    list($h, $u) = putLine();
    $ch = $h->live('6045550009');
    $r = put($h, $ch, 2, ['By' => 'Dana', 'Ref' => 'p1']);
    $c = $h->store->activeForNumber('+16045550009')[0];
    eq(['Ref' => 'p1', 'Do' => 'put', 'Queue' => '400', 'Ok' => '1', 'Channel' => $ch, 'Call' => (string) $c['id'], 'Place' => '2',
        'Joined' => '1', 'By' => 'Dana'], $r);
    eq(numbers(1, 9, 2, 3), $h->order());
    eq(['QUEUE_PRIO' => '10', 'OCB_BY' => 'Dana'], $h->pbx->vars[$ch]);
    eq(['OCB_PLACED', 'put'], [asked($h, ['setvar'])[1]['name'], asked($h, ['setvar'])[1]['value']]);
    eq(10, $c['priority']);
    eq(['put in by Dana', 'at place 2'], historyOf($h, $c['id'], 'placed'));
    $h->tick(1);
    eq(2, $h->store->call($c['id'])['position']);
    eq([1, 3, 4], placesOf($h, $u));
});

test('the phone system is asked in order: who, a picture, room, the mark, the way in', function () {
    list($h) = putLine();
    put($h, $h->live('6045550009'), 2);
    eq(['getvar', 'refresh', 'reseat', 'setvar', 'setvar', 'setvar', 'redirect', 'refresh'],
        array_slice(array_column($h->pbx->log, 'do'), 0, 8));
});

test('a live call is put in at the front', function () {
    list($h) = putLine();
    $r = put($h, $h->live('6045550009'), 'front');
    eq(['1', '1', '1'], [$r['Ok'], $r['Place'], $r['Joined']]);
    eq(numbers(9, 1, 2, 3), $h->order());
    eq([], asked($h, ['reseat']));
});

test('a live call is put into an empty queue', function () {
    $h = new Harness();
    $h->store->setSetting('commands', '1');
    $ch = $h->live('6045550009');
    $r = put($h, $ch, 3);
    eq(['1', '1'], [$r['Ok'], $r['Place']]);
    eq('0', $h->pbx->vars[$ch]['QUEUE_PRIO']);
});

test('put at the front works on an Asterisk that cannot re-seat', function () {
    list($h) = putLine();
    $h->moves->setAsterisk('18.19.0');
    eq('1', put($h, $h->live('6045550009'), 'front')['Ok']);
    eq(numbers(9, 1, 2, 3), $h->order());
});

test('put between callers is refused there', function () {
    list($h) = putLine();
    $h->moves->setAsterisk('18.19.0');
    $r = put($h, $h->live('6045550009'), 2);
    eq(['0', 'unsupported'], [$r['Ok'], $r['Error']]);
    eq([], asked($h, ['reseat', 'setvar', 'redirect']));
    eq(numbers(1, 2, 3), $h->order());
});

test('a channel that does not exist is refused before anyone is moved', function () {
    list($h) = putLine();
    $r = put($h, 'PJSIP/nobody-1', 2, ['Ref' => 'x']);
    eq(['Ref' => 'x', 'Do' => 'put', 'Queue' => '400', 'Ok' => '0', 'Error' => 'no_channel', 'Channel' => 'PJSIP/nobody-1', 'By' => ''], $r);
    eq([], asked($h, ['reseat', 'setvar', 'redirect']));
});

test('a call already waiting in that queue is moved instead', function () {
    list($h, $u) = putLine();
    $r = put($h, 'PJSIP/trunk-' . $u[3], 1, ['By' => 'Dana']);
    eq(['Ref' => '', 'Do' => 'put', 'Queue' => '400', 'Ok' => '1', 'Channel' => 'PJSIP/trunk-' . $u[3],
        'Call' => (string) $h->call($u[3])['id'], 'Uniqueid' => $u[3], 'From' => '3', 'Place' => '1', 'Joined' => '1', 'By' => 'Dana'], $r);
    eq(numbers(3, 1, 2), $h->order());
    eq(1, count($h->store->activeForNumber('+16045550003')));
    eq([], asked($h, ['setvar', 'redirect']));
});

test('a caller with a saved place who is put in takes it up', function () {
    list($h, $u) = putLine();
    $h->tick(120);
    $h->hangup($u[2]);
    eq('lost', $h->call($u[2])['state']);
    $r = put($h, $h->live('6045550002'), 'front');
    eq(['1', '1'], [$r['Ok'], $r['Place']]);
    $active = $h->store->activeForNumber('+16045550002');
    eq(1, count($active));
    eq(['requeued', 100000, $h->call($u[2])['id']], [$active[0]['state'], $active[0]['priority'], $active[0]['id']]);
    eq((string) $active[0]['id'], $r['Call']);
    eq(numbers(2, 1, 3), $h->order());
});

test('old for a caller whose saved place still stands puts them at it', function () {
    list($h, $u) = putLine();
    $h->tick(120);
    $h->hangup($u[2]);
    $r = put($h, $h->live('6045550002'), 'old');
    eq(['1', '2'], [$r['Ok'], $r['Place']]);
    eq(numbers(1, 2, 3), $h->order());
    eq(1, count($h->store->activeForNumber('+16045550002')));
});

test('a call waiting in another queue is not pulled out of it', function () {
    list($h) = putLine();
    $other = $h->join('6045550009', null, null, '401');
    $h->tick(40);
    $r = put($h, 'PJSIP/trunk-' . $other, 1, ['Ref' => 'x']);
    eq(['Ref' => 'x', 'Do' => 'put', 'Queue' => '400', 'Ok' => '0', 'Error' => 'in_other_queue', 'Channel' => 'PJSIP/trunk-' . $other, 'By' => ''], $r);
    eq([], asked($h, ['reseat', 'setvar', 'redirect']));
    eq('waiting', $h->call($other)['state']);
    eq(['6045550009'], $h->order('401'));
    eq(numbers(1, 2, 3), $h->order());
});

test('a caller with a saved place who is put in at the last place lands there', function () {
    list($h, $u) = putLine();
    $h->tick(120);
    $h->hangup($u[2]);
    $r = put($h, $h->live('6045550002'), 3);
    eq(['1', '3'], [$r['Ok'], $r['Place']]);
    eq(numbers(1, 3, 2), $h->order());
});

test('when the channel goes away after the plan a saved place is left as it was', function () {
    list($h, $u) = putLine();
    $h->tick(120);
    $h->hangup($u[2]);
    $ch = $h->live('6045550002');
    $h->moves->onCommand(['Do' => 'put', 'Queue' => '400', 'Channel' => $ch, 'Place' => 'front']);
    $h->pump(2);
    eq(100000, $h->call($u[2])['priority'], 'the saved place was moved, ready for them');
    unset($h->channels[$ch]);
    $h->pump();
    eq('no_channel', $h->results()[0]['Error']);
    eq(0, $h->call($u[2])['priority']);
    eq('lost', $h->call($u[2])['state']);
});

test('when the call has not joined in four seconds the answer says so', function () {
    list($h) = putLine();
    $h->slowJoin = true;
    $ch = $h->live('6045550009');
    $h->moves->onCommand(['Do' => 'put', 'Queue' => '400', 'Channel' => $ch, 'Place' => '2', 'Ref' => 's']);
    $h->pump();
    eq([], $h->results());
    $h->clock->t += 5;
    $h->moves->tick();
    eq(['Ref' => 's', 'Do' => 'put', 'Queue' => '400', 'Ok' => '1', 'Channel' => $ch, 'Place' => '2', 'Joined' => '0', 'By' => ''],
        $h->results()[0]);
});

test('the answer waits for the call to reach the queue', function () {
    list($h) = putLine();
    $h->slowJoin = true;
    $ch = $h->live('6045550009');
    $h->moves->onCommand(['Do' => 'put', 'Queue' => '400', 'Channel' => $ch, 'Place' => '2']);
    $h->pump();
    eq([], $h->results());
    // The join message is over: the call gets to the queue two seconds later.
    $h->clock->t += 2;
    $h->slowJoin = false;
    $h->pbx->asked[] = ['do' => 'redirect', 'channel' => $ch, 'queue' => '400', 'tag' => 'late'];
    $h->pump();
    eq(['1', '2', '1'], [$h->results()[0]['Ok'], $h->results()[0]['Place'], $h->results()[0]['Joined']]);
});

test('the channel going away after the plan is reported', function () {
    list($h) = putLine();
    $ch = $h->live('6045550009');
    $h->moves->onCommand(['Do' => 'put', 'Queue' => '400', 'Channel' => $ch, 'Place' => '2']);
    $h->pump(2);
    unset($h->channels[$ch]);
    $h->pump();
    eq(['0', 'no_channel'], [$h->results()[0]['Ok'], $h->results()[0]['Error']]);
    eq(numbers(1, 2, 3), $h->order());
});

test('put with old uses the channel\'s number', function () {
    list($h, $u) = putLine(['rescue' => 0]);
    $first = $h->call($u[2])['id'];
    $h->hangup($u[2]);
    $h->tick(30);
    $r = put($h, $h->live('6045550002'), 'old');
    eq(['1', '2', (string) $first], [$r['Ok'], $r['Place'], $r['Old']]);
    eq(numbers(1, 2, 3), $h->order());
});

test('put with old for a caller nobody has seen is refused', function () {
    list($h) = putLine();
    $r = put($h, $h->live('6045550009'), 'old');
    eq(['0', 'no_old_place'], [$r['Ok'], $r['Error']]);
    eq([], asked($h, ['reseat', 'setvar', 'redirect']));
});

test('a name with commas, quotes and a line break is cleaned', function () {
    list($h) = putLine();
    $ch = $h->live('6045550009');
    $r = put($h, $ch, 1, ['By' => "Dana, \"boss\"\nX"]);
    eq('Dana boss X', $r['By']);
    eq('Dana boss X', $h->pbx->vars[$ch]['OCB_BY']);
    eq(['put in by Dana boss X', 'at place 1'], historyOf($h, (int) $r['Call'], 'placed'));
});

test('a channel name with a line break in it cannot smuggle a second action', function () {
    list($h) = putLine();
    $ch = $h->live('6045550009');
    $r = put($h, $ch . "\r\nAction: Hangup", 1);
    eq(['0', 'no_channel'], [$r['Ok'], $r['Error']]);
    foreach ($h->pbx->log as $a) {
        if (isset($a['channel'])) {
            ok(preg_match('/^[A-Za-z0-9_.@\/;:+=-]+$/', $a['channel']) === 1, 'sent as: ' . show($a['channel']));
        }
    }
    eq(numbers(1, 2, 3), $h->order());
});
