<?php
use FreePBX\modules\Opencallback\Line;

function real($id, $pos, $joined, $prio = 0)
{
    return ['id' => $id, 'real' => true, 'pos' => $pos, 'prio' => $prio, 'joined' => $joined, 'state' => 'waiting'];
}

function held($id, $joined, $state = 'held', $prio = 0)
{
    return ['id' => $id, 'real' => false, 'pos' => null, 'prio' => $prio, 'joined' => $joined, 'state' => $state];
}

test('a saved place sits between the callers who joined before and after it', function () {
    $line = Line::build([real('r1', 1, 100), real('r2', 2, 200), real('r3', 3, 300), held('v', 150)]);
    eq(['r1', 'v', 'r2', 'r3'], $line->order());
    eq(2, $line->place('v'));
    eq(3, $line->place('r2'));
    eq(1, $line->place('r1'));
});

test('a saved place from before everyone else is first', function () {
    $line = Line::build([real('r1', 1, 100), held('v', 50)]);
    eq(1, $line->place('v'));
    eq(2, $line->place('r1'));
});

test('callers on the line keep the order the queue has them in', function () {
    $line = Line::build([real('late', 1, 300), real('early', 2, 100), held('v', 200)]);
    eq(['v', 'late', 'early'], $line->order());
});

test('a higher queue priority goes first', function () {
    $line = Line::build([real('r1', 1, 100), held('vip', 200, 'held', 5)]);
    eq(['vip', 'r1'], $line->order());
});

test('saved places are ordered by when they first joined', function () {
    $line = Line::build([held('b', 60), held('a', 50)]);
    eq(['a', 'b'], $line->order());
});

test('the place counts everyone ahead, the rank only those who will really take an agent', function () {
    $line = Line::build([held('lost', 50, 'lost'), real('r1', 1, 55), held('v', 60)]);
    eq(3, $line->place('v'));
    eq(2, $line->rank('v'));
});

test('a call back that is ringing counts ahead of the next saved place', function () {
    $line = Line::build([held('first', 50, 'calling'), held('second', 60)]);
    eq(2, $line->rank('second'));
    eq(1, $line->rank('first'));
});

test('a saved place waiting for its next try does not hold up the one behind', function () {
    $line = Line::build([held('first', 50, 'held'), held('second', 60)]);
    eq(1, $line->rank('second'));
    eq(2, $line->place('second'));
});

test('an unknown id has no place', function () {
    $line = Line::build([real('r1', 1, 100)]);
    eq(null, $line->place('nope'));
    eq(null, $line->rank('nope'));
});

test('a returning caller is put back in front of everyone who joined later', function () {
    $reals = [real('r1', 1, 100), real('r2', 2, 200), real('r3', 3, 300)];
    eq(2, Line::insertPosition($reals, held('v', 150)));
    eq(1, Line::insertPosition($reals, held('v', 50)));
    eq(4, Line::insertPosition($reals, held('v', 999)));
    eq(1, Line::insertPosition([], held('v', 999)));
});

test('the number waiting counts callers on the line and saved places', function () {
    $line = Line::build([real('r1', 1, 100), held('v', 150), held('gone', 10, 'lost')]);
    eq(3, $line->size());
});

test('callers who joined in the same second keep the order they were first seen in', function () {
    $a = real('a', 1, 100) + ['seq' => 1];
    $c = real('c', 2, 100) + ['seq' => 3];
    $b = held('b', 100) + ['seq' => 2];
    $line = Line::build([$a, $c, $b]);
    eq(['a', 'b', 'c'], $line->order());
    eq(2, Line::insertPosition([$a, $c], $b));
});
