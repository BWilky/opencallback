<?php
/* Commands from other programs: how they come in, wait their turn and are answered. */
use FreePBX\modules\Opencallback\Moves;

/** A test system with commands switched on. */
function doorOpen(array $profile = [])
{
    $h = new Harness($profile);
    $h->store->setSetting('commands', '1');
    return $h;
}

function lineCommand($ref = '')
{
    return ['Event' => 'UserEvent', 'UserEvent' => 'OpenCallback', 'Do' => 'line', 'Queue' => '400', 'Ref' => $ref];
}

test('hello answers even when commands are off', function () {
    $h = new Harness();
    $r = $h->command(['Do' => 'hello', 'Ref' => 'r1']);
    eq(['Ref' => 'r1', 'Do' => 'hello', 'Queue' => '', 'Ok' => '1', 'Version' => '0.11.0', 'Commands' => '0', 'Moves' => '1',
        'Asterisk' => '22.12.0', 'Queues' => '400'], $r);
});

test('hello says when commands are on and when callers cannot be re-seated', function () {
    $h = doorOpen();
    $h->moves->setAsterisk('18.19.0');
    $r = $h->command(['Do' => 'hello']);
    eq('1', $r['Commands']);
    eq('0', $r['Moves']);
    eq('18.19.0', $r['Asterisk']);
});

test('commands are refused while switched off', function () {
    $h = new Harness();
    $r = $h->command(['Do' => 'line', 'Queue' => '400', 'Ref' => 'r2']);
    eq(['Ref' => 'r2', 'Do' => 'line', 'Queue' => '400', 'Ok' => '0', 'Error' => 'off'], $r);
    eq([], $h->pbx->log);
});

test('line lists the true line, saved places included', function () {
    $h = doorOpen();
    $h->agents(0, 1);
    $a = $h->join('6045550001', null, null, null, 'Ann');
    $h->tick(10);
    $b = $h->join('6045550002');
    $h->tick(10);
    $c = $h->join('6045550003');
    $h->tick(10);
    $h->requestCallback($b);
    $r = $h->command(['Do' => 'line', 'Queue' => '400', 'Ref' => 'L']);
    eq(['Ref' => 'L', 'Do' => 'line', 'Queue' => '400', 'Ok' => '1', 'Count' => '3'], $r);
    $e = $h->entries();
    eq(3, count($e));
    eq(['1', '2', '3'], array_column($e, 'Place'));
    eq(['waiting', 'saved', 'waiting'], array_column($e, 'State'));
    eq(['+16045550001', '+16045550002', '+16045550003'], array_column($e, 'Number'));
    eq([$a, '', $c], array_column($e, 'Uniqueid'));
    eq(['PJSIP/trunk-' . $a, '', 'PJSIP/trunk-' . $c], array_column($e, 'Channel'));
    eq([(string) $h->call($a)['id'], (string) $h->call($b)['id'], (string) $h->call($c)['id']], array_column($e, 'Call'));
    eq(['L', 'L', 'L'], array_column($e, 'Ref'));
    eq('Ann', $e[0]['Name']);
    eq((string) $h->call($a)['joined_at'], $e[0]['Joined']);
    eq(['0', '0', '0'], array_column($e, 'Priority'));
    eq(['', '', ''], array_column($e, 'OldPlace'));
    foreach ($e[0] as $value) {
        ok(is_string($value), 'every value is text');
    }
});

test('line shows the old place of a caller who has one', function () {
    $h = doorOpen(['rescue' => 0]);
    $u = [];
    foreach (['6045550001', '6045550002', '6045550003'] as $cid) {
        $u[] = $h->join($cid);
        $h->tick(10);
    }
    $h->hangup($u[1]);
    $h->tick(30);
    $h->join('6045550002');
    $h->tick(1);
    $h->command(['Do' => 'line', 'Queue' => '400']);
    $e = $h->entries();
    eq(['+16045550001', '+16045550003', '+16045550002'], array_column($e, 'Number'));
    eq(['', '', '2'], array_column($e, 'OldPlace'));
});

test('a queue the module does not watch is refused', function () {
    $h = doorOpen();
    eq('queue_not_watched', $h->command(['Do' => 'line', 'Queue' => '401'])['Error']);
    eq([], $h->pbx->log);
});

test('an unknown command is refused', function () {
    $h = doorOpen();
    eq('bad_request', $h->command(['Do' => 'dance', 'Queue' => '400'])['Error']);
    eq('bad_request', $h->command(['Queue' => '400', 'Ref' => 'x'])['Error']);
    eq('bad_request', $h->command(['Do' => 'line'])['Error']);
    eq('bad_request', $h->command(['Do' => 'move', 'Queue' => '400', 'Place' => '1'])['Error']);
    eq('bad_request', $h->command(['Do' => 'put', 'Queue' => '400', 'Place' => '1', 'Channel' => " \r\n"])['Error']);
});

