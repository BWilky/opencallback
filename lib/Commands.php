<?php
namespace FreePBX\modules\Opencallback;

/**
 * What a caller means by a text reply.
 */
class Commands
{
    private static $words = [
        'callback' => ['1', 'C', 'CALL', 'CALLBACK', 'CALL BACK', 'CALL ME', 'CALL ME BACK', 'YES', 'Y'],
        'now' => ['2', 'NOW', 'CALL NOW', 'CALL ME NOW'],
        'cancel' => ['X', '0', 'NO', 'N'],
        'status' => ['?', 'P', 'PLACE', 'STATUS', 'WHERE'],
        // Carriers and text providers act on these themselves; we only follow along.
        'optout' => ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'],
        'optin' => ['START', 'UNSTOP'],
    ];

    /** @return string callback | now | cancel | status | optout | optin | unknown */
    public static function parse($body)
    {
        $text = strtoupper(trim((string) $body));
        if ($text !== '?') {
            $text = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 ]+/', ' ', $text)));
        }
        foreach (self::$words as $command => $list) {
            if (in_array($text, $list, true)) {
                return $command;
            }
        }
        return 'unknown';
    }
}
