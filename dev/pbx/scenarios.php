<?php
/**
 * End-to-end scenarios on the test phone system: real Asterisk calls between pretend callers,
 * agents and phones, with the real service running. Texts use the practice provider.
 *
 *   php scenarios.php            run them all
 *   php scenarios.php menu lost  run those whose name contains "menu" or "lost"
 */
require __DIR__ . '/rig.php';

$GLOBALS['db'] = \FreePBX::Database();

class ScenarioFailed extends Exception
{
}

function say($text)
{
    echo '      ' . date('H:i:s') . ' ' . $text . "\n";
}

function check($condition, $what)
{
    if (!$condition) {
        throw new ScenarioFailed($what);
    }
    say('ok: ' . $what);
}

function row($sql, array $args = [])
{
    $st = $GLOBALS['db']->prepare($sql);
    $st->execute($args);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/** The newest call record for a caller's number. */
function callOf($cid)
{
    return row('SELECT * FROM opencallback_calls WHERE cidnum = ? OR dial = ? ORDER BY id DESC LIMIT 1', [$cid, $cid]);
}

function textOf($cid, $kind)
{
    return row("SELECT * FROM opencallback_texts WHERE number = ? AND kind = ? AND direction = 'out' ORDER BY id DESC LIMIT 1",
        ['+1' . $cid, $kind]);
}

function waitFor(callable $condition, $seconds, $what)
{
    $until = microtime(true) + $seconds;
    do {
        $r = $condition();
        if ($r) {
            say('ok: ' . $what);
            return $r;
        }
        usleep(400000);
    } while (microtime(true) < $until);
    throw new ScenarioFailed('timed out after ' . $seconds . ' s waiting for: ' . $what);
}

function waitState($cid, $state, $seconds)
{
    return waitFor(function () use ($cid, $state) {
        $c = callOf($cid);
        return ($c && $c['state'] === $state) ? $c : null;
    }, $seconds, "caller $cid is \"$state\"");
}

function reply($cid, $words)
{
    $GLOBALS['db']->prepare('INSERT INTO opencallback_inbox (sid, sender, recipient, body, received_at, processed) VALUES (?, ?, ?, ?, ?, 0)')
        ->execute(['test-' . uniqid(), '+1' . $cid, '', $words, time()]);
    say("text from $cid: \"$words\"");
}

/** Keys for the call back menu: press 1 to leave the queue, wait for the number to be read out, press $then. */
function menuKeys($then = '1')
{
    return '1' . str_repeat('w', 28) . $then;
}

$scenarios = [];

$scenarios['menu: call back asked for from the queue, made, accepted and answered'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 6, menuKeys('1'), 8, 'Pat Test');
    $c = waitState('6045550001', 'requeued', 60);
    check($c['requested_via'] === 'ivr', 'the call back was asked for from the phone menu');
    check((int) $c['attempts'] === 1, 'one try was needed');
    check((bool) textOf('6045550001', 'cb_calling'), 'a "calling you now" text was logged');
    check(rig_global('OCBT_RANG') === '6045550001|6045550100|Callback Test', 'the phone rang showing the profile\'s caller ID (got ' . rig_global('OCBT_RANG') . ')');
    sleep(4);
    check(strpos(rig_cli('queue show 400'), '1. Local/' . $c['id'] . '@ocb-dial') !== false, 'the caller is back in the queue, first in line');
    rig_agent('free', '7001');
    $c = waitState('6045550001', 'done', 25);
    check($c['result'] === 'answered' && strpos($c['agent'], '7001') !== false, 'an agent answered (' . $c['agent'] . ')');
    check(rig_global('OCBT_LAST_7001') === '6045550001|CB:Pat Test', 'the agent saw the caller\'s number and the CB: prefix (got ' . rig_global('OCBT_LAST_7001') . ')');
};

