<?php
/**
 * Real-phone scenarios: calls and texts over the real phone network, between Twilio numbers.
 * The callers are real numbers driven through Twilio's API; the agents are still the test system's
 * pretend ones. Run  php rig.php provision  first. See README.md in this folder.
 *
 *   php real.php              run the standard scenarios (a few calls and texts each: costs cents)
 *   php real.php text menu    run those whose name contains "text" or "menu"
 *   php real.php stop         the STOP test; only runs when named, and only when caller B's number texts nobody else
 *   php real.php selftest     try this script's own Twilio steps (meant for the dry run, see fake.php)
 *
 * No number and no sign-in is written in this file: they come from dev/local/ (see rig.php).
 */
require __DIR__ . '/../pbx/lib.php';
require __DIR__ . '/rig.php';

$GLOBALS['real_calls'] = [];
$GLOBALS['real_seen'] = ['texts' => [], 'calls' => []];

/** Caller $role rings the business line, then does what $twiml says. Returns Twilio's id for the call. */
function real_call($role, $twiml)
{
    list($code, $call) = tw('POST', '/Calls.json', ['From' => tw_number($role), 'To' => tw_number('biz'),
        'Twiml' => '<Response>' . $twiml . '</Response>', 'Timeout' => 40]);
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
    real_call('b', tw_pause(8) . '<Play digits="1"/>' . tw_pause(14) . '<Play digits="1"/>' . tw_pause(8) . '<Hangup/>');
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
echo 'business line ' . tw_number('biz') . ', caller a ' . tw_number('a') . ', caller b ' . tw_number('b') . "\n";
exit(run_scenarios($scenarios, $args, 'real_reset') ? 1 : 0);
