<?php
/**
 * Real-phone scenarios: calls and texts over the real phone network, between Twilio numbers.
 * The callers are real numbers driven through Twilio's API; the agents are still the test system's
 * pretend ones. Run  php rig.php provision  first. See README.md in this folder.
 *
 *   php real.php              run the standard scenarios (a few calls and texts each: costs cents)
 *   php real.php text menu    run those whose name contains "text" or "menu"
 *   php real.php stop         the STOP test; only runs when named, and only when caller B's number texts nobody else
 *   php real.php spoken       the spoken place in line; only runs when named, because it records caller A's call
 *   php real.php five         five callers at once; only runs when named, and needs three extra callers (OCB_MORE_CALLERS)
 *   php real.php move         moving callers in the line; only runs when named, and needs two extra callers (OCB_MORE_CALLERS)
 *   php real.php selftest     try this script's own Twilio steps (meant for the dry run, see fake.php)
 *
 * No number and no sign-in is written in this file: they come from dev/local/ (see rig.php).
 */
require __DIR__ . '/../pbx/lib.php';
require __DIR__ . '/rig.php';
require __DIR__ . '/listen.php';

$GLOBALS['real_calls'] = [];
$GLOBALS['real_seen'] = ['texts' => [], 'calls' => []];

/** Twilio's settings for recording a call as it was: each side apart, and silence left in, or the timing would be lost. */
const REAL_RECORD = ['Record' => 'true', 'RecordingChannels' => 'dual', 'Trim' => 'do-not-trim'];

/** Caller $role rings the business line, then does what $twiml says. Returns Twilio's id for the call. */
function real_call($role, $twiml, array $more = [])
{
    list($code, $call) = tw('POST', '/Calls.json', ['From' => tw_number($role), 'To' => tw_number('biz'),
        'Twiml' => '<Response>' . $twiml . '</Response>', 'Timeout' => 40] + $more);
    if ($code < 200 || $code >= 300 || empty($call['sid'])) {
        throw new ScenarioFailed("Twilio would not place caller $role's call: HTTP $code " . ($call['code'] ?? '') . ' ' . ($call['message'] ?? ''));
    }
    $GLOBALS['real_calls'][] = $call['sid'];
    say("caller $role rings the business line");
    return $call['sid'];
}

/** The caller hangs up. */
function real_hangup($sid)
{
    tw('POST', '/Calls/' . $sid . '.json', ['Status' => 'completed']);
}

/** What caller $role's phone does when it is rung: accept, decline, silent or busy (see tw_callee). */
function real_phone($role, $how)
{
    if ($role !== 'b') {
        throw new ScenarioFailed('only caller B is ever rung in these tests');
    }
    tw_change_number($role, ['VoiceMethod' => 'GET', 'VoiceUrl' => tw_echo(tw_callee($how))]);
}

/** B asks for a call back from the queue's menu: 8 seconds in the queue, 1 for the menu, the prompts, 1 to confirm, hang up. */
function real_menu_call()
{
    return real_call('b', tw_pause(8) . '<Play digits="1"/>' . tw_pause(14) . '<Play digits="1"/>' . tw_pause(8) . '<Hangup/>');
}

/**
 * The sound of a recorded call that has ended, as its loudness every $step seconds, one list for each
 * side of the call. The file is removed again at once.
 */
function real_listen($sid, $step)
{
    $recording = waitFor(function () use ($sid) {
        foreach (real_read(tw('GET', "/Calls/$sid/Recordings.json"))['recordings'] ?? [] as $r) {
            if (($r['status'] ?? '') === 'completed') {
                return $r;
            }
        }
        return null;
    }, 60, 'Twilio has the recording ready');
    $file = sys_get_temp_dir() . '/ocb-heard-' . $recording['sid'] . '.wav';
    try {
        waitFor(function () use ($recording, $file) {
            return tw_fetch_recording($recording['sid'], $file) === 200;
        }, 30, 'the recording was fetched');
        $sides = [];
        for ($i = 1, $n = (int) shell_exec('soxi -c ' . escapeshellarg($file)); $i <= $n; $i++) {
            $sides[] = tw_levels((string) shell_exec('sox ' . escapeshellarg($file) . " -t raw -r 8000 -e signed -b 16 -L - remix $i"), 8000, $step);
        }
        return $sides;
    } finally {
        @unlink($file);
    }
}

/** How many texts Twilio still shows between this number and anyone not taking part in the tests. */
function real_other_texts($role)
{
    $ours = array_map('tw_number', array_keys(TW_ROLES));
    $others = 0;
    foreach (['To' => 'from', 'From' => 'to'] as $end => $other) {
        list($code, $json) = tw('GET', '/Messages.json?' . http_build_query([$end => tw_number($role), 'PageSize' => 1000]));
        if ($code !== 200) {
            throw new ScenarioFailed("could not read the texts of caller $role's number: HTTP $code");
        }
        foreach ($json['messages'] ?? [] as $m) {
            $others += in_array($m[$other] ?? '', $ours, true) ? 0 : 1;
        }
    }
    return $others;
}