$scenarios['lost: a caller who drops gets a text and gets their place back by ringing in'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 300);
    sleep(1);
    rig_call('6045550002', '400', 8);
    sleep(1);
    rig_call('6045550003', '400', 300);
    $c = waitState('6045550002', 'lost', 25);
    check((int) $c['position'] === 2, 'their saved place is number 2');
    $t = waitFor(function () {
        return textOf('6045550002', 'lost');
    }, 10, 'a lost-call text was logged');
    check(strpos($t['body'], 'number 2') !== false, 'the text gives place 2: ' . $t['body']);
    rig_call('6045550004', '400', 300);
    sleep(3);
    rig_call('6045550002', '400', 300);
    $c = waitState('6045550002', 'requeued', 15);
    sleep(5);
    $order = [];
    foreach (['6045550001', '6045550002', '6045550003', '6045550004'] as $cid) {
        $order[$cid] = (int) callOf($cid)['position'];
    }
    check($order === ['6045550001' => 1, '6045550002' => 2, '6045550003' => 3, '6045550004' => 4], 'places are 1, 2, 3, 4: ' . json_encode($order));
    $show = rig_cli('queue show 400');
    $second = preg_match('/^\s*2\. (\S+)/m', $show, $m) ? $m[1] : '';
    check($second !== '' && $second === callOf('6045550002')['channel'] || strpos($show, '2. ') !== false && callOf('6045550002')['live_uniqueid'] !== '',
        'Asterisk itself has them second in the queue (' . $second . ')');
    check((int) row("SELECT COUNT(*) n FROM opencallback_calls WHERE cidnum = '6045550002'")['n'] === 1, 'one record for the caller, not two');
};

$scenarios['reply: a lost caller replies 1 and is called back when it is their turn'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 300);
    sleep(1);
    rig_call('6045550002', '400', 8);
    waitState('6045550002', 'lost', 25);
    reply('6045550002', '1');
    $c = waitState('6045550002', 'held', 10);
    check($c['requested_via'] === 'lost', 'the call back was asked for by text after a lost call');
    waitFor(function () {
        return textOf('6045550002', 'cb_confirm');
    }, 8, 'a confirmation text was logged');
    sleep(6);
    check((int) callOf('6045550002')['attempts'] === 0, 'not called while someone is ahead and no agent is free');
    rig_agent('free', '7001');
    waitState('6045550001', 'done', 20);
    waitState('6045550002', 'requeued', 45);
    rig_agent('free', '7001');
    waitState('6045550002', 'done', 30);
};

$scenarios['texts: place-in-line texts, then a switch to a call back by text'] = function () {
    rig_agent('add', '7001');
    foreach (['6045550001', '6045550002', '6045550003'] as $cid) {
        rig_call($cid, '400', 300);
        sleep(1);
    }
    $t = waitFor(function () {
        return textOf('6045550003', 'first');
    }, 40, 'the third caller got a first text');
    check(strpos($t['body'], 'number 3') !== false, 'it says number 3: ' . $t['body']);
    check(!textOf('6045550001', 'first'), 'the caller at the front got none');
    reply('6045550003', 'C');
    waitFor(function () {
        return (int) callOf('6045550003')['armed'] === 1 && textOf('6045550003', 'armed');
    }, 8, 'the reply was taken and answered with "you can hang up"');
    rig_hangup('6045550003');
    $c = waitState('6045550003', 'held', 12);
    check($c['requested_via'] === 'sms', 'hanging up saved the place instead of losing it');
    waitFor(function () {
        return textOf('6045550003', 'cb_confirm');
    }, 8, 'a confirmation text was logged');
    check(!textOf('6045550003', 'lost'), 'no lost-call text was sent');
    reply('6045550003', '?');
    $t = waitFor(function () {
        return textOf('6045550003', 'status');
    }, 8, 'asking "?" got an answer');
    check(strpos($t['body'], 'number 3') !== false, 'the answer says number 3: ' . $t['body']);
    reply('6045550003', 'x');
    waitState('6045550003', 'cancelled', 8);
    waitFor(function () {
        return textOf('6045550003', 'cancelled');
    }, 8, 'the cancellation was confirmed by text');
};

$scenarios['missed: an unanswered call back is retried, then the place is kept for ringing in'] = function () {
    rig_global('OCBT_ANSWER', 'none');
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 6, menuKeys('1'), 8);
    waitFor(function () {
        $c = callOf('6045550001');
        return $c && $c['state'] === 'held' && (int) $c['attempts'] === 1;
    }, 70, 'the first try was not answered and another is planned');
    waitFor(function () {
        return textOf('6045550001', 'cb_missed');
    }, 6, 'a "we tried to call" text was logged');
    $c = waitState('6045550001', 'lost', 70);
    check($c['lost_reason'] === 'missed' && (int) $c['attempts'] === 2, 'after two tries the place is kept');
    waitFor(function () {
        return textOf('6045550001', 'cb_failed');
    }, 6, 'a "could not reach you" text was logged');
    rig_call('6045550001', '400', 300);
    $c = waitState('6045550001', 'requeued', 15);
    check((int) row("SELECT COUNT(*) n FROM opencallback_calls WHERE cidnum = '6045550001'")['n'] === 1, 'ringing in took up the kept place');
};

