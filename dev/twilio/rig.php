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
 * What the rig made is remembered in dev/local/twilio-state.json. Git ignores that whole folder.
 *
 * How the test system is reached without a public address: it registers with a Twilio SIP domain
 * (calls in arrive over that registration) and dials out through a Twilio SIP trunk with a password.
 * The numbers' call instructions are plain TwiML served by Twilio's "echo" twimlet.
 *
 * Dry run: with OCB_TWILIO_API=http://127.0.0.1:8099 in the environment (see fake.php) nothing is
 * rented, no sign-in is needed, and the test system keeps its practice text provider.
 */
require_once __DIR__ . '/../pbx/rig.php';   // starts FreePBX and brings the test system's helpers

const TW_LOCAL = __DIR__ . '/../local';
const TW_ROLES = ['biz' => 'OCB_NUMBER_BIZ', 'a' => 'OCB_NUMBER_A', 'b' => 'OCB_NUMBER_B'];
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
            // A dry run never takes numbers from the private file: it must not touch real ones.
            foreach (TW_ROLES as $key) {
                unset($env[$key]);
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

/** @return array [HTTP status, decoded answer] */
function tw_request($method, $url, ?array $fields = null)
{
    if (tw_fake() !== '') {
        $url = str_replace(['https://api.twilio.com', 'https://trunking.twilio.com'], [tw_fake() . '/api', tw_fake() . '/trunking'], $url);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERPWD => implode(':', tw_login())]);
    if ($fields !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string) $body, true);
    return [$code, is_array($json) ? $json : []];
}

function tw($method, $path, ?array $fields = null)
{
    return tw_request($method, 'https://api.twilio.com/2010-04-01/Accounts/' . tw_env()['TWILIO_ACCOUNT_SID'] . $path, $fields);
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
    return TW_LOCAL . (tw_fake() !== '' ? '/twilio-state.dryrun.json' : '/twilio-state.json');
}

function tw_state(?array $set = null)
{
    $file = tw_state_file();
    $state = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    if ($set !== null) {
        $state = $set + $state;
        @mkdir(TW_LOCAL, 0700, true);
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT));
        chmod($file, 0600);
    }
    return $state;
}

/** The number playing a part (biz, a or b), as +1... */
function tw_number($role)
{
    $state = tw_state();
    if (empty($state['numbers'][$role]['number'])) {
        tw_fail("no number for \"$role\" yet: run  php rig.php provision  first");
    }
    return $state['numbers'][$role]['number'];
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
    switch ($how) {
        case 'busy':
            return '<Response><Reject reason="busy"/></Response>';
        case 'silent':
            return '<Response>' . tw_pause(120) . '</Response>';
        case 'decline':
            return '<Response>' . tw_pause(6) . '<Play digits="2"/>' . tw_pause(20) . '</Response>';
        default:
            return '<Response>' . tw_pause(6) . '<Play digits="1"/>' . tw_pause(180) . '</Response>';
    }
}

/** Find one of the account's numbers. */
function tw_find_number($number)
{
    $found = tw_must(tw('GET', '/IncomingPhoneNumbers.json?' . http_build_query(['PhoneNumber' => $number])), "looking up $number");
    return $found['incoming_phone_numbers'][0] ?? null;
}