/** Caller $role sends a text to the business line. */
function real_text($role, $words)
{
    list($code, $json) = tw('POST', '/Messages.json', ['From' => tw_number($role), 'To' => tw_number('biz'), 'Body' => $words]);
    if ($code < 200 || $code >= 300) {
        throw new ScenarioFailed("Twilio would not send caller $role's text: HTTP $code " . ($json['code'] ?? '') . ' ' . ($json['message'] ?? ''));
    }
    say("caller $role texts \"$words\"");
}

/** What Twilio answers, or null when it could not be asked just now. */
function real_read(array $result)
{
    return $result[0] === 200 ? $result[1] : null;
}

/** The module's record of its text of this kind; null until it has gone out. A text that failed ends the scenario. */
function real_sent($number, $kind)
{
    $t = textOf($number, $kind);
    if ($t && $t['status'] === 'failed') {
        throw new ScenarioFailed("the \"$kind\" text failed: " . $t['error']);
    }
    return $t && $t['sid'] !== '' ? $t : null;
}

/** Every text from the business line that Twilio shows at caller $role's number lately: id => words, newest first. */
function real_inbox_all($role)
{
    $json = real_read(tw('GET', '/Messages.json?' . http_build_query(['To' => tw_number($role), 'From' => tw_number('biz'),
        'DateSent>' => gmdate('Y-m-d', time() - 86400), 'PageSize' => 100])));
    if ($json === null) {
        return null;
    }
    $out = [];
    foreach ($json['messages'] ?? [] as $m) {
        if (($m['direction'] ?? '') === 'inbound') {
            $out[(string) $m['sid']] = (string) $m['body'];
        }
    }
    return $out;
}

/** Every call from the business line that reached caller $role's number, in Twilio's log: id => status. */
function real_calls_all($role)
{
    $json = real_read(tw('GET', '/Calls.json?' . http_build_query(['To' => tw_number($role), 'From' => tw_number('biz'), 'PageSize' => 50])));
    if ($json === null) {
        return null;
    }
    $out = [];
    foreach ($json['calls'] ?? [] as $c) {
        if (($c['direction'] ?? '') === 'inbound') {   // each call is logged twice: leaving, and arriving
            $out[(string) $c['sid']] = (string) ($c['status'] ?? '');
        }
    }
    return $out;
}

/**
 * Remember which texts and calls are already there, so that only new ones count from here on.
 * Going by their ids, not by the time, keeps a clock that is a little off from hiding or inventing one.
 */
function real_mark()
{
    $seen = [real_inbox_all('a'), real_inbox_all('b'), real_calls_all('b')];
    if (in_array(null, $seen, true)) {
        throw new ScenarioFailed('Twilio could not be asked what is already there, so new texts and calls could not be told from old ones');
    }
    $GLOBALS['real_seen'] = ['texts' => $seen[0] + $seen[1], 'calls' => $seen[2]];
}

/** The texts from the business line that have reached caller $role's number since the last real_mark(). */
function real_inbox($role)
{
    return array_values(array_diff_key(real_inbox_all($role) ?: [], $GLOBALS['real_seen']['texts']));
}

/** Calls from the business line to caller $role's number since the last real_mark(), as Twilio logged them. */
function real_calls_to($role)
{
    return array_diff_key(real_calls_all($role) ?: [], $GLOBALS['real_seen']['calls']);
}

/** Wait until a text containing $words has really arrived at caller $role's number. */
function real_wait_text($role, $words, $seconds = 60)
{
    return waitFor(function () use ($role, $words) {
        foreach (real_inbox($role) as $body) {
            if ($words === '' || stripos($body, $words) !== false) {
                return $body;
            }
        }
        return null;
    }, $seconds, "a text" . ($words !== '' ? " saying \"$words\"" : '') . " arrived at caller $role's number");
}

/** Wait until the module itself has heard from Twilio that its text of this kind was delivered. */
function real_delivered($number, $kind, $seconds = 90)
{
    return waitFor(function () use ($number, $kind) {
        $t = real_sent($number, $kind);
        return ($t && $t['status'] === 'delivered') ? $t : null;
    }, $seconds, "the module's record of the \"$kind\" text says delivered");
}

/** The profile's texts and spoken place as they were at provision, changed by $more. */
function real_profile(array $more = [])
{
    $was = array_intersect_key(tw_state()['pbx_before']['profile'] ?? [], array_flip(['texts', 'say_place', 'say_first_after', 'say_every']));
    $p = tw_store()->profiles()[0];
    tw_store()->saveProfile($p['id'], $p['name'], $more + $was + $p);
}

