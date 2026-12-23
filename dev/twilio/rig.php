<?php
/**
 * Real-phone test rig: connects the test phone system (dev/pbx) to Twilio numbers, so calls and
 * texts go over the real phone network. See README.md in this folder.
 *
 *   php rig.php check        is the sign-in good?
 *   php rig.php provision    get three numbers (business line, caller A, caller B), make the SIP
 *                            sign-in, point the numbers at the test system, configure it
 *   php rig.php status       what is rented and set up
 *   php rig.php teardown     release what was rented, put borrowed numbers and the test system back
 *
 * Everything private is read from dev/local/twilio.env (copy twilio.env.example there): the Twilio
 * sign-in and, if you would rather use numbers you already have than rent new ones, those numbers.
 * With your own numbers nothing is rented or released: their settings are saved first, put back at
 * teardown, and read again to make sure. guard.php refuses every request about any other number.
 * What the rig made is remembered in dev/local/twilio-state.json. Git ignores that whole folder.
 *
 * How the test system is reached without a public address: it registers with a Twilio SIP domain.
 * Calls in arrive over that registration and call backs leave through the same domain, whose
 * instructions ring caller B and nobody else.
 * The numbers' call instructions are plain TwiML served by Twilio's "echo" twimlet.
 *
 * Dry run: with OCB_TWILIO_API=http://127.0.0.1:8099 in the environment (see fake.php) nothing is
 * rented, no sign-in is needed, and the test system keeps its practice text provider.
 */
require_once __DIR__ . '/../pbx/rig.php';   // starts FreePBX and brings the test system's helpers
require_once __DIR__ . '/guard.php';        // what these scripts may ask of Twilio

const TW_LOCAL = __DIR__ . '/../local';
const TW_ROLES = ['biz' => 'OCB_NUMBER_BIZ', 'a' => 'OCB_NUMBER_A', 'b' => 'OCB_NUMBER_B'];
const TW_MORE = 'OCB_MORE_CALLERS';   // extra callers who only ring in (roles c, d, e ...), separated by commas
const TW_NEVER = 'OCB_NEVER';   // numbers that are never touched, separated by commas
const TW_MARK = '; written by opencallback dev/twilio/rig.php';

/** The address of the stand-in for Twilio (fake.php) when this is a dry run, else ''. */
function tw_fake()
{
    return rtrim((string) getenv('OCB_TWILIO_API'), '/');
}

function tw_fail($message)
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function tw_env()
{
    static $env = null;
    if ($env === null) {
        $env = [];
        foreach (@file(TW_LOCAL . '/twilio.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
                $env[$m[1]] = trim($m[2], "\"' \t");
            }
        }
        if (tw_fake() !== '') {
            $env = ['TWILIO_ACCOUNT_SID' => 'ACfake', 'TWILIO_API_KEY_SID' => 'SKfake', 'TWILIO_API_KEY_SECRET' => 'fake'] + $env;
            // A dry run never takes numbers from the private file: only made-up ones, from the environment.
            foreach (array_merge(array_values(TW_ROLES), [TW_MORE, TW_NEVER, 'OCB_REPOINT_OK']) as $key) {
                $env[$key] = (string) getenv($key);
            }
        }
        if (empty($env['TWILIO_ACCOUNT_SID'])) {
            tw_fail('dev/local/twilio.env is missing TWILIO_ACCOUNT_SID (copy dev/twilio/twilio.env.example there and fill it in)');
        }
        if (empty($env['TWILIO_AUTH_TOKEN']) && (empty($env['TWILIO_API_KEY_SID']) || empty($env['TWILIO_API_KEY_SECRET']))) {
            tw_fail('dev/local/twilio.env needs TWILIO_API_KEY_SID and TWILIO_API_KEY_SECRET, or TWILIO_AUTH_TOKEN');
        }
    }
    return $env;
}

/** [user, password] for Twilio's API: an API key if there is one, else the account and its auth token. */
function tw_login()
{
    $env = tw_env();
    return !empty($env['TWILIO_API_KEY_SID']) ? [$env['TWILIO_API_KEY_SID'], $env['TWILIO_API_KEY_SECRET']]
        : [$env['TWILIO_ACCOUNT_SID'], $env['TWILIO_AUTH_TOKEN']];
}

/** A setting that lists numbers, as + and digits, however they were typed. */
function tw_list($key)
{
    $out = [];
    foreach (explode(',', tw_env()[$key] ?? '') as $typed) {
        $digits = preg_replace('/\D/', '', $typed);
        if ($digits !== '') {
            $out[] = '+' . (strlen($digits) === 10 ? '1' : '') . $digits;
        }
    }
    return $out;
}

/** The numbers that are never touched. */
function tw_never()
{
    return tw_list(TW_NEVER);
}

