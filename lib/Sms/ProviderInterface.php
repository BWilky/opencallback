<?php
namespace FreePBX\modules\Opencallback\Sms;

/**
 * A service that sends and receives texts.
 */
interface ProviderInterface
{
    /**
     * @return array ok (bool), sid (string), error (string),
     *               class ('' | 'optout' | 'landline' | 'error' | 'down'): what kind of failure it was;
     *               'down' means the service itself did not answer
     */
    public function send($from, $to, $body);

    /**
     * Texts received by $to since $since (seconds since 1970), for providers that can be asked.
     *
     * @return array list of sid, from, to, body, at
     */
    public function fetchInbound($to, $since);

    /** @return string short name for logs */
    public function name();
}
