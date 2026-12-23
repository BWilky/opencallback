<?php
/* The dialplan the module writes, checked against stand-ins for FreePBX's dialplan classes. */
use FreePBX\modules\Opencallback\Dialplan;
use FreePBX\modules\Opencallback\Profile;

class FakeExtCommand
{
    public $args;

    public function __construct(...$args)
    {
        $this->args = $args;
    }
}
foreach (['noop', 'set', 'goto', 'gotoif', 'gosub', 'agi', 'answer', 'playback', 'saydigits', 'read', 'record', 'hangup',
    'return', 'execif', 'chanspy', 'saynumber', 'wait'] as $app) {
    if (!class_exists('ext_' . $app)) {
        eval('class ext_' . $app . ' extends FakeExtCommand {}');
    }
}

class FakeExt
{
    public $lines = [];
    public $sections = ['ext-queues' => true];

    public function add($context, $exten, $label, $command)
    {
        $this->lines[] = $context . ',' . $exten . ',' . $label . ',' . get_class($command) . '(' . implode('|', $command->args) . ')';
    }

    /** queues FreePBX no longer has: hooking one fails, as it does in FreePBX */
    public $gone = [];

    public function splice($context, $exten, $priority, $command)
    {
        if (in_array((string) $exten, $this->gone, true)) {
            throw new Exception('no such extension');
        }
        $this->lines[] = 'SPLICE ' . $context . ',' . $exten . ',' . $priority . ',' . get_class($command) . '(' . implode('|', $command->args) . ')';
    }

    public function section_exists($section)
    {
        return isset($this->sections[$section]);
    }