/** What the gate in guard.php goes by: who takes part, what is off limits, what this rig made. */
function tw_may()
{
    $state = tw_state();
    $may = ['numbers' => [], 'rented' => [], 'rent' => !tw_borrowing(), 'calls' => $GLOBALS['tw_calls'] ?? [], 'protected' => tw_never(),
        'recordings' => $GLOBALS['tw_recordings'] ?? [],
        'callers' => array_values($state['callers'] ?? []), 'line' => $state['numbers']['biz']['number'] ?? '',
        'made' => array_values(array_filter([$state['domain'] ?? '', $state['credlist'] ?? '']))];
    foreach ($state['numbers'] ?? [] as $n) {
        $may['numbers'][$n['sid']] = $n['number'];
        if (empty($n['own'])) {
            $may['rented'][] = $n['sid'];
        }
    }
    return $may;
}

/** Are the account's own numbers used (named in twilio.env), rather than rented ones? */
function tw_borrowing()
{
    return (bool) array_filter(array_intersect_key(tw_env(), array_flip(array_merge(array_values(TW_ROLES), [TW_MORE]))));
}

/**
 * Every request passes the gate first. $restoring is for teardown, which only touches the numbers taking
 * part: it must finish even if one of them was put on the never-touch list since.
 *
 * @return array [HTTP status, decoded answer]
 */
function tw_request($method, $url, ?array $fields = null, $restoring = false)
{
    $refused = tw_guard($method, $url, $fields, ($restoring ? ['protected' => []] : []) + tw_may());
    if ($refused !== null) {
        tw_fail($refused);
    }
    $placing = $method === 'POST' && substr($url, -11) === '/Calls.json';
    $ch = curl_init(tw_address($url));
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERPWD => implode(':', tw_login())]);
    if ($fields !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string) $body, true);
    if ($placing && !empty($json['sid'])) {
        $GLOBALS['tw_calls'][] = $json['sid'];
        if (($fields['Record'] ?? '') === 'true') {
            // On record at once, so teardown can delete the recording if this run is cut short.
            tw_state(['recorded' => array_merge(tw_state()['recorded'] ?? [], [$json['sid']])]);
        }
    }
    return [$code, is_array($json) ? $json : []];
}

/** Where a request really goes: to Twilio, or to the stand-in in a dry run. */
function tw_address($url)
{
    return tw_fake() === '' ? $url
        : str_replace(['https://api.twilio.com', 'https://messaging.twilio.com'], [tw_fake() . '/api', tw_fake() . '/messaging'], $url);
}

