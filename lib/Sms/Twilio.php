<?php
namespace FreePBX\modules\Opencallback\Sms;

/**
 * Texts through Twilio's Programmable Messaging.
 *
 * Settings: account_sid, and either key_sid + secret (an API key) or just secret (the auth token).
 */
class Twilio implements ProviderInterface
{
    const API = 'https://api.twilio.com/2010-04-01';

    private $account;
    private $user;
    private $secret;
    private $http;

    public function __construct(array $settings, ?callable $http = null)
    {
        $this->account = (string) ($settings['account_sid'] ?? '');
        $key = (string) ($settings['key_sid'] ?? '');
        $this->user = $key !== '' ? $key : $this->account;
        $this->secret = (string) ($settings['secret'] ?? '');
        $this->http = $http ?: new Http();
    }

    public function name()
    {
        return 'twilio';
    }

    private function call($method, $path, ?array $fields = null)
    {
        $headers = ['Authorization: Basic ' . base64_encode($this->user . ':' . $this->secret)];
        $body = null;
        if ($fields !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $body = http_build_query($fields);
        }
        $r = call_user_func($this->http, $method, self::API . '/Accounts/' . rawurlencode($this->account) . $path, $headers, $body);
        $json = json_decode((string) ($r['body'] ?? ''), true);
        return [(int) ($r['status'] ?? 0), is_array($json) ? $json : [], (string) ($r['body'] ?? '')];
    }

    /** What kind of failure a Twilio error number is. */
    private static function classify($code)
    {
        if ((int) $code === 21610) {
            return 'optout';
        }
        // Not a mobile number, not a valid number, or the carrier says it is a landline.
        return in_array((int) $code, [21614, 21211, 30006], true) ? 'landline' : 'error';
    }

    public function send($from, $to, $body)
    {
        $fields = ['To' => $to, 'Body' => $body];
        if (strncmp($from, 'MG', 2) === 0) {
            $fields['MessagingServiceSid'] = $from;
        } else {
            $fields['From'] = $from;
        }
        list($status, $json, $raw) = $this->call('POST', '/Messages.json', $fields);
        if ($status >= 200 && $status < 300 && !empty($json['sid'])) {
            return ['ok' => true, 'sid' => $json['sid'], 'error' => '', 'class' => ''];
        }
        $code = $json['code'] ?? '';
        $message = $json['message'] ?? ($status ? 'HTTP ' . $status : 'no answer from Twilio: ' . substr($raw, 0, 80));
        $class = ($status === 0 || $status >= 500) ? 'down' : self::classify($code);
        return ['ok' => false, 'sid' => '', 'error' => trim($code . ' ' . $message), 'class' => $class];
    }

    public function fetchInbound($to, $since)
    {
        $query = http_build_query(['To' => $to, 'DateSent>' => gmdate('Y-m-d', $since), 'PageSize' => 100]);
        list($status, $json) = $this->call('GET', '/Messages.json?' . $query);
        $out = [];
        if ($status !== 200 || empty($json['messages'])) {
            return $out;
        }
        foreach ($json['messages'] as $m) {
            $at = strtotime((string) ($m['date_sent'] ?? $m['date_created'] ?? ''));
            if (($m['direction'] ?? '') !== 'inbound' || !$at || $at < $since) {
                continue;
            }
            $out[] = ['sid' => (string) $m['sid'], 'from' => (string) $m['from'], 'to' => (string) $m['to'],
                'body' => (string) $m['body'], 'at' => $at];
        }
        return $out;
    }

    /** @return array state (delivered | failed | pending), class */
    public function status($sid)
    {
        list($status, $json) = $this->call('GET', '/Messages/' . rawurlencode($sid) . '.json');
        $state = $json['status'] ?? '';
        if ($status !== 200 || $state === '') {
            return ['state' => 'pending', 'class' => ''];
        }
        if ($state === 'delivered' || $state === 'read') {
            return ['state' => 'delivered', 'class' => ''];
        }
        if ($state === 'undelivered' || $state === 'failed') {
            return ['state' => 'failed', 'class' => self::classify($json['error_code'] ?? 0)];
        }
        return ['state' => 'pending', 'class' => ''];
    }

    /**
     * Check the X-Twilio-Signature header of a webhook. $url is the full address Twilio called.
     */
    public static function validSignature($authToken, $url, array $params, $signature)
    {
        ksort($params);
        $data = $url;
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }
        $expected = base64_encode(hash_hmac('sha1', $data, (string) $authToken, true));
        return hash_equals($expected, (string) $signature);
    }

    /** A quick sign-in check for the settings page: [ok, message]. */
    public function check()
    {
        list($status, $json) = $this->call('GET', '/Messages.json?PageSize=1');
        if ($status === 200) {
            return [true, 'Twilio accepted the sign-in.'];
        }
        return [false, trim(($json['code'] ?? '') . ' ' . ($json['message'] ?? ($status ? 'HTTP ' . $status : 'no answer from Twilio')))];
    }
}
