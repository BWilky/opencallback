<?php
/**
 * What the scenario scripts share: checks, waiting, looking up records, and the runner.
 * Used by scenarios.php (pretend callers) and dev/twilio/real.php (real phone numbers).
 */
require_once __DIR__ . '/rig.php';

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
    return row('SELECT * FROM opencallback_calls WHERE cidnum = ? OR dial = ? OR number = ? ORDER BY id DESC LIMIT 1', [$cid, $cid, plus($cid)]);
}

/** A caller as the module files them: +1 and ten digits for a pretend caller, unchanged for a full number. */
function plus($cid)
{
    return $cid !== '' && $cid[0] === '+' ? $cid : '+1' . $cid;
}

function textOf($cid, $kind)
{
    return row("SELECT * FROM opencallback_texts WHERE number = ? AND kind = ? AND direction = 'out' ORDER BY id DESC LIMIT 1",
        [plus($cid), $kind]);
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
        ->execute(['test-' . uniqid(), plus($cid), '', $words, time()]);
    say("text from $cid: \"$words\"");
}


/**
 * Run the scenarios whose name contains one of $filters (all of them when there are none).
 * $reset runs before each one and once at the end. Returns the names that failed.
 */
function run_scenarios(array $scenarios, array $filters, callable $reset)
{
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
        $reset();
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
    $reset();
    echo "\n$passed passed, " . count($failed) . " failed\n";
    foreach ($failed as $f) {
        echo "  failed: $f\n";
    }
    return $failed;
}
