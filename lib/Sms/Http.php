<?php
namespace FreePBX\modules\Opencallback\Sms;

/**
 * A small web client (curl). Providers take any callable with the same shape, which is how the
 * tests stand in for the network.
 */
class Http
{
    /**
     * @return array status (0 when nothing came back), body
     */
    public function __invoke($method, $url, array $headers = [], $body = null)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_USERAGENT => 'opencallback',
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return ['status' => $out === false ? 0 : $status, 'body' => $out === false ? $error : $out];
    }
}