    public function has($needle)
    {
        foreach ($this->lines as $line) {
            if (strpos($line, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
}

function dialplanFor(array $profiles, array $queues = [])
{
    $ext = new FakeExt();
    Dialplan::generate($ext, $profiles, $queues, function ($id) {
        return 'custom/rec' . $id;
    });
    return $ext;
}

function testProfile($id, array $over = [])
{
    return ['id' => $id, 'name' => 'Profile ' . $id] + $over + Profile::defaults();
}

test('with no profiles nothing is written', function () {
    eq([], dialplanFor([])->lines);
});

test('every profile is a destination that starts the call back menu', function () {
    $ext = dialplanFor([testProfile(3), testProfile(8)]);
    ok($ext->has('opencallback,3,,ext_set(OCB_ID|3)'));
    ok($ext->has('opencallback,8,,ext_goto(1|s|ocb-request)'));
});

test('a profile uses its own recording where one is chosen and the built-in one elsewhere', function () {
    $ext = dialplanFor([testProfile(3, ['prompt_accept' => 12])]);
    ok($ext->has('ocb-prompts,3,,ext_set(OCB_P_ACCEPT|custom/rec12)'), 'chosen recording');
    ok($ext->has('ocb-prompts,3,,ext_set(OCB_P_CALLBACK|ocb-callback)'), 'built-in recording');
});

test('every spoken prompt can be replaced, so the menus can be in any language', function () {
    $keys = array_keys(Dialplan::PROMPTS);
    foreach ($keys as $key) {
        ok(array_key_exists($key, Profile::defaults()), "$key is a profile setting");
    }
    $all = [];
    foreach ($keys as $i => $key) {
        $all[$key] = 100 + $i;
    }
    $ext = dialplanFor([testProfile(3, $all)], ['400']);
    foreach ($ext->lines as $line) {
        ok(!preg_match('/ext_(playback|read)\(.*\bocb-[a-z-]+/', $line), 'a built-in recording is used directly: ' . $line);
    }
    foreach (glob(__DIR__ . '/../../sounds/en/ocb-*.wav') as $file) {
        $name = basename($file, '.wav');
        if ($name === 'ocb-offer') {
            continue; // for the queue's own periodic announcement, not used by the menus
        }
        $used = false;
        foreach (Dialplan::PROMPTS as $prompt) {
            $used = $used || $prompt[1] === $name;
        }
        ok($used, "$name is the built-in recording for a setting");
    }
});

test('a profile that forces the caller\'s own number does not offer another', function () {
    ok(dialplanFor([testProfile(3, ['forcecid' => 1])])->has('ocb-prompts,3,,ext_set(OCB_OTHER|0)'));
    ok(dialplanFor([testProfile(3)])->has('ocb-prompts,3,,ext_set(OCB_OTHER|1)'));
});

test('linked queues get a step that takes up a saved place, with their profile', function () {
    $ext = dialplanFor([testProfile(3)], ['400' => 3]);
    ok($ext->has('SPLICE ext-queues,400,1,ext_gosub(1|s|ocb-join|400,3)'));
});

test('a call\'s priority travels with it into the queue', function () {
    $ext = dialplanFor([testProfile(3)], ['400' => 3]);
    $carry = 'ext_execif($["${OCB_PRIO}" != ""]|Set|QUEUE_PRIO=${OCB_PRIO})';
    $join = linesOf($ext, 'ocb-join,s,');
    $at = [];
    foreach ($join as $i => $l) {
        foreach (['forget' => 'ext_set(OCB_PRIO|)', 'ask' => 'ext_agi(opencallback.agi,join,${ARG1},${QUEUE_PRIO},${OCB_PLACED},${OCB_BY})',
            'unmark' => 'ext_set(OCB_PLACED|)', 'carry' => $carry] as $what => $text) {
            if (strpos($l, $text) !== false) {
                $at[$what] = $i;
            }
        }
    }
    eq(['forget', 'ask', 'unmark', 'carry'], array_keys($at), 'the join step has all four lines, in this order: ' . show($join));
    ok($at['forget'] < $at['ask'] && $at['ask'] < $at['unmark'] && $at['unmark'] < $at['carry']);
    ok($ext->has('ocb-request,back,,' . $carry), 'back from the call back menu');
    ok($ext->has('ocb-answered,_X!,,' . $carry), 'after accepting a call back');
});

test('each hooked queue gets a front-of-the-queue entry', function () {
    $ext = dialplanFor([testProfile(3)], ['400' => 3, '401' => 3]);
    eq(['ocb-front,400,,ext_noop(Open Queue Callback: front of queue 400)', 'ocb-front,400,,ext_set(QUEUE_PRIO|100000)',
        'ocb-front,400,,ext_set(OCB_PLACED|front)', 'ocb-front,400,,ext_goto(1|400|ext-queues)'], linesOf($ext, 'ocb-front,400,'));
    ok($ext->has('ocb-front,401,,ext_goto(1|401|ext-queues)'));
});

test('with no hooked queue there is no front-of-the-queue entry', function () {
    eq([], linesOf(dialplanFor([testProfile(3)]), 'ocb-front,'));
});

test('a queue that FreePBX no longer has gets no front-of-the-queue entry', function () {
    $ext = new FakeExt();
    $ext->gone = ['400'];
    Dialplan::generate($ext, [testProfile(3)], ['400' => 3, '401' => 3], function ($id) {
        return '';
    });
    eq([], linesOf($ext, 'ocb-front,400,'));
    ok($ext->has('ocb-front,401,,ext_goto(1|401|ext-queues)'));
});

test('call backs can be dialled for calls numbered below ten', function () {
    $ext = dialplanFor([testProfile(3)]);
    ok($ext->has('ocb-answered,_X!,'), 'the pattern takes one digit or more');
    ok($ext->has('ocb-dial,_X!,'));
});

function linesOf(FakeExt $ext, $prefix)
{
    return array_values(array_filter($ext->lines, function ($l) use ($prefix) {
        return strpos($l, $prefix) === 0;
    }));
}

test('the place is saved before the caller is asked to record a name', function () {
    $lines = linesOf(dialplanFor([testProfile(3)]), 'ocb-request,commit,');
    $commit = $record = null;
    foreach ($lines as $i => $l) {
        if (strpos($l, 'request-commit') !== false) {
            $commit = $i;
        }
        if (strpos($l, 'ext_record(') !== false) {
            $record = $i;
        }
    }
    ok($commit !== null && $record !== null && $commit < $record, 'commit at ' . show($commit) . ', record at ' . show($record));
});

test('each step forgets the last answer before asking the script again', function () {
    $ext = dialplanFor([testProfile(3)]);
    foreach (['ocb-request,s,' => 'request-init', 'ocb-request,commit,' => 'request-commit', 'ocb-request,back,' => ',return,',
        'ocb-answered,_X!,' => ',answered,', 'ocb-request,enter,' => 'request-number'] as $prefix => $step) {
        $lines = linesOf($ext, $prefix);
        foreach ($lines as $i => $l) {
            if (strpos($l, 'ext_agi(') !== false && strpos($l, $step) !== false) {
                ok($i > 0 && preg_match('/ext_set\(OCB_(OK|NUMOK)\|0\)/', $lines[$i - 1]), "before $step: " . ($lines[$i - 1] ?? 'nothing'));
            }
        }
    }
    $lines = linesOf($ext, 'ocb-answered,_X!,');
    foreach ($lines as $i => $l) {
        if (strpos($l, 'ext_agi(') !== false && strpos($l, ',accept,') !== false) {
            ok(strpos($lines[$i - 1], 'ext_set(OCB_OK|0)') !== false, 'before accept: ' . $lines[$i - 1]);
        }
    }
});

test('a caller is put back in their queue even when the script could not run', function () {
    $ext = dialplanFor([testProfile(3)]);
    ok($ext->has('ocb-request,back,,ext_goto(1|${QUEUENUM}|ext-queues)'));
});

test('the two ends that speak a place into a waiting caller\'s ear are written', function () {
    $ext = dialplanFor([testProfile(1)]);
    ok($ext->has('ocb-spy,_X!,,ext_chanspy(${OCB_SPY}|qWES)'), 'the listening end whispers to the one caller and ends with them');
    ok($ext->has('ocb-say,_X!,,ext_saynumber(${EXTEN})'), 'the speaking end says the place it was given');
    foreach (['queue-thereare', 'queue-callswaiting', 'queue-youarenext', 'queue-thankyou'] as $file) {
        ok($ext->has('ocb-say,_X!,') && $ext->has('ext_playback(' . $file . ')'), "the queue's own recording $file is used");
    }
});

test('the speaking ends stay out of the call history', function () {
    $ext = dialplanFor([testProfile(1)]);
    ok($ext->has('ocb-spy,_X!,,ext_set(CDR_PROP(disable)|1)'));
    ok($ext->has('ocb-say,_X!,,ext_set(CDR_PROP(disable)|1)'));
});

test('the speaking end uses the caller\'s language', function () {
    $ext = dialplanFor([testProfile(1)]);
    ok($ext->has('ocb-say,_X!,,ext_execif($["${OCB_LANG}" != ""]|Set|CHANNEL(language)=${OCB_LANG})'));
});
