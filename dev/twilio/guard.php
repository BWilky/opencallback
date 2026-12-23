<?php
/**
 * The rules that keep the real-phone tests away from everything but their own numbers. Every request
 * rig.php and real.php make goes through tw_guard() first. Nothing here talks to Twilio, so it is
 * covered by plain tests (tests/unit/TwilioGuardTest.php).
 */

/** The settings of a number that can be written back: Twilio's name when writing => its name when reading. */
const TW_NUMBER_SETTINGS = [
    'VoiceUrl' => 'voice_url', 'VoiceMethod' => 'voice_method', 'VoiceFallbackUrl' => 'voice_fallback_url',
    'VoiceFallbackMethod' => 'voice_fallback_method', 'VoiceApplicationSid' => 'voice_application_sid',
    'VoiceCallerIdLookup' => 'voice_caller_id_lookup', 'VoiceReceiveMode' => 'voice_receive_mode', 'TrunkSid' => 'trunk_sid',
    'SmsUrl' => 'sms_url', 'SmsMethod' => 'sms_method', 'SmsFallbackUrl' => 'sms_fallback_url',
    'SmsFallbackMethod' => 'sms_fallback_method', 'SmsApplicationSid' => 'sms_application_sid',
    'StatusCallback' => 'status_callback', 'StatusCallbackMethod' => 'status_callback_method',
];

/** The settings above, as text, from what Twilio says about a number. */
function tw_number_settings(array $number)
{
    $out = [];
    foreach (TW_NUMBER_SETTINGS as $write => $read) {
        $v = $number[$read] ?? '';
        $out[$write] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    }
    return $out;
}

/** What differs between two readings of a number: name => [before, now]. */
function tw_differences(array $before, array $now)
{
    $out = [];
    foreach ($before as $name => $value) {
        if ($value !== ($now[$name] ?? '')) {
            $out[$name] = [$value, $now[$name] ?? ''];
        }
    }
    return $out;
}

/**
 * May this request be made? Returns null when it may, else why not.
 *
 * $may: numbers    sid => +number, the numbers taking part
 *       callers    +numbers that may only ring the business line: never rung, texted or changed
 *       line       the business line, +number
 *       rented     sids of those the rig rented itself
 *       rent       may it rent?
 *       protected  +numbers that are never touched, whatever the rest says
 *       calls      sids of the calls this run placed
 *       made       sids of the SIP domain and credential list the rig made
 *       recordings sids of the recordings of calls this rig recorded
 */
function tw_guard($method, $url, ?array $fields, array $may)
{
    if ($method === 'GET') {
        return null;
    }
    $fields = $fields ?: [];
    $protected = $may['protected'] ?? [];
    $numbers = array_diff($may['numbers'] ?? [], $protected);
    $made = $may['made'] ?? [];
    $ours = ($fields['FriendlyName'] ?? '') === 'ocb-test';
    $no = "refused: $method " . parse_url($url, PHP_URL_PATH);

    if (!preg_match('#^https://api\.twilio\.com/2010-04-01/Accounts/AC\w+(/[^?]*)$#', $url, $m)) {
        return "$no (not an address these tests use)";
    }
    $path = $m[1];

    if ($path === '/Calls.json' && $method === 'POST') {
        $line = (string) ($may['line'] ?? '');
        if ($line !== '' && !in_array($line, $protected, true) && ($fields['To'] ?? '') === $line
            && in_array($fields['From'] ?? '', array_diff($may['callers'] ?? [], $protected), true)) {
            return null;
        }
    }
    if (($path === '/Calls.json' || $path === '/Messages.json') && $method === 'POST') {
        foreach (['From', 'To'] as $end) {
            if (!in_array((string) ($fields[$end] ?? ''), $numbers, true)) {
                return "$no ($end is " . ($fields[$end] ?? 'missing') . ', which is not one of the numbers taking part)';
            }
        }
        return null;
    }
    if (preg_match('#^/Calls/(CA\w+)\.json$#', $path, $m)) {
        return $method === 'POST' && $fields === ['Status' => 'completed'] && in_array($m[1], $may['calls'] ?? [], true) ? null
            : "$no (only a call placed by this run may be ended)";
    }
    if (preg_match('#^/Recordings/(RE\w+)\.json$#', $path, $m)) {
        return $method === 'DELETE' && in_array($m[1], $may['recordings'] ?? [], true) ? null
            : "$no (only a recording of a call this rig recorded may be deleted)";
    }
    if ($path === '/IncomingPhoneNumbers.json') {
        return $method === 'POST' && !empty($may['rent']) && !in_array($fields['PhoneNumber'] ?? '', $protected, true) ? null
            : "$no (no numbers are rented when using your own)";
    }
    if (preg_match('#^/IncomingPhoneNumbers/(PN\w+)\.json$#', $path, $m)) {
        if (!isset($numbers[$m[1]])) {
            return "$no (not one of the numbers taking part, or a protected one)";
        }
        if ($method === 'DELETE') {
            return in_array($m[1], $may['rented'] ?? [], true) ? null : "$no (your own numbers are never released)";
        }
        return $method === 'POST' && !array_diff_key($fields, TW_NUMBER_SETTINGS) ? null : "$no (not a setting these tests change)";
    }
    if (($path === '/SIP/CredentialLists.json' || $path === '/SIP/Domains.json') && $method === 'POST') {
        return $ours ? null : "$no (only things named ocb-test may be made)";
    }
    if (preg_match('#^/SIP/(?:CredentialLists/(CL\w+)(/Credentials)?|Domains/(SD\w+)(/Auth/(?:Registrations|Calls)/CredentialListMappings)?)\.json$#', $path, $m)) {
        $sid = $m[1] !== '' ? $m[1] : $m[3];
        $below = ($m[2] ?? '') . ($m[4] ?? '');
        return in_array($sid, $made, true) && $method === ($below === '' ? 'DELETE' : 'POST') ? null : "$no (not something this rig made)";
    }
    return "$no (not something these tests do)";
}