test('field names are read whatever their letter case', function () {
    $h = doorOpen();
    $r = $h->command(['do' => 'HELLO', 'REF' => 'x']);
    eq('1', $r['Ok']);
    eq('x', $r['Ref']);
    eq('hello', $r['Do']);
});

test('a bad place is refused before the phone system is asked anything', function () {
    $h = doorOpen();
    foreach (['0', '-1', 'abc', '', '1.5', ' ', '1 2'] as $place) {
        $r = $h->command(['Do' => 'move', 'Queue' => '400', 'Call' => '1', 'Place' => $place]);
        eq('bad_place', $r['Error'], 'place ' . show($place));
    }
    eq('bad_place', $h->command(['Do' => 'put', 'Queue' => '400', 'Channel' => 'PJSIP/x-1'])['Error']);
    eq([], $h->pbx->log);
});

test('the twenty-first waiting command is refused', function () {
    $h = doorOpen();
    for ($i = 1; $i <= 21; $i++) {
        $h->moves->onCommand(lineCommand('c' . $i));
    }
    $r = $h->results();
    eq(1, count($r));
    eq(['c21', 'busy'], [$r[0]['Ref'], $r[0]['Error']]);
    $h->pump();
    eq(21, count($h->results()));
    eq('c20', $h->results()[20]['Ref']);
});

test('commands are answered in the order they came', function () {
    $h = doorOpen();
    $h->moves->onCommand(lineCommand('first'));
    $h->moves->onCommand(lineCommand('second'));
    $h->moves->onCommand(lineCommand('third'));
    $h->pump();
    eq(['first', 'second', 'third'], array_column($h->results(), 'Ref'));
});

test('a command with no picture in four seconds times out', function () {
    $h = doorOpen();
    $h->moves->onCommand(lineCommand('slow'));
    $h->pbx->asked = [];
    $h->clock->t += 3;
    $h->moves->tick();
    eq([], $h->results());
    $h->clock->t += 2;
    $h->moves->tick();
    eq(['Ref' => 'slow', 'Do' => 'line', 'Queue' => '400', 'Ok' => '0', 'Error' => 'timeout'], $h->results()[0]);
    eq('1', $h->command(lineCommand('next'))['Ok']);
});

test('a waiting command is given its own four seconds once its turn comes', function () {
    $h = doorOpen();
    $h->moves->onCommand(lineCommand('one'));
    $h->moves->onCommand(lineCommand('two'));
    $h->pbx->asked = [];
    $h->clock->t += 5;
    $h->moves->tick();
    eq(['one'], array_column($h->results(), 'Ref'));
    $h->pump();
    eq(['one', 'two'], array_column($h->results(), 'Ref'));
    eq('1', $h->results()[1]['Ok']);
});

test('a queue the phone system does not have', function () {
    $h = doorOpen();
    $h->store->linkQueue('402', $h->profileId);
    eq('no_queue', $h->command(['Do' => 'line', 'Queue' => '402'])['Error']);
});

test('when the control link is lost waiting commands are forgotten', function () {
    $h = doorOpen();
    $h->moves->onCommand(lineCommand('lost'));
    $h->moves->reset();
    $h->pump();
    eq([], $h->results());
    eq('1', $h->command(lineCommand('after'))['Ok']);
});

test('a command that cannot be passed to the phone system is dropped, and the next one works', function () {
    $h = doorOpen();
    $h->pbx->refuse = true;
    $h->moves->onCommand(lineCommand('down'));
    $h->pbx->refuse = false;
    $h->pump();
    eq([], $h->results());
    eq('1', $h->command(lineCommand('up'))['Ok']);
});

test('a fault while working on one command does not stop the service or the next command', function () {
    $h = doorOpen();
    $h->moves->onCommand(lineCommand('bad'));
    $h->pbx->asked = [];
    // A picture the service cannot make sense of.
    $h->moves->onPicture(['400' => [['position' => 1]]]);
    eq(['Ref' => 'bad', 'Do' => 'line', 'Queue' => '400', 'Ok' => '0', 'Error' => 'error'], $h->results()[0]);
    eq('1', $h->command(lineCommand('good'))['Ok']);
});

test('which Asterisk versions can re-seat a waiting caller', function () {
    foreach (['22.12.0', '21.0.0', '20.5.0', '20.11.0-rc1', '18.20.0', '18.26.1', 'certified/18.9-cert8', 'certified-18.9-cert12',
        'certified-20.7-cert1', 'certified/22.8-cert1'] as $v) {
        ok(Moves::canReseat($v), $v . ' can');
    }
    foreach (['20.4.1', '18.19.0', '19.8.0', '16.30.1', '13.38.3', 'certified/18.9-cert7', 'certified/16.8-cert14', '', 'GIT-master-abc',
        null] as $v) {
        ok(!Moves::canReseat($v), show($v) . ' cannot');
    }
});
