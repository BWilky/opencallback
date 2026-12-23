<?php
require_once __DIR__ . '/../../dev/twilio/listen.php';

/** 16-bit sound at 8000 samples a second: each part is [seconds, loudness 0 to 1]. */
function listen_sound(array $parts)
{
    $out = '';
    foreach ($parts as list($seconds, $loud)) {
        $v = (int) round($loud * 32767);
        $out .= str_repeat(pack('v2', $v, -$v & 0xFFFF), (int) ($seconds * 4000));
    }
    return $out;
}

test('listening: loudness is measured in even steps, between 0 and 1', function () {
    $levels = tw_levels(listen_sound([[1, 0], [1, 0.5], [0.5, 0.1]]), 8000, 0.5);
    eq(5, count($levels));
    eq([0.0, 0.0, 0.5, 0.5, 0.1], array_map(function ($l) {
        return round($l, 2);
    }, $levels));
    eq([], tw_levels('', 8000, 0.5), 'an empty recording has no steps');
});

test('listening: a voice is found where it is, and pauses between words do not split it', function () {
    $levels = tw_levels(listen_sound([[12, 0], [2, 0.1], [1, 0], [3, 0.1], [14, 0], [6, 0.1], [4, 0]]), 8000, 0.25);
    eq([[12.0, 18.0], [32.0, 38.0]], tw_heard($levels, 0.25, 0.02));
});

test('listening: a click is not a voice, and silence holds none', function () {
    eq([], tw_heard(tw_levels(listen_sound([[5, 0], [0.25, 0.4], [5, 0]]), 8000, 0.25), 0.25, 0.02));
    eq([], tw_heard(tw_levels(listen_sound([[10, 0.005]]), 8000, 0.25), 0.25, 0.02));
    eq([], tw_heard([], 0.25, 0.02));
});

test('listening: a voice still going when the recording ends counts up to there', function () {
    eq([[4.0, 7.0]], tw_heard(tw_levels(listen_sound([[4, 0], [3, 0.1]]), 8000, 0.25), 0.25, 0.02));
});

test('listening: the loudness of a stretch is that of its steps together', function () {
    $levels = tw_levels(listen_sound([[4, 0], [4, 0.2]]), 8000, 0.25);
    eq(0.0, round(tw_loudness($levels, 0.25, 0, 4), 3));
    eq(0.2, round(tw_loudness($levels, 0.25, 4, 8), 3));
    eq(0.141, round(tw_loudness($levels, 0.25, 0, 8), 3), 'half of it silent');
    eq(0.0, tw_loudness($levels, 0.25, 20, 25), 'past the end');
});
