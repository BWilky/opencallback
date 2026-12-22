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
    'return', 'execif'] as $app) {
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

    public function splice($context, $exten, $priority, $command)
    {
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

test('call backs can be dialled for calls numbered below ten', function () {
    $ext = dialplanFor([testProfile(3)]);
    ok($ext->has('ocb-answered,_X!,'), 'the pattern takes one digit or more');
    ok($ext->has('ocb-dial,_X!,'));
});
