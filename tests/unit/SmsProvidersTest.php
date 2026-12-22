<?php
use FreePBX\modules\Opencallback\Sms\Factory;
use FreePBX\modules\Opencallback\Sms\HttpProvider;
use FreePBX\modules\Opencallback\Sms\Twilio;

class FakeHttp
{
    public $requests = [];
    public $responses = [];

    public function __invoke($method, $url, array $headers = [], $body = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        return $this->responses ? array_shift($this->responses) : ['status' => 500, 'body' => ''];
    }

    public function reply($status, $json)
    {
        $this->responses[] = ['status' => $status, 'body' => is_string($json) ? $json : json_encode($json)];
        return $this;
    }
}

function twilio(FakeHttp $http, array $over = [])
{
    return new Twilio($over + ['account_sid' => 'ACtest', 'key_sid' => 'SKtest', 'secret' => 's3cret'], $http);
}

test('Twilio: a text is posted to the account with the API key', function () {
    $http = (new FakeHttp())->reply(201, ['sid' => 'SM123', 'status' => 'queued']);
    $r = twilio($http)->send('+16045550100', '+16045550001', "You're number 3");
    ok($r['ok']);
    eq('SM123', $r['sid']);
    $q = $http->requests[0];
    eq('POST', $q['method']);
    eq('https://api.twilio.com/2010-04-01/Accounts/ACtest/Messages.json', $q['url']);
    ok(in_array('Authorization: Basic ' . base64_encode('SKtest:s3cret'), $q['headers'], true), 'basic auth with the key');
    parse_str($q['body'], $fields);
    ksort($fields);
    eq(['Body' => "You're number 3", 'From' => '+16045550100', 'To' => '+16045550001'], $fields);
});

test('Twilio: without an API key the account and its token sign in', function () {
    $http = (new FakeHttp())->reply(201, ['sid' => 'SM1']);
    twilio($http, ['key_sid' => '', 'secret' => 'tok'])->send('+16045550100', '+16045550001', 'hi');
    ok(in_array('Authorization: Basic ' . base64_encode('ACtest:tok'), $http->requests[0]['headers'], true));
});

test('Twilio: a messaging service can be the sender', function () {
    $http = (new FakeHttp())->reply(201, ['sid' => 'SM1']);
    twilio($http)->send('MG0123456789', '+16045550001', 'hi');
    parse_str($http->requests[0]['body'], $fields);
    eq('MG0123456789', $fields['MessagingServiceSid']);
    ok(!isset($fields['From']));
});

test('Twilio: a refusal because the person opted out is told apart', function () {
    $http = (new FakeHttp())->reply(400, ['code' => 21610, 'message' => 'Attempt to send to unsubscribed recipient']);
    $r = twilio($http)->send('+16045550100', '+16045550001', 'hi');
    ok(!$r['ok']);
    eq('optout', $r['class']);
    contains('21610', $r['error']);
});

test('Twilio: a number that cannot get texts is told apart', function () {
    foreach ([21614, 21211] as $code) {
        $http = (new FakeHttp())->reply(400, ['code' => $code, 'message' => 'not a mobile number']);
        eq('landline', twilio($http)->send('+16045550100', '+16045550001', 'hi')['class'], (string) $code);
    }
});

test('Twilio: any other failure is a plain error', function () {
    $http = (new FakeHttp())->reply(401, ['code' => 20003, 'message' => 'Authenticate']);
    $r = twilio($http)->send('+16045550100', '+16045550001', 'hi');
    ok(!$r['ok']);
    eq('error', $r['class']);
});

test('Twilio: no answer, or a fault on its side, is told apart as the service being down', function () {
    $r = twilio(new FakeHttp())->send('+16045550100', '+16045550001', 'hi');
    ok(!$r['ok']);
    eq('down', $r['class']);
    $http = (new FakeHttp())->reply(0, 'could not connect');
    eq('down', twilio($http)->send('+16045550100', '+16045550001', 'hi')['class']);
});

