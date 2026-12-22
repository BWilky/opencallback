<?php
namespace FreePBX\modules\Opencallback\Sms;

/**
 * Texts through any service with a web address: the text is POSTed as JSON
 * {"from": "...", "to": "...", "body": "..."}. Replies come back through the module's webhook.
 *
 * Settings: url, auth_header (optional value for an Authorization header).
 */
class HttpProvider implements ProviderInterface
{
    private $url;
    private $auth;
    private $http;

    public function __construct(array $settings, ?callable $http = null)
    {
        $this->url = (string) ($settings['url'] ?? '');
        $this->auth = (string) ($settings['auth_header'] ?? '');
        $this->http = $http ?: new Http();
    }

    public function name()
    {
        return 'http';
    }

    public function send($from, $to, $body)
    {
        $headers = ['Content-Type: application/json'];
        if ($this->auth !== '') {
            $headers[] = 'Authorization: ' . $this->auth;
        }
        $r = call_user_func($this->http, 'POST', $this->url, $headers, json_encode(['from' => $from, 'to' => $to, 'body' => $body]));
        $status = (int) ($r['status'] ?? 0);
        if ($status >= 200 && $status < 300) {
            $json = json_decode((string) $r['body'], true);
            $sid = is_array($json) ? (string) ($json['id'] ?? $json['sid'] ?? $json['message_id'] ?? '') : '';
            return ['ok' => true, 'sid' => $sid, 'error' => '', 'class' => ''];
        }
        return ['ok' => false, 'sid' => '', 'error' => $status ? 'HTTP ' . $status : 'no answer',
            'class' => ($status === 0 || $status >= 500) ? 'down' : 'error'];
    }

    public function fetchInbound($to, $since)
    {
        return [];
    }
}
