<?php
use FreePBX\modules\Opencallback\Ami;
use FreePBX\modules\Opencallback\Commands;
use FreePBX\modules\Opencallback\Schedule;
use FreePBX\modules\Opencallback\Template;

test('a template fills in its fields', function () {
    eq("You're number 3 in line.", Template::render("You're number {place} in line.", ['place' => 3]));
});

test('a template drops fields it has no value for', function () {
    eq('Call  now', Template::render('Call {number} now', []));
});

test('a template leaves other braces alone', function () {
    eq('{ place } 4', Template::render('{ place } {place}', ['place' => 4]));
});

test('replies asking for a call back are understood', function () {
    foreach (['1', 'c', ' C ', 'Call', 'call back', 'CALLBACK', 'call me', 'Yes', 'y', 'Call me!'] as $body) {
        eq('callback', Commands::parse($body), $body);
    }
});

test('replies asking for a call right now are understood', function () {
    foreach (['2', 'now', 'Call now', 'NOW!'] as $body) {
        eq('now', Commands::parse($body), $body);
    }
});

test('replies cancelling are understood', function () {
    foreach (['x', 'X', '0', 'no', 'N'] as $body) {
        eq('cancel', Commands::parse($body), $body);
    }
});

test('replies asking for the place in line are understood', function () {
    foreach (['?', 'p', 'place', 'Status', 'where'] as $body) {
        eq('status', Commands::parse($body), $body);
    }
});

test('carrier opt-out and opt-in words are recognised', function () {
    foreach (['stop', 'STOP', 'Unsubscribe', 'cancel', 'end', 'quit', 'stopall'] as $body) {
        eq('optout', Commands::parse($body), $body);
    }
    foreach (['start', 'UNSTOP'] as $body) {
        eq('optin', Commands::parse($body), $body);
    }
});

test('anything else is unknown', function () {
    eq('unknown', Commands::parse('hello there'));
    eq('unknown', Commands::parse(''));
    eq('unknown', Commands::parse('12'));
});

test('a time inside the window is allowed', function () {
    $noon = (new DateTime('2026-12-22 12:00:00', new DateTimeZone('America/Vancouver')))->getTimestamp();
    ok(Schedule::inWindow('09:00', '17:00', $noon, 'America/Vancouver'));
    ok(!Schedule::inWindow('13:00', '17:00', $noon, 'America/Vancouver'));
});

test('the window uses the time zone it is given', function () {
    $noonVancouver = (new DateTime('2026-12-22 12:00:00', new DateTimeZone('America/Vancouver')))->getTimestamp();
    ok(!Schedule::inWindow('09:00', '14:00', $noonVancouver, 'America/Toronto'));
});

test('a window may run past midnight', function () {
    $tz = 'UTC';
    $at = function ($hm) {
        return (new DateTime('2026-12-22 ' . $hm . ':00', new DateTimeZone('UTC')))->getTimestamp();
    };
    ok(Schedule::inWindow('22:00', '06:00', $at('23:30'), $tz));
    ok(Schedule::inWindow('22:00', '06:00', $at('05:59'), $tz));
    ok(!Schedule::inWindow('22:00', '06:00', $at('12:00'), $tz));
});

test('the end of the window is not included and the start is', function () {
    $at = function ($hm) {
        return (new DateTime('2026-12-22 ' . $hm . ':00', new DateTimeZone('UTC')))->getTimestamp();
    };
    ok(Schedule::inWindow('09:00', '17:00', $at('09:00'), 'UTC'));
    ok(!Schedule::inWindow('09:00', '17:00', $at('17:00'), 'UTC'));
});

test('an empty or equal window is always open', function () {
    ok(Schedule::inWindow('', '', 1000, 'UTC'));
    ok(Schedule::inWindow('08:00', '08:00', 1000, 'UTC'));
});

test('a clock time is shown in the time zone given', function () {
    $t = (new DateTime('2026-12-22 15:45:00', new DateTimeZone('America/Vancouver')))->getTimestamp();
    eq('3:45 PM', Schedule::clock($t, 'America/Vancouver'));
});