function tw_provision()
{
    $env = tw_env();
    $state = tw_state();
    $account = tw_must(tw('GET', '.json'), 'reading the account');
    echo 'account: ' . ($account['friendly_name'] ?? '?') . ' (' . ($account['status'] ?? '?') . ")\n";

    foreach (TW_ROLES as $role => $key) {
        if (!empty($state['numbers'][$role])) {
            continue;
        }
        if (!empty($env[$key])) {
            // A number the account already has: borrowed for the test and put back afterwards.
            $n = tw_find_number($env[$key]);
            if (!$n) {
                tw_fail("$key={$env[$key]} is not a number on this Twilio account (write it as +1 and ten digits)");
            }
            if (!empty($n['trunk_sid'])) {
                tw_fail("{$env[$key]} is connected to a SIP trunk, so it looks like a line in real use. Pick another number.");
            }
            $inUse = !empty($n['voice_application_sid']) || (!empty($n['voice_url']) && strpos($n['voice_url'], 'demo.twilio.com') === false);
            if ($inUse && ($env['OCB_REPOINT_OK'] ?? '') !== 'yes') {
                tw_fail("{$env[$key]} already answers calls (" . ($n['voice_url'] ?: $n['voice_application_sid']) . ").\n"
                    . 'The test would take its calls over until teardown. If that is fine, add OCB_REPOINT_OK=yes to dev/local/twilio.env.');
            }
            if (!empty($n['sms_url']) || !empty($n['sms_application_sid'])) {
                echo "note: texts to {$env[$key]} also go to " . ($n['sms_url'] ?: $n['sms_application_sid']) . ", which will see the test's replies too\n";
            }
            $state['numbers'][$role] = ['sid' => $n['sid'], 'number' => $n['phone_number'], 'own' => true, 'before' => [
                'VoiceUrl' => (string) ($n['voice_url'] ?? ''), 'VoiceMethod' => (string) ($n['voice_method'] ?? 'POST'),
                'VoiceApplicationSid' => (string) ($n['voice_application_sid'] ?? '')]];
            $state = tw_state($state);
            echo "using your own number for $role: {$n['phone_number']}\n";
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
    if (empty($state['domain'])) {
        // A dry run uses a name that leads nowhere, so the test system never knocks on Twilio's door.
        $name = tw_fake() !== '' ? 'ocbtest-dryrun.sip.invalid' : 'ocbtest-' . bin2hex(random_bytes(4)) . '.sip.twilio.com';
        $domain = tw_must(tw('POST', '/SIP/Domains.json', ['DomainName' => $name, 'FriendlyName' => 'ocb-test', 'SipRegistration' => 'true']),
            'making the SIP domain');
        $state = tw_state(['domain' => $domain['sid'], 'domain_name' => $name]);
    }
    if (empty($state['domain_mapped'])) {
        tw_must(tw('POST', '/SIP/Domains/' . $state['domain'] . '/Auth/Registrations/CredentialListMappings.json',
            ['CredentialListSid' => $state['credlist']]), 'allowing registrations');
        $state = tw_state(['domain_mapped' => true]);
    }
    if (empty($state['trunk'])) {
        $name = tw_fake() !== '' ? 'ocbtest-dryrun.pstn.invalid' : 'ocbtest-' . bin2hex(random_bytes(4)) . '.pstn.twilio.com';
        $trunk = tw_must(tw_request('POST', 'https://trunking.twilio.com/v1/Trunks', ['FriendlyName' => 'ocb-test', 'DomainName' => $name]),
            'making the SIP trunk');
        $state = tw_state(['trunk' => $trunk['sid'], 'trunk_name' => $name]);
    }
    if (empty($state['trunk_mapped'])) {
        tw_must(tw_request('POST', 'https://trunking.twilio.com/v1/Trunks/' . $state['trunk'] . '/CredentialLists',
            ['CredentialListSid' => $state['credlist']]), 'giving the trunk its sign-in');
        $state = tw_state(['trunk_mapped' => true]);
    }

    // Calls to the business line ring the test system; calls to a caller's number are answered by TwiML.
    tw_must(tw('POST', '/IncomingPhoneNumbers/' . $state['numbers']['biz']['sid'] . '.json', ['VoiceMethod' => 'GET', 'VoiceUrl' =>
        tw_echo('<Response><Dial><Sip>sip:' . $state['sip_user'] . '@' . $state['domain_name'] . '</Sip></Dial></Response>')]),
        'pointing the business line at the test system');
    foreach (['a', 'b'] as $role) {
        tw_must(tw('POST', '/IncomingPhoneNumbers/' . $state['numbers'][$role]['sid'] . '.json', ['VoiceMethod' => 'GET',
            'VoiceUrl' => tw_echo(tw_callee('accept'))]), "setting up caller $role");
    }
    tw_configure_pbx($state);
    echo "done\n";
}

/** The module settings and profile fields the rig changes, so teardown can put them back. */
function tw_pbx_fields()
{
    return [['sms_provider', 'sms_from', 'twilio_account_sid', 'twilio_key_sid', 'twilio_secret', 'inbound_mode', 'poll_seconds'],
        ['public_number', 'cid', 'dial_context', 'dial_format']];
}

function tw_store()
{
    return \FreePBX::Opencallback()->store();
}

/** The custom SIP and dialplan files, and what the rig writes into them. */
function tw_pbx_files(array $state)
{
    $d = $state['domain_name'];
    $t = $state['trunk_name'];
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
        // Calls out: through the SIP trunk, with the same sign-in.
        . "[ocbtw-out]\ntype=aor\ncontact=sip:$t$param\n\n"
        . "[ocbtw-out]\ntype=endpoint\ntransport=$transport\ncontext=ocbtest-twilio-in\ndisallow=all\nallow=ulaw\naors=ocbtw-out\n"
        . "outbound_auth=ocbtw-auth\nfrom_domain=$t\ndirect_media=no\nrtp_symmetric=yes\nforce_rport=yes\nrewrite_contact=yes\ndtmf_mode=rfc4733\n";
    $dialplan = "[ocbtest-twilio-in]\nexten => ocbin,1,NoOp(from Twilio: \${CALLERID(all)})\n same => n,Goto(ext-queues,400,1)\n"
        . "exten => _[+0-9].,1,Goto(ocbin,1)\nexten => s,1,Goto(ocbin,1)\n\n"
        . "[ocbtest-twilio-out]\nexten => _+X.,1,NoOp(call back through Twilio to \${EXTEN} showing \${CALLERID(num)})\n"
        . " same => n,Dial(PJSIP/\${EXTEN}@ocbtw-out,45)\n same => n,Hangup()\nexten => _X.,1,Goto(+\${EXTEN},1)\n";
    return ['/etc/asterisk/pjsip_custom_post.conf' => $sip, '/etc/asterisk/extensions_custom.conf' => $dialplan];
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
        'dial_context' => 'ocbtest-twilio-out', 'dial_format' => 'e164'] + $profile);
    echo "restarting the test system...\n";
    if (!tw_restart_pbx()) {
        tw_fail('the test system did not come back after the restart: look at /var/log/asterisk/full');
    }
    echo tw_registered(45) ? "the test system is signed in to Twilio\n"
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
    foreach (array_keys(tw_pbx_files(['domain_name' => '', 'trunk_name' => '', 'sip_user' => '', 'sip_password' => ''] + $state)) as $file) {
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

function tw_teardown()
{
    $state = tw_state();
    if (!$state) {
        echo "nothing to take down\n";
        return;
    }
    $left = [];
    $gone = function ($code) {
        return ($code >= 200 && $code < 300) || $code === 404;
    };
    foreach ($state['numbers'] ?? [] as $role => $n) {
        if (!empty($n['own'])) {
            list($code) = tw('POST', '/IncomingPhoneNumbers/' . $n['sid'] . '.json', $n['before']);
            echo "your number $role {$n['number']} answers calls as before: HTTP $code\n";
        } else {
            list($code) = tw('DELETE', '/IncomingPhoneNumbers/' . $n['sid'] . '.json');
            echo "released $role {$n['number']}: HTTP $code\n";
        }
        if (!$gone($code)) {
            $left['numbers'][$role] = $n;
        }
    }
    foreach ([['trunk', 'trunk'], ['domain', 'SIP domain'], ['credlist', 'credential list']] as list($key, $label)) {
        if (empty($state[$key])) {
            continue;
        }
        list($code) = $key === 'trunk' ? tw_request('DELETE', 'https://trunking.twilio.com/v1/Trunks/' . $state[$key])
            : tw('DELETE', ($key === 'domain' ? '/SIP/Domains/' : '/SIP/CredentialLists/') . $state[$key] . '.json');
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
    echo "everything this rig made is gone\n";
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    switch ($argv[1] ?? '') {
        case 'check':
            $a = tw_must(tw('GET', '.json'), 'reading the account');
            echo 'sign-in works: ' . ($a['friendly_name'] ?? '?') . ' (' . ($a['status'] ?? '?') . ")\n";
            break;
        case 'provision':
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
            tw_teardown();
            break;
        default:
            echo "php rig.php check | provision | status | teardown\n";
    }
}