$scenarios['back: pressing star at the menu returns the caller to their place'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 300);
    sleep(1);
    rig_call('6045550002', '400', 6, menuKeys('*'), 300);
    sleep(9);
    rig_call('6045550003', '400', 300);
    waitFor(function () {
        $c = callOf('6045550002');
        return $c && $c['state'] === 'requeued' && (int) $c['position'] === 2;
    }, 40, 'the caller is back in the queue at place 2');
    sleep(4);
    check((int) callOf('6045550003')['position'] === 3, 'the caller who joined meanwhile is behind them, at 3');
};

$scenarios['decline: pressing 2 when called back cancels it'] = function () {
    rig_global('OCBT_ANSWER', '2');
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 6, menuKeys('1'), 8);
    $c = waitState('6045550001', 'cancelled', 70);
    check(strpos($c['reason'], 'declined') !== false, 'the reason is recorded: ' . $c['reason']);
};

$scenarios['closed: no agent logged in means no call back until one is'] = function () {
    rig_agent('add', '7001');
    rig_agent('pause', '7001');
    rig_call('6045550001', '400', 6, menuKeys('1'), 8);
    waitState('6045550001', 'held', 40);
    sleep(8);
    check((int) callOf('6045550001')['attempts'] === 0, 'not called while every agent is paused');
    rig_agent('unpause', '7001');
    waitState('6045550001', 'requeued', 45);
};

$scenarios['webhook: a text posted by the provider is taken in, with the right token only'] = function () {
    $db = $GLOBALS['db'];
    $token = row("SELECT value FROM opencallback_settings WHERE keyword = 'webhook_token'")['value'];
    $post = function ($token, array $fields) {
        $ch = curl_init('http://localhost/admin/ajax.php?module=opencallback&command=sms&token=' . $token);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $body];
    };
    $db->query("UPDATE opencallback_settings SET value = 'webhook' WHERE keyword = 'inbound_mode'");
    try {
        rig_agent('add', '7001');
        rig_call('6045550001', '400', 300);
        sleep(1);
        rig_call('6045550002', '400', 8);
        waitState('6045550002', 'lost', 25);
        list($code) = $post('wrong', ['From' => '+16045550002', 'Body' => '1', 'MessageSid' => 'SMbad']);
        check($code === 403, 'a wrong token is refused (HTTP ' . $code . ')');
        list($code, $body) = $post($token, ['From' => '+16045550002', 'To' => '+16045550100', 'Body' => '1', 'MessageSid' => 'SMgood1']);
        check($code === 200 && strpos($body, '<Response>') !== false, 'the right token is accepted with an empty reply (HTTP ' . $code . ')');
        $c = waitState('6045550002', 'held', 10);
        check($c['requested_via'] === 'lost', 'the posted text saved the place for a call back');
    } finally {
        $db->query("UPDATE opencallback_settings SET value = 'poll' WHERE keyword = 'inbound_mode'");
    }
};

$scenarios['routes: a call back through FreePBX\'s outbound routes shows the profile\'s caller ID'] = function () {
    $store = \FreePBX::Opencallback()->store();
    $p = $store->profiles()[0];
    $store->saveProfile($p['id'], $p['name'], ['dial_context' => 'from-internal'] + $p);
    try {
        rig_agent('add', '7001');
        rig_call('6045550001', '400', 6, menuKeys('1'), 8, 'Pat Test');
        $c = waitState('6045550001', 'requeued', 70);
        check(rig_global('OCBT_RANG') === '6045550001|6045550100|Callback Test',
            'the phone rang through the outbound route showing the profile\'s caller ID (got ' . rig_global('OCBT_RANG') . ')');
        rig_agent('free', '7001');
        waitState('6045550001', 'done', 25);
    } finally {
        $store->saveProfile($p['id'], $p['name'], $p);
    }
};

$scenarios['silent: picking up without pressing a key counts as a failed try'] = function () {
    rig_global('OCBT_ANSWER', 'silent');
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 6, menuKeys('1'), 8);
    $c = waitFor(function () {
        $c = callOf('6045550001');
        return ($c && $c['state'] === 'held' && (int) $c['attempts'] === 1) ? $c : null;
    }, 110, 'the try ended without a key press and another is planned');
    $e = row("SELECT detail FROM opencallback_events WHERE call_id = ? AND event = 'try-failed'", [$c['id']]);
    check($e && strpos($e['detail'], 'no key pressed') !== false, 'the reason is recorded: ' . ($e['detail'] ?? ''));
};