/** Hang up everything and forget all calls, but remember which replies were already read. */
function real_reset()
{
    foreach ($GLOBALS['real_calls'] as $sid) {
        real_hangup($sid);
    }
    $GLOBALS['real_calls'] = [];
    rig_cli('channel request hangup all');
    sleep(3);
    foreach (['7001', '7002'] as $agent) {
        rig_agent('remove', $agent, '400');
    }
    // Not opencallback_inbox: the service reads the last half hour of replies again, and would act twice on any it forgot.
    foreach (['calls', 'events', 'texts', 'numbers'] as $t) {
        $GLOBALS['db']->query('DELETE FROM opencallback_' . $t);
    }
    rig_global('OCBT_TALK', '6');
    rig_global('OCBT_RANG', '-');
    rig_global('OCBT_QUIET', '0');
    real_profile();   // a run that was cut short may have left it changed
    real_phone('b', 'accept');
    real_mark();
}

/** Two callers on hold behind a busy agent: A in front, B second. Returns B's call id at Twilio. */
function real_two_on_hold()
{
    rig_agent('add', '7001');
    real_call('a', tw_pause(300));
    waitState(tw_number('a'), 'waiting', 60);
    $callB = real_call('b', tw_pause(300));
    waitState(tw_number('b'), 'waiting', 60);
    return $callB;
}

/**
 * Asterisk's own queue holds these callers, front to back ("c d a"): each channel in it is matched to a
 * caller's record. $who is role => number. A caller is recorded as back a moment before they are in the
 * queue, so this waits a little.
 */
function real_queue_holds(array $who, $want, $what)
{
    $have = [];
    try {
        waitFor(function () use ($who, $want, &$have) {
            $have = [];
            preg_match_all('/^\s*\d+\. (\S+) \(wait/m', rig_cli('queue show 400'), $m);
            foreach ($m[1] as $channel) {
                $id = preg_match('/UniqueID: (\S+)/', rig_cli('core show channel ' . $channel), $u) ? $u[1] : '?';
                $c = row('SELECT number FROM opencallback_calls WHERE live_uniqueid = ?', [$id]);
                $have[] = $c ? array_search($c['number'], $who, true) : '?';
            }
            return implode(' ', $have) === $want;
        }, 15, "$what ($want)");
    } catch (ScenarioFailed $e) {
        throw new ScenarioFailed($e->getMessage() . '; it holds: ' . implode(' ', $have));
    }
}

/** Send the service a command the way another program would, and return its answer, which must be yes. */
function real_command(array $fields)
{
    global $amp_conf;
    $ami = new \FreePBX\modules\Opencallback\Ami($amp_conf['ASTMANAGERHOST'], $amp_conf['ASTMANAGERPORT'], $amp_conf['AMPMGRUSER'], $amp_conf['AMPMGRPASS']);
    if (!$ami->connect(\FreePBX\modules\Opencallback\CommandClient::FILTERS)) {
        throw new ScenarioFailed('could not sign in to Asterisk: ' . $ami->error);
    }
    $r = \FreePBX\modules\Opencallback\CommandClient::ask($ami, $fields + ['Queue' => '400', 'By' => 'Scenario'])['result'];
    if (!$r || $r['Ok'] !== '1') {
        throw new ScenarioFailed($fields['Do'] . ' was not done: ' . ($r ? $r['Error'] : 'no answer'));
    }
    return $r;
}

/** Is this call still up, by Twilio's own account? */
function real_call_is_up($sid)
{
    return (real_read(tw('GET', '/Calls/' . $sid . '.json'))['status'] ?? '') === 'in-progress';
}

$scenarios = [];
$onlyWhenNamed = [];

$scenarios['text: a caller who drops gets a real text, and gets their place back by ringing in'] = function () {
    $b = tw_number('b');
    $callB = real_two_on_hold();
    sleep(8);   // long enough on hold for the place to be worth keeping
    real_hangup($callB);
    $c = waitState($b, 'lost', 40);
    check((int) $c['position'] === 2, 'their saved place is number 2');
    $t = waitFor(function () use ($b) {
        return real_sent($b, 'lost');
    }, 20, 'the module handed a lost-call text to Twilio');
    check(strpos($t['body'], 'number 2') !== false, 'the text gives place 2: ' . $t['body']);
    real_wait_text('b', 'number 2', 90);
    real_delivered($b, 'lost');
    real_call('b', tw_pause(300));
    waitState($b, 'requeued', 60);
    sleep(5);
    check((int) callOf($b)['position'] === 2, 'ringing in again put them back at place 2');
    check((int) row('SELECT COUNT(*) n FROM opencallback_calls WHERE number = ?', [$b])['n'] === 1, 'one record for the caller, not two');
};