/** Fetch a recording's sound into $file, which only this user can read. Returns the HTTP status. */
function tw_fetch_recording($sid, $file)
{
    @unlink($file);
    $out = fopen($file, 'x');
    if (!$out || !chmod($file, 0600)) {
        tw_fail("could not write $file");
    }
    $ch = curl_init(tw_address('https://api.twilio.com/2010-04-01/Accounts/' . tw_env()['TWILIO_ACCOUNT_SID'] . "/Recordings/$sid.wav"));
    curl_setopt_array($ch, [CURLOPT_FILE => $out, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERPWD => implode(':', tw_login())]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($out);
    return $code;
}

/**
 * Delete the recordings of the calls this rig recorded. Twilio only deletes one when its call has
 * ended and it is ready, so this waits a while. Returns the calls whose recording is still there;
 * they stay on record, so teardown tries them again.
 */
function tw_drop_recordings($seconds = 60)
{
    $calls = tw_state()['recorded'] ?? [];
    if (!$calls) {
        return [];
    }
    $until = time() + $seconds;
    $empty = [];
    while (true) {
        foreach ($calls as $i => $call) {
            list($code, $json) = tw('GET', "/Calls/$call/Recordings.json");
            if ($code !== 200 && $code !== 404) {
                continue;
            }
            $found = array_filter($json['recordings'] ?? [], function ($r) {
                return !in_array($r['status'] ?? '', ['deleted', 'absent'], true);
            });
            // None yet can mean it is still being made; asked a few times, it means the call was never picked up.
            $empty[$call] = $found ? 0 : ($empty[$call] ?? 0) + 1;
            $gone = $found || $empty[$call] >= 4;
            foreach ($found as $r) {
                $GLOBALS['tw_recordings'][] = $r['sid'];
                list($code) = tw('DELETE', '/Recordings/' . $r['sid'] . '.json');
                $gone = $gone && (($code >= 200 && $code < 300) || $code === 404);
            }
            if ($gone) {
                unset($calls[$i]);
                tw_state(['recorded' => array_values($calls)]);
            }
        }
        if (!$calls || time() >= $until) {
            return array_values($calls);
        }
        sleep(3);
    }
}

function tw($method, $path, ?array $fields = null, $restoring = false)
{
    return tw_request($method, 'https://api.twilio.com/2010-04-01/Accounts/' . tw_env()['TWILIO_ACCOUNT_SID'] . $path, $fields, $restoring);
}

function tw_must(array $result, $what)
{
    list($code, $json) = $result;
    if ($code < 200 || $code >= 300) {
        tw_fail("$what failed: HTTP $code " . ($json['code'] ?? '') . ' ' . ($json['message'] ?? ''));
    }
    return $json;
}

function tw_state_file()
{
    return TW_LOCAL . (tw_fake() !== '' ? '/phone-tests-state.dryrun.json' : '/phone-tests-state.json');
}

/** What the rig must remember, above all how your numbers were before. Written whole or not at all. */
function tw_state(?array $set = null)
{
    $file = tw_state_file();
    $state = [];
    if (is_file($file)) {
        $state = json_decode((string) file_get_contents($file), true);
        if (!is_array($state)) {
            tw_fail("$file cannot be read. It says how to put your numbers back: do not delete it, repair it or restore a copy.");
        }
    }
    if ($set !== null) {
        $state = $set + $state;
        @mkdir(TW_LOCAL, 0700, true);
        $text = json_encode($state, JSON_PRETTY_PRINT);
        $new = $file . '.new';
        if ($text === false || file_put_contents($new, $text) !== strlen($text) || !chmod($new, 0600) || !rename($new, $file)) {
            tw_fail("could not write $file. Nothing more is changed.");
        }
    }
    return $state;
}

/** Only one of provision, the scenarios and teardown at a time: together they would undo each other's work. */
function tw_lock()
{
    // Closed on exec ("e"), or the phone system the rig restarts would inherit it and hold it for good.
    $GLOBALS['tw_lock'] = fopen(sys_get_temp_dir() . '/ocb-phone-tests.lock', 'ce');
    if (!$GLOBALS['tw_lock'] || !flock($GLOBALS['tw_lock'], LOCK_EX | LOCK_NB)) {
        tw_fail('another run of these scripts is still going: wait for it, or end it (pgrep -fa dev/twilio), then try again');
    }
}

/** The number playing a part (biz, a, b, or an extra caller: c, d, e ...), as +1... */
function tw_number($role)
{
    $state = tw_state();
    $number = $state['numbers'][$role]['number'] ?? $state['callers'][$role] ?? '';
    if ($number === '') {
        tw_fail("no number for \"$role\" yet: run  php rig.php provision  first");
    }
    return $number;
}

/** The address of Twilio's echo twimlet answering with this TwiML. */
function tw_echo($twiml)
{
    return 'https://twimlets.com/echo?Twiml=' . rawurlencode($twiml);
}

/** TwiML that waits $seconds (in pieces of a minute at most). */
function tw_pause($seconds)
{
    $out = '';
    for ($left = (int) $seconds; $left > 0; $left -= 60) {
        $out .= '<Pause length="' . min(60, $left) . '"/>';
    }
    return $out;
}

/**
 * What a caller's own phone does when it is rung:
 *   accept   pick up, press 1 after the greeting, stay on the line
 *   decline  pick up and press 2
 *   silent   pick up and press nothing
 *   busy     do not pick up
 */
function tw_callee($how = 'accept')
{
    // Twilio does not pick up while instructions begin with a pause, so they begin with half a second of keying nothing.
    $pickUp = '<Response><Play digits="w"/>';
    switch ($how) {
        case 'busy':
            return '<Response><Reject reason="busy"/></Response>';
        case 'silent':
            return $pickUp . tw_pause(120) . '</Response>';
        case 'decline':
            return $pickUp . tw_pause(6) . '<Play digits="2"/>' . tw_pause(20) . '</Response>';
        default:
            return $pickUp . tw_pause(6) . '<Play digits="1"/>' . tw_pause(180) . '</Response>';
    }
}

/**
 * Change some settings of a number taking part, and make sure nothing else changed with them. If
 * something did, the number is put back as it was found and the run stops.
 */
function tw_change_number($role, array $fields)
{
    $n = tw_state()['numbers'][$role];
    $path = '/IncomingPhoneNumbers/' . $n['sid'] . '.json';
    $before = tw_number_settings(tw_must(tw('GET', $path), "reading {$n['number']}"));
    $now = tw_number_settings(tw_must(tw('POST', $path, $fields), "changing {$n['number']}"));
    $also = array_diff_key(tw_differences($before, $now), $fields);
    if ($also) {
        tw('POST', $path, array_intersect_key($before, $also + $fields));
        tw_fail("changing {$n['number']} also changed " . implode(', ', array_keys($also)) . '; it was put back. Run teardown and look at the number.');
    }
}

/** Put one of your own numbers back as it was before the test. Returns what still differs. */
function tw_put_back(array $n)
{
    $path = '/IncomingPhoneNumbers/' . $n['sid'] . '.json';
    $read = function () use ($path, $n) {
        list($code, $json) = tw('GET', $path);
        return $code === 200 ? tw_differences($n['before'], tw_number_settings($json)) : ['(could not be read)' => ['', "HTTP $code"]];
    };
    $differs = $read();
    if ($differs && !isset($differs['(could not be read)'])) {
        tw('POST', $path, array_intersect_key($n['before'], $differs), true);
        $differs = $read();
    }
    return $differs;
}

/** Find one of the account's numbers. */
function tw_find_number($number)
{
    $found = tw_must(tw('GET', '/IncomingPhoneNumbers.json?' . http_build_query(['PhoneNumber' => $number])), "looking up $number");
    return $found['incoming_phone_numbers'][0] ?? null;
}

/** Check the numbers named in twilio.env and save how they are now. Changes nothing at Twilio. */
function tw_borrow(array $state)
{
    $env = tw_env();
    $never = tw_never();
    if (!$never) {
        tw_fail(TW_NEVER . ' is empty. List the numbers that must never be touched (your main line, an emergency line) before borrowing any.');
    }
    foreach ($never as $number) {
        if (!preg_match('/^\+\d{11,15}$/', $number)) {
            tw_fail(TW_NEVER . " holds $number, which is not a whole phone number");
        }
    }
    $found = $named = [];
    // First the names alone, so a slip in one of them stops everything before Twilio is asked at all.
    foreach (TW_ROLES as $key) {
        $number = $env[$key] ?? '';
        if ($number === '') {
            tw_fail("$key is empty. Name all three numbers, or none to rent them.");
        }
        if (in_array($number, $never, true)) {
            tw_fail("$key={$number} is on the list of numbers that are never touched (" . TW_NEVER . ')');
        }
        if (in_array($number, $named, true)) {
            tw_fail("$number is named twice");
        }
        $named[] = $number;
    }
    $callers = [];
    foreach (tw_list(TW_MORE) as $i => $number) {
        if (!preg_match('/^\+\d{11,15}$/', $number) || in_array($number, $never, true) || in_array($number, $named, true)) {
            tw_fail(TW_MORE . " holds $number, which is not a whole phone number, is named twice, or is never to be touched (" . TW_NEVER . ')');
        }
        $named[] = $number;
        $callers[chr(ord('c') + $i)] = $number;
    }
    if (isset($state['callers']) && $state['callers'] !== $callers) {
        tw_fail(TW_MORE . ' changed since the last provision: run teardown first');
    }
    $inService = [];
    foreach (tw_must(tw_request('GET', 'https://messaging.twilio.com/v1/Services?PageSize=100'), 'reading the messaging services')['services'] ?? [] as $service) {
        $members = tw_must(tw_request('GET', "https://messaging.twilio.com/v1/Services/{$service['sid']}/PhoneNumbers?PageSize=1000"), 'reading a messaging service');
        $inService = array_merge($inService, array_column($members['phone_numbers'] ?? [], 'phone_number'));
    }
    foreach (TW_ROLES as $role => $key) {
        $number = $env[$key];
        if (!empty($state['numbers'][$role])) {
            if ($state['numbers'][$role]['number'] !== $number) {
                tw_fail("$key changed since the last provision: run teardown first");
            }
            $found[$role] = $state['numbers'][$role];
            continue;
        }
        $n = tw_find_number($number);
        if (!$n || $n['phone_number'] !== $number) {
            tw_fail("$key={$number} is not a number on this Twilio account (write it as +1 and ten digits)");
        }
        if (in_array($number, $inService, true)) {
            tw_fail("$number belongs to a messaging service, which would go on answering its texts. Pick another number.");
        }
        if (strpos((string) $n['voice_url'], 'twimlets.com/echo') !== false) {
            tw_fail("$number still has a test's instructions on it, so how it was before is not known here. Put it right in Twilio's console first.");
        }
        $onTrunk = !empty($n['trunk_sid']);
        if ($onTrunk && $role !== 'a') {
            tw_fail("$number is connected to a SIP trunk, so it looks like a line in real use. Only caller A may be: "
                . 'they ring in and are never rung, so their calls can be left alone.');
        }
        $inUse = !$onTrunk && $role !== 'a'
            && (!empty($n['voice_application_sid']) || (!empty($n['voice_url']) && strpos($n['voice_url'], 'demo.twilio.com') === false));
        if ($inUse && ($env['OCB_REPOINT_OK'] ?? '') !== 'yes') {
            tw_fail("$number already answers calls (" . (parse_url((string) $n['voice_url'], PHP_URL_HOST) ?: 'an application') . ").\n"
                . 'The test would take its calls over until teardown. If that is fine, add OCB_REPOINT_OK=yes to dev/local/twilio.env.');
        }
        $found[$role] = ['sid' => $n['sid'], 'number' => $number, 'own' => true, 'before' => tw_number_settings($n)];
    }
    foreach ($callers as $number) {
        if ((tw_find_number($number)['phone_number'] ?? '') !== $number) {
            tw_fail(TW_MORE . " holds $number, which is not a number on this Twilio account (write it as +1 and ten digits)");
        }
    }
    foreach ($found as $role => $n) {
        echo "using your own number for $role: {$n['number']}" . ($role === 'a' ? ' (only its texts are changed)' : '') . "\n";
    }
    foreach ($callers as $role => $number) {
        echo "caller $role rings in from your own number $number (nothing on it is changed)\n";
    }
    return tw_state(['numbers' => $found, 'callers' => $callers]);
}

function tw_provision()
{
    $env = tw_env();
    $state = tw_state();
    $account = tw_must(tw('GET', '.json'), 'reading the account');
    echo 'account: ' . ($account['friendly_name'] ?? '?') . ' (' . ($account['status'] ?? '?') . ")\n";

    if (tw_borrowing()) {
        $state = tw_borrow($state);
    }
    foreach (TW_ROLES as $role => $key) {
        if (!empty($state['numbers'][$role])) {
            continue;
        }
        $country = $env['OCB_RENT_COUNTRY'] ?? 'CA';
        $query = ['SmsEnabled' => 'true', 'VoiceEnabled' => 'true', 'PageSize' => 20];
        if (!empty($env['OCB_RENT_AREA_CODE'])) {
            $query['AreaCode'] = $env['OCB_RENT_AREA_CODE'];
        }
        $found = tw_must(tw('GET', '/AvailablePhoneNumbers/' . rawurlencode($country) . '/Local.json?' . http_build_query($query)), 'finding a number');
        $pick = null;
        foreach ($found['available_phone_numbers'] ?? [] as $offer) {
            if (in_array($offer['address_requirements'] ?? 'none', ['none', ''], true)) {
                $pick = $offer['phone_number'];
                break;
            }
        }
        if ($pick === null) {
            tw_fail("no $country number with calls and texts on offer that needs no address on file");
        }
        $bought = tw_must(tw('POST', '/IncomingPhoneNumbers.json', ['PhoneNumber' => $pick, 'FriendlyName' => 'ocb-test-' . $role]), 'renting a number');
        // Saved straight away, so a number that costs money is never forgotten if a later step fails.
        $state['numbers'][$role] = ['sid' => $bought['sid'], 'number' => $bought['phone_number'], 'own' => false];
        $state = tw_state($state);
        echo "rented $role: " . $bought['phone_number'] . "\n";
    }

    if (empty($state['credlist'])) {
        $list = tw_must(tw('POST', '/SIP/CredentialLists.json', ['FriendlyName' => 'ocb-test']), 'making the SIP credential list');
        $state = tw_state(['credlist' => $list['sid']]);
    }
    if (empty($state['sip_password'])) {
        // Twilio wants 12 characters or more, with upper and lower case and a digit.
        $password = 'Oc' . bin2hex(random_bytes(12)) . 'B7';
        tw_must(tw('POST', '/SIP/CredentialLists/' . $state['credlist'] . '/Credentials.json', ['Username' => 'ocbpbx', 'Password' => $password]),
            'making the SIP sign-in');
        $state = tw_state(['sip_user' => 'ocbpbx', 'sip_password' => $password]);
    }
    $biz = $state['numbers']['biz']['number'];
    if (empty($state['domain'])) {
        // A dry run uses a name that leads nowhere, so the test system never knocks on Twilio's door.
        $name = tw_fake() !== '' ? 'ocbtest-dryrun.sip.invalid' : 'ocbtest-' . bin2hex(random_bytes(4)) . '.sip.twilio.com';
        // Whatever the test system dials through the domain, this rings caller B. It counts as answered when B answers.
        $domain = tw_must(tw('POST', '/SIP/Domains.json', ['DomainName' => $name, 'FriendlyName' => 'ocb-test', 'SipRegistration' => 'true',
            'VoiceMethod' => 'GET', 'VoiceUrl' => tw_echo('<Response><Dial answerOnBridge="true" timeout="40" callerId="' . $biz . '"><Number>'
                . $state['numbers']['b']['number'] . '</Number></Dial></Response>')]), 'making the SIP domain');
        $state = tw_state(['domain' => $domain['sid'], 'domain_name' => $name]);
    }
    foreach (['Registrations' => 'signing in', 'Calls' => 'calling out'] as $kind => $what) {
        if (empty($state['domain_' . $kind])) {
            tw_must(tw('POST', '/SIP/Domains/' . $state['domain'] . "/Auth/$kind/CredentialListMappings.json",
                ['CredentialListSid' => $state['credlist']]), "allowing $what");
            $state = tw_state(['domain_' . $kind => true]);
        }
    }

    // Calls to the business line ring the test system; calls to caller B's number are answered by TwiML.
    // An application set on a number would win over its address, so it is cleared; a fallback could ring
    // a real phone, so it is too. So is whatever answers its texts: an automatic reply would look like
    // the caller texting back. Caller A only rings in, so what their number does with calls is left alone.
    $quiet = ['SmsUrl' => '', 'SmsFallbackUrl' => '', 'SmsApplicationSid' => ''];
    $voice = ['VoiceApplicationSid' => '', 'VoiceFallbackUrl' => '', 'VoiceMethod' => 'GET'];
    tw_change_number('biz', ['VoiceUrl' => tw_echo('<Response><Dial answerOnBridge="true"><Sip>sip:' . $state['sip_user'] . '@'
        . $state['domain_name'] . '</Sip></Dial></Response>')] + $voice + $quiet);
    tw_change_number('a', $quiet);
    tw_change_number('b', ['VoiceUrl' => tw_echo(tw_callee('accept'))] + $voice + $quiet);
    tw_configure_pbx($state);
    echo "done\n";
}

/** The module settings and profile fields the rig changes, so teardown can put them back. */
function tw_pbx_fields()
{
    return [['sms_provider', 'sms_from', 'twilio_account_sid', 'twilio_key_sid', 'twilio_secret', 'inbound_mode', 'poll_seconds'],
        ['public_number', 'cid', 'dial_context', 'dial_format', 'text_patterns', 'texts', 'say_place', 'say_first_after', 'say_every']];
}

function tw_store()
{
    return \FreePBX::Opencallback()->store();
}

/** The custom SIP, dialplan and hold music files, and what the rig writes into them. */
function tw_pbx_files(array $state)
{
    $d = $state['domain_name'];
    $tcp = (tw_env()['OCB_SIP_TRANSPORT'] ?? 'tcp') !== 'udp';
    $transport = $tcp ? 'ocbtw-tcp' : '0.0.0.0-udp';
    $param = $tcp ? '\;transport=tcp' : '';   // a bare semicolon starts a comment in Asterisk's files
    $sip = ($tcp ? "[ocbtw-tcp]\ntype=transport\nprotocol=tcp\nbind=0.0.0.0:5060\n\n" : '')
        . "[ocbtw-auth]\ntype=auth\nauth_type=userpass\nusername={$state['sip_user']}\npassword={$state['sip_password']}\n\n"
        // Calls in: the test system signs in to the SIP domain, and Twilio sends calls down that sign-in.
        . "[ocbtw-reg]\ntype=registration\ntransport=$transport\noutbound_auth=ocbtw-auth\nserver_uri=sip:$d$param\n"
        . "client_uri=sip:{$state['sip_user']}@$d$param\ncontact_user=ocbin\nretry_interval=30\nforbidden_retry_interval=120\n"
        . "expiration=600\nline=yes\nendpoint=ocbtw-in\n\n"
        . "[ocbtw-in]\ntype=endpoint\ntransport=$transport\ncontext=ocbtest-twilio-in\ndisallow=all\nallow=ulaw\n"
        . "direct_media=no\nrtp_symmetric=yes\nforce_rport=yes\nrewrite_contact=yes\ndtmf_mode=rfc4733\n\n"
        // Calls out: through the same domain and sign-in.
        . "[ocbtw-out]\ntype=aor\ncontact=sip:$d$param\n\n"
        . "[ocbtw-out]\ntype=endpoint\ntransport=$transport\ncontext=ocbtest-twilio-in\ndisallow=all\nallow=ulaw\naors=ocbtw-out\n"
        . "outbound_auth=ocbtw-auth\nfrom_domain=$d\ndirect_media=no\nrtp_symmetric=yes\nforce_rport=yes\nrewrite_contact=yes\ndtmf_mode=rfc4733\n";
    // Only the callers taking part get into the queue, and only caller B can be dialled: whatever goes
    // wrong in a test, nobody else is texted or called.
    $callers = $dial = '';
    $ringing = array_merge([$state['numbers']['a']['number'] ?? '', $state['numbers']['b']['number'] ?? ''], array_values($state['callers'] ?? []));
    foreach (array_filter($ringing) as $number) {
        $callers .= ($callers !== '' ? ' | ' : '') . '"${CALLERID(num):-10}" = "' . substr($number, -10) . '"';
    }
    if (!empty($state['numbers']['b']['number'])) {
        $dial = "exten => {$state['numbers']['b']['number']},1,NoOp(call back through Twilio to \${EXTEN} showing \${CALLERID(num)})\n"
            . " same => n,Set(GLOBAL(OCBT_RANG)=\${EXTEN}|\${CALLERID(num)}|\${CALLERID(name)})\n"
            . " same => n,Dial(PJSIP/\${EXTEN}@ocbtw-out,45)\n same => n,Hangup()\n";
    }
    $dialplan = "[ocbtest-twilio-in]\nexten => ocbin,1,NoOp(from Twilio: \${CALLERID(all)})\n"
        . " same => n,ExecIf(\$[\"\${OCBT_QUIET}\" = \"1\"]?Set(__VQ_MOH=ocbtest-quiet))\n"
        . " same => n,GotoIf(\$[" . ($callers ?: '0') . "]?ext-queues,400,1)\n same => n,Hangup(21)\n"
        . "exten => _[+0-9].,1,Goto(ocbin,1)\nexten => s,1,Goto(ocbin,1)\n\n"
        . "[ocbtest-twilio-out]\n{$dial}exten => _X.,1,Goto(+\${EXTEN},1)\nexten => i,1,Hangup(21)\n";
    // Hold "music" that is silence, for hearing what is said to a caller (OCBT_QUIET). It is really sent:
    // without any sound going out, a line from behind a router can go dead.
    $quiet = "[ocbtest-quiet]\nmode=playlist\nentry=/var/lib/asterisk/sounds/en/silence/10\n";
    return ['/etc/asterisk/pjsip_custom_post.conf' => $sip, '/etc/asterisk/extensions_custom.conf' => $dialplan,
        '/etc/asterisk/musiconhold_custom.conf' => $quiet];
}

/** Put the rig's block into a custom file (or take it out when $content is ''), leaving the rest of the file alone. */
function tw_write_block($file, $content)
{
    $begin = TW_MARK . " (begin)\n";
    $end = TW_MARK . " (end)\n";
    $now = preg_replace('/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s', '', (string) @file_get_contents($file));
    file_put_contents($file, rtrim($now) . "\n" . ($content !== '' ? $begin . $content . $end : ''));
}

/** Reload the test system and wait for it to come back; true when Asterisk answers again. */
function tw_restart_pbx()
{
    exec('fwconsole reload 2>&1; fwconsole restart 2>&1', $out);
    for ($i = 0; $i < 60; $i++) {
        if (strpos((string) shell_exec('asterisk -rx "core show version" 2>&1'), 'Asterisk') === 0) {
            exec('fwconsole opencallback restart 2>&1');
            sleep(3);   // the service takes a moment to say it is up
            return true;
        }
        sleep(1);
    }
    return false;
}

/** Write the test system's side: SIP sign-in, where calls go, and the module's text settings. */
function tw_configure_pbx(array $state)
{
    $store = tw_store();
    $env = tw_env();
    $biz = $state['numbers']['biz']['number'];
    list($settingKeys, $profileKeys) = tw_pbx_fields();
    $profile = $store->profiles()[0];
    if (empty($state['pbx_before'])) {
        $before = ['settings' => [], 'profile' => array_intersect_key($profile, array_flip($profileKeys))];
        foreach ($settingKeys as $k) {
            $before['settings'][$k] = $store->setting($k, '');
        }
        $state = tw_state(['pbx_before' => $before]);
    }
    foreach (tw_pbx_files($state) as $file => $content) {
        tw_write_block($file, $content);
    }
    if (tw_fake() === '') {
        list($user, $secret) = tw_login();
        foreach (['sms_provider' => 'twilio', 'sms_from' => $biz, 'twilio_account_sid' => $env['TWILIO_ACCOUNT_SID'],
            'twilio_key_sid' => $user === $env['TWILIO_ACCOUNT_SID'] ? '' : $user, 'twilio_secret' => $secret,
            'inbound_mode' => 'poll', 'poll_seconds' => '3'] as $k => $v) {
            $store->setSetting($k, $v);
        }
    }
    $store->saveProfile($profile['id'], $profile['name'], ['public_number' => $biz, 'cid' => 'Callback Test <' . $biz . '>',
        'dial_context' => 'ocbtest-twilio-out', 'dial_format' => 'e164',
        'text_patterns' => $state['numbers']['a']['number'] . "\n" . $state['numbers']['b']['number']] + $profile);
    echo "restarting the test system...\n";
    if (!tw_restart_pbx()) {
        tw_fail('the test system did not come back after the restart: look at /var/log/asterisk/full');
    }
    echo tw_registered(tw_fake() !== '' ? 0 : 45) ? "the test system is signed in to Twilio\n"
        : "the test system is NOT signed in to Twilio yet: see  asterisk -rx 'pjsip show registrations'\n";
}

/** Is the sign-in to the SIP domain up? Waits up to $seconds for it. */
function tw_registered($seconds = 0)
{
    $until = time() + $seconds;
    do {
        if (preg_match('/ocbtw-reg\S*\s+\S+\s+Registered/', (string) shell_exec('asterisk -rx "pjsip show registrations" 2>&1'))) {
            return true;
        }
        sleep(1);
    } while (time() < $until);
    return false;
}

/** Take the rig's files out of the test system and put the module's settings back as they were. */
function tw_restore_pbx(array $state)
{
    foreach (array_keys(tw_pbx_files(['domain_name' => '', 'sip_user' => '', 'sip_password' => ''] + $state)) as $file) {
        tw_write_block($file, '');
    }
    if (!empty($state['pbx_before'])) {
        $store = tw_store();
        foreach ($state['pbx_before']['settings'] as $k => $v) {
            $store->setSetting($k, $v);
        }
        $profile = $store->profiles()[0];
        $store->saveProfile($profile['id'], $profile['name'], $state['pbx_before']['profile'] + $profile);
    }
    echo "restarting the test system...\n";
    echo tw_restart_pbx() ? "the test system is back as it was\n" : "the test system did not come back: look at /var/log/asterisk/full\n";
}

/** End calls between the numbers taking part that a stopped run left behind. */
function tw_end_calls(array $state)
{
    $numbers = array_column($state['numbers'] ?? [], 'number');
    $line = $state['numbers']['biz']['number'] ?? '';
    foreach (['queued', 'ringing', 'in-progress'] as $status) {
        foreach (tw('GET', '/Calls.json?' . http_build_query(['Status' => $status, 'PageSize' => 100]))[1]['calls'] ?? [] as $c) {
            if ((in_array($c['from'], $numbers, true) && in_array($c['to'], $numbers, true))
                || (in_array($c['from'], $state['callers'] ?? [], true) && $c['to'] === $line)) {
                $GLOBALS['tw_calls'][] = $c['sid'];
                tw('POST', '/Calls/' . $c['sid'] . '.json', ['Status' => 'completed'], true);
            }
        }
    }
}

function tw_teardown()
{
    $state = tw_state();
    if (!$state) {
        echo "nothing to take down\n";
        return;
    }
    // Nothing may still be calling or texting while the numbers go back to their usual jobs.
    exec('fwconsole opencallback stop 2>&1');
    rig_cli('channel request hangup all');
    tw_end_calls($state);
    if (!empty($state['stopped'])) {
        // A STOP test was cut short: without this, the number would stay opted out of the business line's texts.
        list($code) = tw('POST', '/Messages.json', ['From' => $state['stopped'], 'To' => $state['numbers']['biz']['number'], 'Body' => 'START'], true);
        echo "texted START for {$state['stopped']}, after an unfinished STOP test: HTTP $code\n";
    }
    $left = [];
    if (!empty($state['recorded'])) {
        $kept = tw_drop_recordings();
        echo 'recordings of test calls: ' . ($kept ? 'NOT all deleted' : 'deleted') . "\n";
        if ($kept) {
            $left['recorded'] = $kept;
        }
    }
    $gone = function ($code) {
        return ($code >= 200 && $code < 300) || $code === 404;
    };
    foreach ($state['numbers'] ?? [] as $role => $n) {
        if (!empty($n['own'])) {
            $differs = tw_put_back($n);
            echo "your number $role {$n['number']}: " . ($differs ? 'NOT as before, ' . implode(', ', array_keys($differs)) . ' differ'
                : 'settings are exactly as before') . "\n";
            if ($differs) {
                $left['numbers'][$role] = $n;
            }
            continue;
        }
        list($code) = tw('DELETE', '/IncomingPhoneNumbers/' . $n['sid'] . '.json');
        echo "released $role {$n['number']}: HTTP $code\n";
        if (!$gone($code)) {
            $left['numbers'][$role] = $n;
        }
    }
    foreach ([['domain', 'SIP domain'], ['credlist', 'credential list']] as list($key, $label)) {
        if (empty($state[$key])) {
            continue;
        }
        list($code) = tw('DELETE', ($key === 'domain' ? '/SIP/Domains/' : '/SIP/CredentialLists/') . $state[$key] . '.json');
        echo "$label: HTTP $code\n";
        if (!$gone($code)) {
            $left[$key] = $state[$key];
        }
    }
    tw_restore_pbx($state);
    @unlink(tw_state_file());
    if ($left) {
        // Keep what could not be removed on record, so running teardown again tries it again.
        tw_state($left);
        tw_fail("NOT everything was removed (see above). It is still on the Twilio account; run teardown again, or remove it in Twilio's console:\n"
            . json_encode($left, JSON_PRETTY_PRINT));
    }
    foreach (['Domains' => 'domains', 'CredentialLists' => 'credential_lists'] as $path => $key) {
        // One made by a request whose answer was lost would not be on record here.
        foreach (tw('GET', "/SIP/$path.json?PageSize=100")[1][$key] ?? [] as $thing) {
            if (($thing['friendly_name'] ?? '') === 'ocb-test') {
                echo "note: Twilio still has another \"ocb-test\" under SIP > $path ({$thing['sid']}); remove it in Twilio's console\n";
            }
        }
    }
    echo "everything this rig made is gone\n";
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    switch ($argv[1] ?? '') {
        case 'check':
            $a = tw_must(tw('GET', '.json'), 'reading the account');
            echo 'sign-in works: ' . ($a['friendly_name'] ?? '?') . ' (' . ($a['status'] ?? '?') . ")\n";
            break;
        case 'provision':
            tw_lock();
            tw_provision();
            break;
        case 'status':
            $s = tw_state();
            unset($s['sip_password'], $s['pbx_before']);
            echo json_encode($s, JSON_PRETTY_PRINT) . "\n";
            if ($s) {
                echo tw_registered() ? "signed in to Twilio: yes\n" : "signed in to Twilio: no\n";
            }
            break;
        case 'teardown':
            tw_lock();
            tw_teardown();
            break;
        default:
            echo "php rig.php check | provision | status | teardown\n";
    }
}
