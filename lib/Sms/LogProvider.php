<?php
namespace FreePBX\modules\Opencallback\Sms;

/**
 * Practice mode: every text is accepted and none is sent. The texts still show in the module's
 * log, so the wording and timing can be tried out without a provider.
 */
class LogProvider implements ProviderInterface
{
    public function name()
    {
        return 'log';
    }

    public function send($from, $to, $body)
    {
        return ['ok' => true, 'sid' => 'practice-' . substr(md5($to . $body . microtime()), 0, 12), 'error' => '', 'class' => ''];
    }

    public function fetchInbound($to, $since)
    {
        return [];
    }
}