$scenarios['reply: a lost caller replies 1 by text and is called back on their real number'] = function () {
    $a = tw_number('a');
    $b = tw_number('b');
    $callB = real_two_on_hold();
    sleep(8);
    real_hangup($callB);
    waitState($b, 'lost', 40);
    real_wait_text('b', '', 90);
    real_text('b', '1');
    $c = waitState($b, 'held', 60);
    check($c['requested_via'] === 'lost', 'the reply saved their place for a call back');
    waitFor(function () use ($b) {
        return real_sent($b, 'cb_confirm');
    }, 20, 'the module confirmed by text');
    check((int) callOf($b)['attempts'] === 0, 'not called yet: someone is ahead and no agent is free');
    rig_agent('free', '7001');
    waitState($a, 'done', 60);
    waitState($b, 'requeued', 120);   // rung on the real number, picked up, 1 pressed
    $rung = real_calls_to('b');
    check(count($rung) === 1, "Twilio logged one call to the caller's number, showing the business line as the caller");
    check(strpos(rig_global('OCBT_RANG'), $b . '|' . tw_number('biz') . '|') === 0, 'the module dialled it with the business line as its caller ID');
    rig_agent('free', '7001');
    $c = waitState($b, 'done', 60);
    check($c['result'] === 'answered', 'an agent answered the call back');
};

$scenarios['menu: a caller presses 1 in the queue on a real call, confirms their number, and is called back'] = function () {
    $b = tw_number('b');
    rig_agent('add', '7001');
    real_menu_call();
    $c = waitFor(function () use ($b) {
        $c = callOf($b);
        return ($c && in_array($c['state'], ['held', 'calling', 'requeued'], true)) ? $c : null;
    }, 90, 'the key presses arrived and the place was saved');
    check($c['requested_via'] === 'ivr', 'the call back was asked for from the phone menu');
    check($c['number'] === $b, 'the number to call back is the one they rang from');
    waitState($b, 'requeued', 150);
    rig_agent('free', '7001');
    $c = waitState($b, 'done', 60);
    check($c['result'] === 'answered', 'an agent answered the call back');
};

$scenarios['place: a place-in-line text arrives, and "?", "C" and "X" by text are answered'] = function () {
    $b = tw_number('b');
    $callB = real_two_on_hold();
    waitFor(function () use ($b) {
        return real_sent($b, 'first');
    }, 60, 'the second caller was sent a first text');
    real_wait_text('b', 'number 2', 90);
    real_text('b', '?');
    waitFor(function () use ($b) {
        return real_sent($b, 'status');
    }, 60, 'asking "?" got an answer');
    real_text('b', 'C');
    waitFor(function () use ($b) {
        return (int) callOf($b)['armed'] === 1 && real_sent($b, 'armed');
    }, 60, 'the reply "C" was taken and answered with "you can hang up"');
    real_hangup($callB);
    $c = waitState($b, 'held', 40);
    check($c['requested_via'] === 'sms', 'hanging up saved the place instead of losing it');
    real_text('b', 'X');
    waitState($b, 'cancelled', 60);
    real_delivered($b, 'cancelled');
};

$scenarios['decline: pressing 2 on the real call back cancels it'] = function () {
    $b = tw_number('b');
    real_phone('b', 'decline');
    rig_agent('add', '7001');
    real_menu_call();
    $c = waitState($b, 'cancelled', 180);
    check(strpos($c['reason'], 'declined') !== false, 'the reason is recorded: ' . $c['reason']);
};

$scenarios['missed: a call back that is not answered is tried again, then the place is kept for ringing in'] = function () {
    $b = tw_number('b');
    real_phone('b', 'busy');
    rig_agent('add', '7001');
    real_menu_call();
    waitFor(function () use ($b) {
        $c = callOf($b);
        return $c && (int) $c['attempts'] === 1 && $c['state'] === 'held';
    }, 150, 'the first try was not answered and another is planned');
    real_wait_text('b', '', 90);
    $c = waitState($b, 'lost', 120);
    check($c['lost_reason'] === 'missed' && (int) $c['attempts'] === 2, 'after two tries the place is kept');
    check(array_values(real_calls_to('b')) === ['busy', 'busy'], "Twilio logged two calls to the caller's number, both busy");
    real_call('b', tw_pause(300));
    waitState($b, 'requeued', 60);
    check((int) row('SELECT COUNT(*) n FROM opencallback_calls WHERE number = ?', [$b])['n'] === 1, 'ringing in took up the kept place');
};

$scenarios['silent: a call back picked up without pressing a key, as by voicemail, counts as a failed try'] = function () {
    $b = tw_number('b');
    real_phone('b', 'silent');
    rig_agent('add', '7001');
    real_menu_call();
    $c = waitFor(function () use ($b) {
        $c = callOf($b);
        return ($c && $c['state'] === 'held' && (int) $c['attempts'] === 1) ? $c : null;
    }, 180, 'the try ended without a key press and another is planned');
    $e = row("SELECT detail FROM opencallback_events WHERE call_id = ? AND event = 'try-failed'", [$c['id']]);
    check($e && strpos($e['detail'], 'no key pressed') !== false, 'the reason is recorded: ' . ($e['detail'] ?? ''));
};