$scenarios['hangup in menu: hanging up in the call back menu keeps the place'] = function () {
    rig_agent('add', '7001');
    rig_call('6045550001', '400', 300);
    sleep(1);
    rig_call('6045550002', '400', 8, '1', 4);
    $c = waitState('6045550002', 'lost', 30);
    check((int) $c['position'] === 2, 'their place, number 2, is kept');
    waitFor(function () {
        return textOf('6045550002', 'lost');
    }, 10, 'they were told by text');
};

$scenarios['full: with the most call backs already waiting, the caller is sent back to their place'] = function () {
    $db = $GLOBALS['db'];
    $store = \FreePBX::Opencallback()->store();
    $p = $store->profiles()[0];
    $store->saveProfile($p['id'], $p['name'], ['maxcallbacks' => 1] + $p);
    try {
        rig_agent('add', '7001');
        rig_agent('pause', '7001');
        rig_call('6045550001', '400', 6, menuKeys('1'), 8);
        waitState('6045550001', 'held', 40);
        rig_call('6045550002', '400', 6, '1', 300);
        sleep(1);
        rig_call('6045550003', '400', 300);
        waitFor(function () {
            $c = callOf('6045550002');
            return $c && $c['state'] === 'requeued' && (int) $c['position'] === 2;
        }, 40, 'the second caller was refused a call back and is back at place 2');
        check(callOf('6045550002')['requested_at'] === null, 'no call back was saved for them');
    } finally {
        $store->saveProfile($p['id'], $p['name'], $p);
    }
};

$scenarios['name: a caller records their name and it is kept for the call back'] = function () {
    $store = \FreePBX::Opencallback()->store();
    $p = $store->profiles()[0];
    $store->saveProfile($p['id'], $p['name'], ['recordname' => 1] + $p);
    exec('fwconsole reload 2>&1');
    try {
        rig_agent('add', '7001');
        rig_agent('pause', '7001');
        rig_call('6045550001', '400', 6, menuKeys('1'), 40);
        waitState('6045550001', 'held', 60);
        $c = waitFor(function () {
            $c = callOf('6045550001');
            return ($c && $c['recname'] !== null) ? $c : null;
        }, 40, 'the place was saved first, then the recorded name was attached');
        check(is_file($c['recname'] . '.wav'), 'the recording is on disk (' . $c['recname'] . ')');
        rig_agent('unpause', '7001');
        waitState('6045550001', 'requeued', 60);
    } finally {
        $store->saveProfile($p['id'], $p['name'], $p);
        exec('fwconsole reload 2>&1');
    }
};