test('Twilio: received texts can be fetched, newest day only, incoming only', function () {
    $since = gmmktime(10, 0, 0, 12, 22, 2026);
    $http = (new FakeHttp())->reply(200, ['messages' => [
        ['sid' => 'SM3', 'direction' => 'inbound', 'from' => '+16045550001', 'to' => '+16045550100', 'body' => '1',
            'date_sent' => 'Tue, 22 Dec 2026 10:05:00 +0000'],
        ['sid' => 'SM2', 'direction' => 'outbound-api', 'from' => '+16045550100', 'to' => '+16045550001', 'body' => 'x',
            'date_sent' => 'Tue, 22 Dec 2026 10:04:00 +0000'],
        ['sid' => 'SM1', 'direction' => 'inbound', 'from' => '+16045550002', 'to' => '+16045550100', 'body' => 'old',
            'date_sent' => 'Tue, 22 Dec 2026 09:00:00 +0000'],
    ]]);
    $got = twilio($http)->fetchInbound('+16045550100', $since);
    eq(1, count($got));
    eq(['sid' => 'SM3', 'from' => '+16045550001', 'to' => '+16045550100', 'body' => '1', 'at' => $since + 300], $got[0]);
    $q = $http->requests[0];
    eq('GET', $q['method']);
    contains('/Accounts/ACtest/Messages.json?', $q['url']);
    contains('To=%2B16045550100', $q['url']);
    contains('DateSent%3E=2026-12-22', $q['url']);
});

test('Twilio: the state of a sent text can be asked for', function () {
    $http = (new FakeHttp())
        ->reply(200, ['sid' => 'SM1', 'status' => 'delivered', 'error_code' => null])
        ->reply(200, ['sid' => 'SM2', 'status' => 'undelivered', 'error_code' => 30006])
        ->reply(200, ['sid' => 'SM3', 'status' => 'sent', 'error_code' => null])
        ->reply(200, ['sid' => 'SM4', 'status' => 'failed', 'error_code' => 30008]);
    $tw = twilio($http);
    eq(['state' => 'delivered', 'class' => ''], $tw->status('SM1'));
    eq(['state' => 'failed', 'class' => 'landline'], $tw->status('SM2'));
    eq(['state' => 'pending', 'class' => ''], $tw->status('SM3'));
    eq(['state' => 'failed', 'class' => 'error'], $tw->status('SM4'));
    contains('/Messages/SM1.json', $http->requests[0]['url']);
});

test('Twilio: a webhook signature is checked the way Twilio documents it', function () {
    $url = 'https://mycompany.com/myapp.php?foo=1&bar=2';
    $params = ['CallSid' => 'CA1234567890ABCDE', 'Caller' => '+12349013030', 'Digits' => '1234',
        'From' => '+12349013030', 'To' => '+18005551212'];
    ok(Twilio::validSignature('12345', $url, $params, '0/KCTR6DLpKmkAf8muzZqo1nDgQ='));
    ok(!Twilio::validSignature('12345', $url, $params, 'AAAA'));
    ok(!Twilio::validSignature('wrong', $url, $params, '0/KCTR6DLpKmkAf8muzZqo1nDgQ='));
});

test('HTTP provider: a text is posted as JSON to the address given', function () {
    $http = (new FakeHttp())->reply(200, ['id' => 'abc']);
    $p = new HttpProvider(['url' => 'https://sms.example.com/send', 'auth_header' => 'Bearer tok'], $http);
    $r = $p->send('+16045550100', '+16045550001', 'hi');
    ok($r['ok']);
    eq('abc', $r['sid']);
    $q = $http->requests[0];
    eq('https://sms.example.com/send', $q['url']);
    eq(['from' => '+16045550100', 'to' => '+16045550001', 'body' => 'hi'], json_decode($q['body'], true));
    ok(in_array('Authorization: Bearer tok', $q['headers'], true));
    ok(in_array('Content-Type: application/json', $q['headers'], true));
});

test('HTTP provider: anything but a 2xx answer is a failure', function () {
    $http = (new FakeHttp())->reply(503, 'down');
    $p = new HttpProvider(['url' => 'https://sms.example.com/send'], $http);
    $r = $p->send('+16045550100', '+16045550001', 'hi');
    ok(!$r['ok']);
    eq('down', $r['class']);
    $http = (new FakeHttp())->reply(400, 'bad request');
    eq('error', (new HttpProvider(['url' => 'https://sms.example.com/send'], $http))->send('+16045550100', '+16045550001', 'hi')['class']);
});

test('the provider is chosen by the settings', function () {
    eq('twilio', Factory::make(['sms_provider' => 'twilio', 'twilio_account_sid' => 'AC1', 'twilio_secret' => 'x'])->name());
    eq('http', Factory::make(['sms_provider' => 'http', 'http_url' => 'https://x.example'])->name());
    eq('log', Factory::make(['sms_provider' => 'log'])->name());
    eq(null, Factory::make(['sms_provider' => '']));
    eq(null, Factory::make(['sms_provider' => 'twilio']), 'Twilio without its account');
});

test('the practice provider takes every text and sends nothing', function () {
    $p = Factory::make(['sms_provider' => 'log']);
    $r = $p->send('+16045550100', '+16045550001', 'hi');
    ok($r['ok']);
    eq([], $p->fetchInbound('+16045550100', 0));
});