$scenarios['hangup: hanging up in the call back menu keeps the place, and a text says so'] = function () {
    $b = tw_number('b');
    rig_agent('add', '7001');
    real_call('a', tw_pause(300));
    waitState(tw_number('a'), 'waiting', 60);
    real_call('b', tw_pause(8) . '<Play digits="1"/>' . tw_pause(4) . '<Hangup/>');
    $c = waitState($b, 'lost', 90);
    check((int) $c['cbid'] > 0, 'they had reached the call back menu, not just dropped from the queue');
    check((int) $c['position'] === 2, 'their place, number 2, is kept');
    real_wait_text('b', 'number 2', 90);
};

$onlyWhenNamed['stop: STOP by text ends the texts, START brings them back'] = function () {
    // STOP ends the business line's texts to this one number. If the number is in other use, that could matter to someone.
    $others = real_other_texts('b');
    check($others === 0, "caller b's number texts nobody outside this test" . ($others ? " ($others other texts found)" : ''));
    $b = tw_number('b');
    $callB = real_two_on_hold();
    waitFor(function () use ($b) {
        return real_sent($b, 'first');
    }, 60, 'the second caller was sent a first text');
    real_wait_text('b', '', 90);
    tw_state(['stopped' => $b]);   // so teardown can undo it if this run is cut short
    real_text('b', 'STOP');
    try {
        waitFor(function () use ($b) {
            $n = row('SELECT status FROM opencallback_numbers WHERE number = ?', [$b]);
            return $n && $n['status'] === 'optout';
        }, 60, 'the module noted that the number wants no texts');
        sleep(8);
        real_hangup($callB);
        waitState($b, 'lost', 40);
        sleep(10);
        check(!textOf($b, 'lost'), 'no lost-call text was sent to a number that said STOP');
    } finally {
        real_text('b', 'START');
        tw_state(['stopped' => '']);
    }
    waitFor(function () use ($b) {
        $n = row('SELECT status FROM opencallback_numbers WHERE number = ?', [$b]);
        return !$n || $n['status'] !== 'optout';
    }, 60, 'START was noted too');
    real_text('b', '?');
    waitFor(function () use ($b) {
        return real_sent($b, 'status');
    }, 60, 'they are texted again when they ask for their place');
    real_delivered($b, 'status');
};

