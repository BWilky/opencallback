<?php
namespace FreePBX\modules\Opencallback;

/**
 * A call back profile: one set of choices about call backs, texts and lost calls. Queues are linked
 * to a profile, and a profile is also a destination callers can be sent to.
 */
class Profile
{
    /** Every setting with the value it starts at. Whole numbers stay whole numbers. */
    public static function defaults()
    {
        return [
            // Call back: the settings the commercial Queue Callback has.
            'cid' => '',
            'numprepend' => '',
            'patterns' => '',
            'forcecid' => 0,
            'country' => 'US',
            'recordname' => 0,
            'prompt_number' => 0,
            'prompt_name' => 0,
            'prompt_confirmed' => 0,
            'prompt_callback' => 0,
            'prompt_accept' => 0,
            'announcement' => 0,
            'prompt_callat' => 0,
            'prompt_confirm' => 0,
            'prompt_confirm_only' => 0,
            'prompt_invalid' => 0,
            'prompt_unavailable' => 0,
            'prompt_returning' => 0,
            'prompt_welcome' => 0,
            'prompt_cancelled' => 0,
            'cbqueue' => '',
            'timeout' => 30,
            'retries' => 2,
            'retrydelay' => 120,
            'maxcallbacks' => 0,
            'cbtiming' => 0,
            'cbstarttime' => '09:00',
            'cbendtime' => '17:00',
            // Call back: more.
            'timezone' => '',
            'call_at_place' => 1,
            'agents' => 'loggedin',
            'max_hold_minutes' => 480,
            'dial_context' => 'from-internal',
            'dial_format' => 'asis',
            'cid_prefix' => 'CB:',
            'welcome_back' => 1,
            // Spoken place in line.
            'say_place' => 0,
            'say_first_after' => 30,
            'say_every' => 90,
            // Texts.
            'texts' => 0,
            'text_patterns' => '',
            'brand' => '',
            'public_number' => '',
            'hold_texts' => 1,
            'first_after' => 300,
            'min_gap' => 900,
            'min_places' => 2,
            'comeback_place' => 3,
            'max_texts' => 10,
            'sms_callback' => 1,
            // Lost calls.
            'rescue' => 1,
            'rescue_min_wait' => 30,
            'rescue_minutes' => 10,
            'rescue_delay' => 5,
            'rescue_rejoin' => 1,
            'max_rescues' => 2,
        ] + self::messages();
    }

    /** The texts, as they start out. {place}, {brand}, {number}, {until} and {minutes} are filled in. */
    public static function messages()
    {
        return [
            'msg_first' => "{brand}: you're number {place} in line. Stay on the call; we'll text as you move up. Reply 1 to hang up and get a call back, STOP to opt out.",
            'msg_moving' => "You're now number {place} in line.",
            'msg_comeback' => "You're number {place} in line. Please come back to the phone, someone will answer soon.",
            'msg_armed' => "Got it. You can hang up now and we'll call you back at this number when it's your turn.",
            'msg_cb_confirm' => "{brand}: your place in line (number {place}) is saved. We'll call you back at this number when it's your turn. Reply X to cancel.",
            'msg_cb_moving' => "You're now number {place} in line. We'll call you when it's your turn.",
            'msg_cb_calling' => "{brand}: it's your turn. We're calling you now.",
            'msg_cb_missed' => "We just tried to call you. We'll try again in {minutes} min, or reply 2 and we'll call right away.",
            'msg_cb_failed' => "We couldn't reach you. Your place is kept until {until}: call {number} to get back in line.",
            'msg_cb_closed' => "We couldn't reach you, so your call back is closed. Please call us again.",
            'msg_lost' => "{brand}: we lost your call. Your place (number {place}) is kept until {until}. Call back, or reply 1 and we'll call you at your turn. STOP to opt out.",
            'msg_cancelled' => 'Your call back is cancelled.',
            'msg_status' => "You're number {place} in line.",
            'msg_expired' => "Sorry, we couldn't call you back in time. Please call us again.",
            'msg_help' => "Reply 1 for a call back when it's your turn, 2 for a call now, X to cancel, or ? for your place in line.",
        ];
    }

    /** Settings with allowed values, for checking what a form sends. */
    public static function choices()
    {
        return ['agents' => ['none', 'loggedin', 'free'], 'dial_format' => ['asis', 'national', 'e164', 'digits']];
    }

    /** Smallest and largest value of the settings that are numbers. */
    public static function ranges()
    {
        return [
            'timeout' => [5, 300], 'retries' => [0, 20], 'retrydelay' => [10, 7200], 'maxcallbacks' => [0, 10000],
            'call_at_place' => [1, 50], 'max_hold_minutes' => [0, 10080],
            'say_place' => [0, 1], 'say_first_after' => [0, 3600], 'say_every' => [20, 3600],
            'first_after' => [0, 7200], 'min_gap' => [30, 14400], 'min_places' => [1, 50],
            'comeback_place' => [0, 50], 'max_texts' => [1, 50],
            'rescue_min_wait' => [0, 3600], 'rescue_minutes' => [1, 720], 'rescue_delay' => [0, 600],
            'max_rescues' => [1, 20],
        ];
    }

    /**
     * Given saved settings, return every setting: missing ones at their start value, unknown ones
     * dropped, numbers as numbers and within their range.
     */
    public static function merge(array $saved)
    {
        $out = [];
        $ranges = self::ranges();
        $choices = self::choices();
        foreach (self::defaults() as $key => $default) {
            $value = array_key_exists($key, $saved) && $saved[$key] !== null ? $saved[$key] : $default;
            if (is_int($default)) {
                $value = (int) $value;
                if (isset($ranges[$key])) {
                    $value = max($ranges[$key][0], min($ranges[$key][1], $value));
                }
            } else {
                $value = (string) $value;
                if (isset($choices[$key]) && !in_array($value, $choices[$key], true)) {
                    $value = $default;
                }
            }
            $out[$key] = $value;
        }
        if ($out['timezone'] !== '' && !in_array($out['timezone'], timezone_identifiers_list(), true)) {
            $out['timezone'] = '';
        }
        foreach (['cbstarttime', 'cbendtime'] as $key) {
            if (preg_match('/^\s*([01]?\d|2[0-3]):([0-5]\d)\s*$/', $out[$key], $m)) {
                $out[$key] = sprintf('%02d:%02d', $m[1], $m[2]);
            } else {
                $out[$key] = self::defaults()[$key];
            }
        }
        return $out;
    }
}
