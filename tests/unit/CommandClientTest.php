<?php
/* Sending one command over the phone system's control link and waiting for its answer. */
use FreePBX\modules\Opencallback\CommandClient;

class FakeLink
{
    public $sent = [];
    /** what read() hands back, one batch a call: an array of messages, or a function of the link that returns one */
    public $batches = [];
    public $up = true;

    public function send(array $action)
    {
        if (!$this->up) {
            return null;
        }
        $this->sent[] = $action;
        return 'id' . count($this->sent);
    }

    public function read($wait = 0.5)
    {
        if (!$this->batches) {
            usleep(20000);
            return [];
        }
        $batch = array_shift($this->batches);
        return is_callable($batch) ? $batch($this) : $batch;
    }

    public function ref()
    {
        return $this->sent[0]['Ref'];
    }
}

function userEvent($name, $ref, array $more = [])
{
    return ['Event' => 'UserEvent', 'Privilege' => 'user,all', 'UserEvent' => $name, 'Ref' => $ref] + $more;
}

test('the answer with our reference is returned', function () {
    $link = new FakeLink();
    $link->batches = [
        [userEvent('OpenCallbackResult', 'someone-else', ['Ok' => '0'])],
        function ($l) {
            // Our own command, as every listener hears it, and then its answer.
            return [userEvent('OpenCallback', $l->ref(), ['Do' => 'hello']), userEvent('OpenCallbackResult', $l->ref(), ['Ok' => '1'])];
        },
    ];
    $out = CommandClient::ask($link, ['Do' => 'hello', 'Queue' => '400']);
    eq('1', $out['result']['Ok']);
    eq([], $out['entries']);
    $sent = $link->sent[0];
    eq(['UserEvent', 'OpenCallback', 'hello', '400'], [$sent['Action'], $sent['UserEvent'], $sent['Do'], $sent['Queue']]);
    ok(preg_match('/^cli-[0-9a-f]{8}$/', $sent['Ref']) === 1, 'a reference of its own: ' . $sent['Ref']);
});

test('a reference that was given is kept', function () {
    $link = new FakeLink();
    $link->batches = [[userEvent('OpenCallbackResult', 'mine', ['Ok' => '1'])]];
    $out = CommandClient::ask($link, ['Do' => 'hello', 'Ref' => 'mine']);
    eq('mine', $link->sent[0]['Ref']);
    eq('1', $out['result']['Ok']);
});

test('entries with our reference are collected in order', function () {
    $link = new FakeLink();
    $link->batches = [
        function ($l) {
            return [userEvent('OpenCallbackEntry', $l->ref(), ['Place' => '1']), userEvent('OpenCallbackEntry', 'other', ['Place' => '9'])];
        },
        function ($l) {
            return [userEvent('OpenCallbackEntry', $l->ref(), ['Place' => '2']), userEvent('OpenCallbackResult', $l->ref(), ['Ok' => '1', 'Count' => '2'])];
        },
    ];
    $out = CommandClient::ask($link, ['Do' => 'line', 'Queue' => '400']);
    eq(['1', '2'], array_column($out['entries'], 'Place'));
    eq('2', $out['result']['Count']);
});

test('no answer in time gives null', function () {
    $link = new FakeLink();
    $started = microtime(true);
    $out = CommandClient::ask($link, ['Do' => 'hello'], 0.2);
    eq(null, $out['result']);
    ok(microtime(true) - $started < 2, 'it gives up when told to');
});

test('a link that is down gives null at once', function () {
    $link = new FakeLink();
    $link->up = false;
    eq(['result' => null, 'entries' => []], CommandClient::ask($link, ['Do' => 'hello'], 5));
});

test('every error code has plain words', function () {
    foreach (['off', 'bad_request', 'queue_not_watched', 'no_queue', 'no_such_call', 'gone', 'bad_place', 'no_old_place', 'unsupported',
        'no_channel', 'refused', 'busy', 'timeout'] as $code) {
        $words = CommandClient::explain($code);
        ok(strlen($words) > 15 && $words !== $code && strpos($words, '_') === false, $code . ': ' . $words);
    }
    contains('mystery', CommandClient::explain('mystery'));
});