$onlyWhenNamed['spoken: a caller on hold hears their true place on a real line, counting a saved place ahead'] = function () {
    $a = tw_number('a');
    $b = tw_number('b');
    $said = function ($id) {
        $st = $GLOBALS['db']->prepare("SELECT * FROM opencallback_events WHERE call_id = ? AND event = 'said' ORDER BY id");
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    $callA = '';
    real_profile(['say_place' => 1, 'say_first_after' => 12, 'say_every' => 20, 'texts' => 0]);
    rig_global('OCBT_QUIET', '1');   // silence instead of hold music, so that a voice stands out
    try {
        // The only agent is on a break, so the call back B asks for stays a saved place ahead of A.
        rig_agent('add', '7001');
        rig_agent('pause', '7001');
        real_menu_call();
        waitState($b, 'held', 90);
        $callA = real_call('a', tw_pause(180), REAL_RECORD);
        $c = waitState($a, 'waiting', 60);
        check(strpos(rig_cli('queue show 400'), '1. ' . $c['channel']) !== false, 'the queue itself has caller a as number 1');
        $first = waitFor(function () use ($said, $c) {
            return $said($c['id'])[0] ?? null;
        }, 30, 'the module spoke to caller a');
        check($first['detail'] === 'place 2', 'it said place 2, counting the saved place ahead (' . $first['detail'] . ')');
        waitFor(function () use ($said, $c) {
            return count($said($c['id'])) >= 2;
        }, 35, 'and said it again after the interval');
        sleep(9);
        check(strpos(rig_cli('queue show 400'), '1. ' . $c['channel']) !== false, 'caller a never left the queue');
        check((int) row("SELECT COUNT(*) n FROM opencallback_events WHERE call_id = ? AND event IN ('exited', 'returned')", [$c['id']])['n'] === 0,
            'no leaving or rejoining was recorded');
        check(strpos(rig_cli('core show channels concise'), '@ocb-spy') === false, 'the channels that spoke are gone again');
        $times = count($said($c['id']));
        real_hangup($callA);

        // What reached caller a's end of the line. They say nothing themselves, so the side with sound is the phone system's.
        $step = 0.25;
        $sides = real_listen($callA, $step);
        check(count($sides) > 0 && count($sides[0]) * $step > 30, sprintf('the recording holds the call (%d sides, %.0f s)', count($sides), count($sides[0] ?? []) * $step));
        usort($sides, function ($x, $y) use ($step) {
            return tw_loudness($y, $step, 0, 600) <=> tw_loudness($x, $step, 0, 600);
        });
        $heard = tw_heard($sides[0], $step, 0.02);
        say('heard on the line: ' . ($heard ? implode(', ', array_map(function ($h) use ($sides, $step) {
            return sprintf('%.1f to %.1f s (loudness %.3f)', $h[0], $h[1], tw_loudness($sides[0], $step, $h[0], $h[1]));
        }, $heard)) : 'nothing'));
        check(count($heard) === $times, "a voice was heard $times times, as often as the module recorded saying it");
        foreach ($heard as $h) {
            check($h[1] - $h[0] > 3 && $h[1] - $h[0] < 10, sprintf('it lasted as long as the words take (%.1f s)', $h[1] - $h[0]));
        }
        // The recording starts when the call is picked up, about when caller a joined the queue.
        $at = (int) $first['at'] - (int) $c['joined_at'];
        check(abs($heard[0][0] - $at) < 6, sprintf('it began when the module says it did (heard at %.1f s, recorded at %d s)', $heard[0][0], $at));
        $before = tw_loudness($sides[0], $step, max(0, $heard[0][0] - 6), $heard[0][0] - 1);
        $during = tw_loudness($sides[0], $step, $heard[0][0], $heard[0][1]);
        check($during > $before * 4, sprintf('it stands out (loudness %.3f while it was said, %.3f before)', $during, $before));
        check(!tw_drop_recordings(), 'the recording was deleted from Twilio');
    } finally {
        if ($callA !== '') {
            real_hangup($callA);
        }
        if (tw_drop_recordings()) {
            say('NOTE: a recording is still at Twilio; teardown will try again to delete it');
        }
        rig_global('OCBT_QUIET', '0');
        real_profile();
    }
};

$onlyWhenNamed['five: five callers at once, one saving a place and one cut off, are answered in the order they rang'] = function () {
    if (count(tw_state()['callers'] ?? []) < 3) {
        throw new ScenarioFailed('three extra callers are needed: name them in OCB_MORE_CALLERS (dev/local/twilio.env), then teardown and provision');
    }
    $order = ['c', 'd', 'b', 'a', 'e'];   // as they ring in: b, who can be called back, is in the middle
    $who = array_combine($order, array_map('tw_number', $order));
    $places = function () use ($who) {
        return array_map(function ($number) {
            return (int) (callOf($number)['position'] ?? 0);
        }, $who);
    };
    $expect = function (array $want, $what) use ($places) {
        waitFor(function () use ($places, $want) {
            return $places() == $want;
        }, 20, $what . ': ' . json_encode($want));
    };
    $queue = function ($want, $what) use ($who) {
        real_queue_holds($who, $want, $what);
    };

    rig_agent('add', '7001');
    rig_agent('add', '7002');
    $calls = [];
    foreach ($order as $role) {
        $calls[$role] = $role === 'b' ? real_menu_call() : real_call($role, tw_pause(600));
        waitState($who[$role], 'waiting', 60);
    }
    $c = waitState($who['b'], 'held', 90);
    check($c['requested_via'] === 'ivr', 'caller b saved their place from the phone menu while the others wait');
    $all = ['c' => 1, 'd' => 2, 'b' => 3, 'a' => 4, 'e' => 5];
    $expect($all, 'the true places count the saved one');
    $queue('c d a e', 'the queue itself holds the other four, in order');

    real_hangup($calls['d']);
    waitState($who['d'], 'lost', 40);
    sleep(5);
    $expect($all, 'with caller d cut off, nobody moved up past the kept place');
    real_call('d', tw_pause(600));
    waitState($who['d'], 'requeued', 60);
    $expect($all, 'ringing in again gave caller d their old place');
    $queue('c d a e', 'and put them back in front of those who rang after them');
    check((int) callOf($who['b'])['attempts'] === 0, 'caller b has not been called back yet: two are ahead');

    // One agent takes the first three. The saved place gets its turn between them.
    rig_agent('free', '7001');
    waitState($who['c'], 'done', 40);
    sleep(8);
    check((int) callOf($who['b'])['attempts'] === 0, 'still not called back: one is ahead');
    rig_agent('free', '7001');
    waitState($who['d'], 'done', 40);
    waitState($who['b'], 'requeued', 120);
    $queue('b a e', 'caller b was called back in their turn and is first in the queue');
    $expect(['b' => 1, 'a' => 2, 'e' => 3] + $places(), 'the places moved up');
    rig_agent('free', '7001');
    waitState($who['b'], 'done', 60);

    // Two agents at once for the last two.
    sleep(8);
    rig_global('OCBT_TALK', '25');
    rig_agent('free', '7001');
    waitState($who['a'], 'done', 40);
    rig_agent('free', '7002');
    waitState($who['e'], 'done', 20);
    $agents = [callOf($who['a'])['agent'], callOf($who['e'])['agent']];
    check(strpos($agents[0], '7001') !== false && strpos($agents[1], '7002') !== false, 'the last two were answered by two agents (' . implode(', ', $agents) . ')');
    $talking = substr_count(rig_cli('queue show 400'), '(in call)');
    check($talking === 2, "both agents are talking at the same time ($talking)");

    $answered = [];
    $st = $GLOBALS['db']->prepare("SELECT c.number, c.result FROM opencallback_events e JOIN opencallback_calls c ON c.id = e.call_id
        WHERE e.event = 'answered' ORDER BY e.id");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $answered[] = array_search($r['number'], $who, true) . ':' . $r['result'];
    }
    check($answered === array_map(function ($role) {
        return $role . ':answered';
    }, $order), 'all five were answered, in the order they rang in (' . implode(' ', $answered) . ')');
    check((int) row('SELECT COUNT(*) n FROM opencallback_calls')['n'] === 5, 'five callers, five records');
    check(count(real_calls_to('b')) === 1, "Twilio logged one call back, to caller b's number");
    check((int) row('SELECT COUNT(*) n FROM opencallback_texts WHERE number NOT IN (?, ?)', [$who['a'], $who['b']])['n'] === 0,
        'no text went to the three extra callers');
};

$onlyWhenNamed['move: callers are moved in the line, and a call that is with an agent is put back into it'] = function () {
    if (count(tw_state()['callers'] ?? []) < 2) {
        throw new ScenarioFailed('two extra callers are needed: name them in OCB_MORE_CALLERS (dev/local/twilio.env), then teardown and provision');
    }
    $order = ['c', 'd', 'a', 'b'];
    $who = array_combine($order, array_map('tw_number', $order));
    $move = function ($role, $place) use ($who) {
        return real_command(['Do' => 'move', 'Call' => (string) callOf($who[$role])['id'], 'Place' => (string) $place]);
    };
    $commands = tw_store()->setting('commands', '0');
    tw_store()->setSetting('commands', '1');
    try {
        rig_agent('add', '7001');
        $calls = [];
        foreach ($order as $role) {
            $calls[$role] = real_call($role, tw_pause(600));
            waitState($who[$role], 'waiting', 60);
        }
        real_queue_holds($who, 'c d a b', 'four callers wait in the order they rang');

        // To the front, and to an exact place.
        $before = callOf($who['b']);
        $r = $move('b', 'front');
        check($r['From'] === '4' && $r['Place'] === '1', 'the service says: caller b, from place 4 to place 1');
        real_queue_holds($who, 'b c d a', 'caller b is first');
        $after = callOf($who['b']);
        check($after['channel'] === $before['channel'] && $after['joined_at'] === $before['joined_at'], 'on the same call, with the time they waited kept');
        check(real_call_is_up($calls['b']), "and Twilio has caller b's call still up");
        check($move('c', 3)['Place'] === '3', 'the service says: caller c, to place 3');
        real_queue_holds($who, 'b d c a', 'caller c is third');

        // Cut off after being moved.
        sleep(6);
        real_hangup($calls['b']);
        waitState($who['b'], 'lost', 40);
        $calls['b'] = real_call('b', tw_pause(600));
        waitState($who['b'], 'requeued', 60);
        real_queue_holds($who, 'b d c a', 'caller b was cut off, rang in again and is first again');

        // Back too late: the kept place is gone, but the old one can be given back.
        real_hangup($calls['d']);
        $lost = waitState($who['d'], 'lost', 40);
        exec('fwconsole opencallback cancel ' . (int) $lost['id']);
        waitState($who['d'], 'cancelled', 10);
        $calls['d'] = real_call('d', tw_pause(600));
        waitFor(function () use ($who, $lost) {
            $c = callOf($who['d']);
            return (int) $c['id'] !== (int) $lost['id'] && $c['state'] === 'waiting';
        }, 60, 'caller d rang in too late and is a new caller');
        real_queue_holds($who, 'b c a d', 'so they are last');
        $r = $move('d', 'old');
        check($r['Place'] === '2' && $r['Old'] === (string) $lost['id'], 'the service says: caller d, to place 2, from their earlier call');
        real_queue_holds($who, 'b d c a', 'caller d has their old place');

        // An agent answers caller b, and the call is put back into the line while they talk.
        rig_global('OCBT_TALK', '90');
        rig_agent('free', '7001');
        $talk = waitState($who['b'], 'done', 40);
        sleep(6);
        check(substr_count(rig_cli('queue show 400'), '(in call)') === 1, 'caller b is talking to an agent');
        real_queue_holds($who, 'd c a', 'the other three wait');
        $r = real_command(['Do' => 'put', 'Channel' => $talk['channel'], 'Place' => '2']);
        check($r['Joined'] === '1' && $r['Place'] === '2', 'the service says: in the queue, at place 2');
        real_queue_holds($who, 'd b c a', 'caller b waits again, second in line');
        check(real_call_is_up($calls['b']), "and Twilio has caller b's call still up");

        // Everyone is answered, in the order the line has now.
        rig_global('OCBT_TALK', '4');
        foreach (['d', 'b', 'c', 'a'] as $role) {
            sleep(8);
            rig_agent('free', '7001');
            waitState($who[$role], 'done', 40);
        }
        $answered = [];
        $st = $GLOBALS['db']->prepare("SELECT c.number FROM opencallback_events e JOIN opencallback_calls c ON c.id = e.call_id
            WHERE e.event = 'answered' ORDER BY e.id");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $number) {
            $answered[] = array_search($number, $who, true);
        }
        check($answered === ['b', 'd', 'b', 'c', 'a'], 'all were answered in the order of the line, caller b twice (' . implode(' ', $answered) . ')');
        check((int) row('SELECT COUNT(*) n FROM opencallback_texts WHERE number NOT IN (?, ?)', [$who['a'], $who['b']])['n'] === 0,
            'no text went to the extra callers');
    } finally {
        tw_store()->setSetting('commands', $commands);
        rig_global('OCBT_TALK', '6');
    }
};

// ---- run -------------------------------------------------------------------------------------

$args = array_slice($argv, 1);
tw_lock();

if (($args[0] ?? '') === 'selftest') {
    // Each of this script's own Twilio steps, once. Against the real Twilio this places one short call and two texts.
    try {
        real_reset();
        real_phone('b', 'decline');
        $n = tw_find_number(tw_number('b'));
        check($n && strpos($n['voice_url'], rawurlencode('<Play digits="2"/>')) !== false, "caller b's phone was told to press 2");
        real_phone('b', 'accept');
        $sid = real_call('b', tw_pause(8) . '<Hangup/>');
        if (tw_fake() === '') {
            waitState(tw_number('b'), 'waiting', 40);
        }
        real_hangup($sid);
        sleep(1);
        list(, $call) = tw('GET', '/Calls/' . $sid . '.json');
        check(in_array($call['status'] ?? '', ['completed', 'canceled'], true), 'a call can be placed and hung up (' . ($call['status'] ?? '?') . ')');
        tw('POST', '/Messages.json', ['From' => tw_number('biz'), 'To' => tw_number('a'), 'Body' => 'selftest: you are number 2']);
        real_wait_text('a', 'number 2', 60);
        real_text('a', '?');
        if (tw_fake() !== '') {
            // The stand-in's recording: 3 s of silence, a 2 s tone, 3 s of silence, on one side of two.
            $sid = real_call('a', tw_pause(8), REAL_RECORD);
            check(tw_state()['recorded'] === [$sid], 'a recorded call is noted, so teardown would know of it');
            check(count(tw_drop_recordings(0)) === 1, 'a recording of a call still going cannot be deleted yet, and stays noted');
            real_hangup($sid);
            $sides = real_listen($sid, 0.25);
            check(count($sides) === 2 && tw_heard($sides[0], 0.25, 0.02) === [] && tw_heard($sides[1], 0.25, 0.02) === [[3.0, 5.0]],
                'the recording was fetched and the sound found where it is');
            check(!tw_drop_recordings() && !tw_state()['recorded'], 'the recording was deleted again');
        }
        $GLOBALS['real_calls'] = [];
        echo "   PASS\n";
        exit(0);
    } catch (ScenarioFailed $e) {
        echo '   FAIL: ' . $e->getMessage() . "\n";
        exit(1);
    }
}

if (tw_fake() !== '') {
    tw_fail('The scenarios need real calls, so they do not run against the stand-in. Use  php real.php selftest  for a dry run.');
}
if (!tw_registered(10)) {
    tw_fail("The test system is not signed in to Twilio, so calls to the business line would not reach it.\n"
        . "Look at  asterisk -rx 'pjsip show registrations'  and the troubleshooting list in dev/twilio/README.md.");
}
foreach ($onlyWhenNamed as $name => $fn) {
    // Only by its own first word ("stop"), so a filter like "text" never starts it by accident.
    if (in_array(strtolower(strtok($name, ':')), array_map('strtolower', $args), true)) {
        $scenarios[$name] = $fn;
    }
}
echo 'business line ' . tw_number('biz');
foreach (array_merge(['a', 'b'], array_keys(tw_state()['callers'] ?? [])) as $role) {
    echo ", caller $role " . tw_number($role);
}
echo "\n";
exit(run_scenarios($scenarios, $args, 'real_reset') ? 1 : 0);
