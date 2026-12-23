<?php
/**
 * Listening to a recorded call: how loud it is from moment to moment, and when something was heard.
 * Nothing here talks to Twilio or the phone system, so it is covered by plain tests
 * (tests/unit/TwilioListenTest.php).
 */

/** How loud each $step seconds are (root mean square, 0 to 1), from 16-bit samples of one channel. */
function tw_levels($samples, $rate, $step)
{
    $out = [];
    $bytes = 2 * (int) round($rate * $step);
    for ($at = 0; $at + $bytes <= strlen($samples); $at += $bytes) {
        $sum = 0;
        foreach (unpack('s*', substr($samples, $at, $bytes)) as $v) {
            $sum += $v * $v;
        }
        $out[] = sqrt($sum / ($bytes / 2)) / 32768;
    }
    return $out;
}

/** How loud the stretch between two moments (in seconds) is as a whole. */
function tw_loudness(array $levels, $step, $from, $to)
{
    $part = array_slice($levels, (int) round($from / $step), max(0, (int) round(($to - $from) / $step)));
    return $part ? sqrt(array_sum(array_map(function ($l) {
        return $l * $l;
    }, $part)) / count($part)) : 0.0;
}

/**
 * When something louder than $over was heard: a list of [from, to] in seconds. Pauses of up to $pause
 * seconds, as between words, belong to it; anything shorter than $least seconds is a click, not a voice.
 */
function tw_heard(array $levels, $step, $over, $pause = 1.5, $least = 1.0)
{
    $out = [];
    foreach ($levels as $i => $level) {
        if ($level <= $over) {
            continue;
        }
        $last = count($out) - 1;
        if ($last >= 0 && $i * $step - $out[$last][1] <= $pause) {
            $out[$last][1] = ($i + 1) * $step;
        } else {
            $out[] = [$i * $step, ($i + 1) * $step];
        }
    }
    return array_values(array_filter($out, function ($o) use ($least) {
        return $o[1] - $o[0] >= $least;
    }));
}
