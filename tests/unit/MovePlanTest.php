<?php
/* Working out the queue-priority changes that put someone at a place in the line. */
use FreePBX\modules\Opencallback\MovePlan;

/**
 * A line from "a0 b10 c0": ids with their priorities, front to back. Everyone is on hold except
 * the ids named in $saved.
 */
function planLine($text, array $saved = [])
{
    $line = [];
    foreach (preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
        $id = $token[0];
        $line[] = ['id' => $id, 'prio' => (int) substr($token, 1), 'real' => !in_array($id, $saved, true)];
    }
    return $line;
}

/** What a plan should be: the place, the priority, and the changes as "id priority" pairs. */
function planned($place, $prio, array $changes = [])
{
    $out = [];
    foreach ($changes as $c) {
        $out[] = ['id' => $c[0], 'prio' => $c[1]];
    }
    return ['place' => $place, 'prio' => $prio, 'changes' => $out];
}

test('to the first place: only the moved caller changes', function () {
    eq(planned(1, 10, [['d', 10]]), MovePlan::plan(planLine('a0 b0 c0 d0'), 'd', 1));
});

test('no room: those ahead are raised, front to back, the moved caller last', function () {
    eq(planned(3, 10, [['a', 30], ['b', 20], ['d', 10]]), MovePlan::plan(planLine('a0 b0 c0 d0'), 'd', 3));
});

test('moving down', function () {
    eq(planned(3, 10, [['b', 30], ['c', 20], ['a', 10]]), MovePlan::plan(planLine('a0 b0 c0 d0'), 'a', 3));
});

test('room between neighbours: only the moved caller changes', function () {
    eq(planned(3, 10, [['d', 10]]), MovePlan::plan(planLine('a30 b20 c0 d0'), 'd', 3));
});

test('a small gap is split', function () {
    eq(planned(2, 1, [['d', 1]]), MovePlan::plan(planLine('a2 c0 d0'), 'd', 2));
});

test('a gap of one is no room', function () {
    eq(planned(2, 10, [['a', 20], ['d', 10]]), MovePlan::plan(planLine('a1 c0 d0'), 'd', 2));
});

test('already there: nothing to do', function () {
    eq(planned(2, 0), MovePlan::plan(planLine('a0 b0 c0'), 'b', 2));
});

test('last place: strictly below everyone, so it holds if they drop and come back', function () {
    eq(planned(4, 9, [['b', 39], ['c', 29], ['d', 19], ['a', 9]]), MovePlan::plan(planLine('a0 b0 c0 d0'), 'a', 4));
});

test('last place with room below the others changes only the moved caller', function () {
    eq(planned(4, 2, [['a', 2]]), MovePlan::plan(planLine('a20 b20 c5 d5'), 'a', 4));
});

test('a place past the end is the last place', function () {
    eq(planned(3, 9, [['b', 29], ['c', 19], ['a', 9]]), MovePlan::plan(planLine('a0 b0 c0'), 'a', 999999999999));
});

test('last place when a saved place shares the lowest priority', function () {
    eq(planned(3, 9, [['b', 29], ['s', 19], ['a', 9]]), MovePlan::plan(planLine('a0 b0 s0', ['s']), 'a', 3));
});

test('a saved place moved to the last place', function () {
    eq(planned(3, 4, [['s', 4]]), MovePlan::plan(planLine('s0 a20 b10', ['s']), 's', 3));
});

test('front: the first caller sent there', function () {
    eq(planned(1, 100000, [['c', 100000]]), MovePlan::plan(planLine('a0 b0 c0'), 'c', 'front'));
});

test('front: the next one goes behind the first', function () {
    eq(planned(2, 99999, [['b', 99999]]), MovePlan::plan(planLine('c100000 a0 b0'), 'b', 'front'));
});

test('front: already there is left alone', function () {
    eq(planned(1, 100000), MovePlan::plan(planLine('c100000 b99999 a0'), 'c', 'front'));
});

test('place 1 is ahead of callers sent to the front', function () {
    eq(planned(1, 100010, [['a', 100010]]), MovePlan::plan(planLine('c100000 b99999 a0'), 'a', 1));
});

test('the place just behind the front callers is not a front place', function () {
    eq(planned(3, 10, [['d', 10]]), MovePlan::plan(planLine('c100000 b99999 a0 d0'), 'd', 3));
});

test('a saved place is moved like anyone else', function () {
    eq(planned(1, 10, [['s', 10]]), MovePlan::plan(planLine('a0 s0 b0', ['s']), 's', 1));
});

test('saved places ahead are raised too', function () {
    eq(planned(3, 10, [['a', 30], ['s', 20], ['c', 10]]), MovePlan::plan(planLine('a0 s0 b0 c0', ['s']), 'c', 3));
});

test('a line that is out of order still comes out right', function () {
    eq(planned(2, 20, [['a', 30], ['c', 20]]), MovePlan::plan(planLine('a0 b10 c0'), 'c', 2));
});

test('a call being put in: others change, it gets a priority', function () {
    eq(planned(2, 10, [['a', 20]]), MovePlan::plan(planLine('a0 b0 c0'), 'new', 2));
});

test('a call put in at the front', function () {
    eq(planned(1, 100000), MovePlan::plan(planLine('a0 b0'), 'new', 'front'));
});

test('a call put in at the last place', function () {
    eq(planned(3, 0), MovePlan::plan(planLine('a0 b0'), 'new', 9));
});

test('a call put in at the last place touches nobody, even beside a saved place', function () {
    eq(planned(3, 0), MovePlan::plan(planLine('a0 s0', ['s']), 'new', 3));
    eq(planned(3, 5), MovePlan::plan(planLine('a20 b5'), 'new', 3));
});

test('whether an entry is on hold or a saved place makes no difference to the plan', function () {
    eq(MovePlan::plan(planLine('a0 b0 c0'), 'a', 3), MovePlan::plan(planLine('a0 b0 c0', ['a']), 'a', 3));
    eq(MovePlan::plan(planLine('a0 b0 c0'), 'c', 2), MovePlan::plan(planLine('a0 b0 c0', ['a', 'b', 'c']), 'c', 2));
});

test('a call put into an empty line', function () {
    eq(planned(1, 0), MovePlan::plan([], 'new', 1));
});

test('a place below 1 is refused', function () {
    ok(throws(function () {
        MovePlan::plan(planLine('a0'), 'a', 0);
    }) instanceof InvalidArgumentException);
    ok(throws(function () {
        MovePlan::plan(planLine('a0'), 'a', -2);
    }) instanceof InvalidArgumentException);
});

test('an unknown target is refused', function () {
    ok(throws(function () {
        MovePlan::plan(planLine('a0'), 'a', 'banana');
    }) instanceof InvalidArgumentException);
});
