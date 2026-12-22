<?php
/* When a caller on hold is told their place in line. */
use FreePBX\modules\Opencallback\SayRules;

function sayRules()
{
    return ['say_first_after' => 30, 'say_every' => 90];
}

test('the first time is due once the caller has been on the line long enough', function () {
    ok(!SayRules::due(null, 1000, sayRules(), 1029));
    ok(SayRules::due(null, 1000, sayRules(), 1030));
});

test('after that it is due again once the interval has passed', function () {
    ok(!SayRules::due(1030, 1000, sayRules(), 1119));
    ok(SayRules::due(1030, 1000, sayRules(), 1120));
});

test('what was said on an earlier stay on the line does not count', function () {
    // Told at 900, cut off, back on the line at 1000.
    ok(!SayRules::due(900, 1000, sayRules(), 1010), 'the wait before the first time applies again');
    ok(SayRules::due(900, 1000, sayRules(), 1030));
});

test('speaking would clash with the queue\'s own repeating announcement around each of its turns', function () {
    // The queue repeats its announcement every 60 seconds, counted from when the caller joined.
    ok(SayRules::clashes(55, 60), 'we would still be speaking when it starts');
    ok(SayRules::clashes(60, 60), 'it is starting');
    ok(SayRules::clashes(65, 60), 'it is playing');
    ok(!SayRules::clashes(30, 60), 'well between two');
    ok(!SayRules::clashes(90, 60), 'well between the next two');
    ok(!SayRules::clashes(5, 60), 'nothing plays right after joining');
});

test('a place that is due waits until the queue\'s own announcement has passed', function () {
    ok(!SayRules::due(null, 1000, ['say_first_after' => 55, 'say_every' => 90], 1058, 60));
    ok(!SayRules::due(null, 1000, ['say_first_after' => 55, 'say_every' => 90], 1065, 60));
    ok(SayRules::due(null, 1000, ['say_first_after' => 55, 'say_every' => 90], 1085, 60));
});

test('a queue that repeats too often to fit in between is not waited for', function () {
    ok(!SayRules::clashes(19, 20));
    ok(!SayRules::clashes(41, 20));
});

test('with no repeating announcement there is nothing to avoid', function () {
    ok(!SayRules::clashes(60, 0));
});