test('a caller ID setting is split into its name and number', function () {
    $split = ['FreePBX\modules\Opencallback\Daemon', 'splitCallerId'];
    eq(['Acme', '6045550100'], $split('Acme <6045550100>'));
    eq(['Sales Callback', '8000'], $split('"Sales Callback" <8000>'));
    eq(['', '6045550100'], $split('6045550100'));
    eq(['', '+16045550100'], $split('+1 (604) 555-0100'));
    eq(['Acme', ''], $split('Acme'));
    eq(['', ''], $split(''));
});

test('the starting messages each fit in one text with ordinary values', function () {
    $values = ['place' => 12, 'brand' => 'Acme Dental Clinic', 'number' => '604-555-0100', 'until' => '12:45 PM', 'minutes' => 15];
    foreach (FreePBX\modules\Opencallback\Profile::messages() as $key => $message) {
        $text = Template::render($message, $values);
        ok(strlen($text) <= 160, $key . ' is ' . strlen($text) . ' characters: ' . $text);
        ok(!preg_match('/[^\x20-\x7e]/', $text), $key . ' uses only plain characters, so it is not sent as a costlier long-form text');
    }
});

test('texts nobody asked for say how to stop them', function () {
    $m = FreePBX\modules\Opencallback\Profile::messages();
    contains('STOP', $m['msg_first']);
    contains('STOP', $m['msg_lost']);
});

test('a time zone that does not exist is dropped from a profile', function () {
    $merge = ['FreePBX\modules\Opencallback\Profile', 'merge'];
    eq('', $merge(['timezone' => 'Mars/Olympus'])['timezone']);
    eq('America/Vancouver', $merge(['timezone' => 'America/Vancouver'])['timezone']);
    eq('', $merge([])['timezone']);
});

test('call back hours that are not times fall back to the starting ones', function () {
    $merge = ['FreePBX\modules\Opencallback\Profile', 'merge'];
    eq('09:00', $merge(['cbstarttime' => 'soon'])['cbstarttime']);
    eq('17:00', $merge(['cbendtime' => '25:00'])['cbendtime']);
    eq('08:30', $merge(['cbstarttime' => '8:30'])['cbstarttime']);
});

test('the spoken-place settings start switched off and are kept in range', function () {
    $d = \FreePBX\modules\Opencallback\Profile::defaults();
    eq([0, 30, 90], [$d['say_place'], $d['say_first_after'], $d['say_every']]);
    $m = \FreePBX\modules\Opencallback\Profile::merge(['say_place' => '1', 'say_every' => '5', 'say_first_after' => '99999']);
    eq([1, 3600, 20], [$m['say_place'], $m['say_first_after'], $m['say_every']]);
});

test('watched queues are the linked ones and the call back queues', function () {
    $h = new Harness(['cbqueue' => '401']);
    eq(['400' => $h->profileId, '401' => $h->profileId], $h->store->watchedQueues());
});

test('a queue that is both linked and a call back queue is watched once, under its own profile', function () {
    $h = new Harness(['cbqueue' => '402']);
    $other = $h->store->saveProfile(null, 'Second', ['cbqueue' => '400']);
    $h->store->linkQueue('402', $other);
    eq(['400' => $h->profileId, '402' => $other], $h->store->watchedQueues());
});

test('a message from the phone system is read field by field', function () {
    eq(['Event' => 'QueueCallerJoin', 'Queue' => '400', 'CallerIDName' => 'Pat: Test', 'Empty' => ''],
        Ami::parse("Event: QueueCallerJoin\r\nQueue: 400\r\nCallerIDName: Pat: Test\r\nEmpty:\r\nnot a field"));
});

test('a field given twice keeps its first value, so a user event cannot pass itself off as another event', function () {
    $m = Ami::parse("Event: UserEvent\r\nPrivilege: user,all\r\nUserEvent: Anything\r\nEvent: QueueCallerAbandon\r\nQueue: 400\r\n"
        . "Uniqueid: 1.2\r\nActionID: ocbcore\r\nActionID: ocbmv-1-who");
    eq('UserEvent', $m['Event']);
    eq('ocbcore', $m['ActionID']);
});