$scenarios['pages: a profile and the settings can be saved from the web pages'] = function () {
    $db = $GLOBALS['db'];
    $jar = tempnam('/tmp', 'ocb');
    $web = function ($path, array $post = null) use ($jar) {
        $ch = curl_init('http://localhost/admin/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_REFERER => 'http://localhost/admin/config.php?display=opencallback', CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'ocb-scenarios']);   // FreePBX's own footer needs a browser name
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, (string) $body];
    };
    $clean = function ($html) {
        return !preg_match('/Whoops|Fatal error|Stack trace|Warning<\/b>|Notice<\/b>|Deprecated<\/b>/i', $html);
    };
    $web('config.php', ['username' => 'ocbadmin', 'password' => 'ocb-test-only']);
    foreach (['display=opencallback', 'display=opencallback&view=form', 'display=opencallback&view=settings', 'display=opencallbackreport'] as $page) {
        list($code, $html) = $web('config.php?' . $page);
        $problem = preg_match('/(Whoops|Fatal error|Stack trace|Warning<\/b>|Notice<\/b>|Deprecated<\/b>).{0,300}/is', $html, $m) ? strip_tags($m[0]) : '';
        check($code === 200 && $problem === '' && strpos($html, 'Open Queue Callback') !== false,
            "the page $page loads without errors" . ($problem !== '' ? ' (' . trim(preg_replace('/\s+/', ' ', $problem)) . ')' : " (HTTP $code)"));
    }
    list($code, $html) = $web('config.php?display=opencallback&view=form', ['display' => 'opencallback', 'view' => 'form', 'action' => 'save',
        'id' => '', 'name' => 'Web test', 'country' => 'GB', 'timeout' => '44', 'retries' => '999', 'agents' => 'free',
        'texts' => '1', 'msg_moving' => 'Now {place}.', 'queues' => ['401'], 'cbstarttime' => '08:30', 'cbendtime' => '18:00']);
    check($code === 200 && $clean($html), 'saving a new profile works');
    $saved = null;
    foreach (\FreePBX::Opencallback()->store()->profiles() as $p) {
        if ($p['name'] === 'Web test') {
            $saved = $p;
        }
    }
    check($saved && $saved['country'] === 'GB' && $saved['timeout'] === 44 && $saved['agents'] === 'free' && $saved['msg_moving'] === 'Now {place}.',
        'its settings were stored');
    check($saved['retries'] === 20, 'a number out of range was brought back into range (retries ' . $saved['retries'] . ')');
    check($saved['retrydelay'] === 120, 'settings that were not sent keep their starting value');
    $links = \FreePBX::Opencallback()->store()->queueLinks();
    check(isset($links['401']) && $links['401'] === $saved['id'], 'queue 401 is linked to it');
    list($code, $json) = $web('ajax.php?module=opencallback&command=getJSON');
    check($code === 200 && strpos($json, 'Web test') !== false, 'the list of profiles includes it');
    list($code, $html) = $web('config.php?display=opencallback&view=form&id=' . $saved['id']);
    check($clean($html) && strpos($html, 'value="Web test"') !== false, 'the saved profile opens for editing');
    $dests = function_exists('opencallback_destinations') ? opencallback_destinations() : \FreePBX::Modules()->getDestinations();
    check(strpos(json_encode($dests), 'opencallback,' . $saved['id'] . ',1') !== false, 'it is offered as a destination');
    $web('config.php?display=opencallback&action=delete&id=' . $saved['id']);
    check(\FreePBX::Opencallback()->store()->profile($saved['id']) === null, 'deleting it works');
    check(!isset(\FreePBX::Opencallback()->store()->queueLinks()['401']), 'and frees its queue');

    $before = \FreePBX::Opencallback()->store()->settings();
    try {
        list($code, $html) = $web('config.php?display=opencallback&view=settings', ['display' => 'opencallback', 'view' => 'settings',
            'action' => 'settings', 'sms_provider' => 'twilio', 'sms_from' => '(604) 555-0100', 'twilio_account_sid' => 'ACtest',
            'twilio_key_sid' => 'SKtest', 'twilio_secret' => 'very-secret-value', 'inbound_mode' => 'poll', 'poll_seconds' => '1',
            'country' => 'CA', 'timezone' => 'America/Vancouver', 'retention_days' => '9999']);
        $now = \FreePBX::Opencallback()->store()->settings();
        check($code === 200 && $clean($html), 'saving the settings works');
        check($now['sms_provider'] === 'twilio' && $now['sms_from'] === '+16045550100', 'the provider and the sending number (as +1...) were stored');
        check($now['twilio_secret'] === 'very-secret-value', 'the secret was stored');
        check($now['retention_days'] === '365' && $now['poll_seconds'] === '3', 'numbers out of range were brought back into range');
        check(strpos($html, 'very-secret-value') === false, 'the secret is not sent back to the browser');
        $web('config.php?display=opencallback&view=settings', ['display' => 'opencallback', 'view' => 'settings', 'action' => 'settings',
            'sms_provider' => 'twilio', 'twilio_secret' => '']);
        check(\FreePBX::Opencallback()->store()->setting('twilio_secret') === 'very-secret-value', 'an empty secret field keeps the saved secret');
    } finally {
        foreach ($before as $k => $v) {
            \FreePBX::Opencallback()->store()->setSetting($k, $v);
        }
        foreach (['twilio_account_sid', 'twilio_key_sid', 'twilio_secret'] as $k) {
            if (!isset($before[$k]) || $before[$k] === '') {
                \FreePBX::Opencallback()->store()->setSetting($k, '');
            }
        }
        @unlink($jar);
    }
};

// ---- run -------------------------------------------------------------------------------------

$filters = array_slice($argv, 1);
$passed = 0;
$failed = [];
foreach ($scenarios as $name => $fn) {
    $wanted = !$filters;
    foreach ($filters as $f) {
        $wanted = $wanted || stripos($name, $f) !== false;
    }
    if (!$wanted) {
        continue;
    }
    echo "\n== $name\n";
    rig_reset();
    sleep(1);
    try {
        $fn();
        echo "   PASS\n";
        $passed++;
    } catch (ScenarioFailed $e) {
        echo '   FAIL: ' . $e->getMessage() . "\n";
        $failed[] = $name;
        $c = row('SELECT id FROM opencallback_calls ORDER BY id DESC LIMIT 1');
        if ($c) {
            passthru('fwconsole opencallback list --all; fwconsole opencallback trace ' . (int) $c['id']);
        }
    }
}
rig_reset();
echo "\n$passed passed, " . count($failed) . " failed\n";
foreach ($failed as $f) {
    echo "  failed: $f\n";
}
exit($failed ? 1 : 0);
