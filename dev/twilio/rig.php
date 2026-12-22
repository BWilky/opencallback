<?php
/**
 * Real-phone test rig: rents Twilio numbers and connects the test phone system (dev/pbx) to them,
 * so calls and texts go over the real phone network.
 *
 * NOT RUN YET (written 2026-12-22, before the Twilio sign-in was available). Expect to adjust it.
 *
 *   php rig.php check        is the sign-in good?
 *   php rig.php provision    rent three numbers (business line, caller A, caller B), make the SIP
 *                            sign-in, point the numbers at the test system, configure it
 *   php rig.php status       what is rented and set up
 *   php rig.php teardown     release the numbers and delete everything this made
 *
 * Sign-in: dev/local/twilio.env with TWILIO_ACCOUNT_SID, TWILIO_API_KEY_SID, TWILIO_API_KEY_SECRET.
 * What it made is remembered in dev/local/twilio-state.json. Both are ignored by Git.
 *
 * How the test system is reached without a public address: it registers with a Twilio SIP domain
 * (calls in arrive over that registration) and dials out through a Twilio SIP trunk with a password.
 * The numbers' call instructions are plain TwiML served by Twilio's "echo" twimlet.
 */
const TW_LOCAL = __DIR__ . '/../local';

function tw_env()
{
    static $env = null;
    if ($env === null) {
        $env = [];
        foreach (@file(TW_LOCAL . '/twilio.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z_]+)\s*=\s*(.*)$/', $line, $m)) {
                $env[$m[1]] = trim($m[2], "\"' ");
            }
        }
        foreach (['TWILIO_ACCOUNT_SID', 'TWILIO_API_KEY_SID', 'TWILIO_API_KEY_SECRET'] as $key) {
            if (empty($env[$key])) {
                fwrite(STDERR, "dev/local/twilio.env is missing $key\n");
                exit(1);
            }
        }
    }
    return $env;
}

/** @return array [HTTP status, decoded answer] */
function tw_request($method, $url, array $fields = null)
{
    $env = tw_env();
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERPWD => $env['TWILIO_API_KEY_SID'] . ':' . $env['TWILIO_API_KEY_SECRET']]);
    if ($fields !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string) $body, true);
    return [$code, is_array($json) ? $json : []];
}

function tw($method, $path, array $fields = null)
{
    return tw_request($method, 'https://api.twilio.com/2010-04-01/Accounts/' . tw_env()['TWILIO_ACCOUNT_SID'] . $path, $fields);
}

function tw_must(array $result, $what)
{
    list($code, $json) = $result;
    if ($code < 200 || $code >= 300) {
        fwrite(STDERR, "$what failed: HTTP $code " . ($json['message'] ?? '') . "\n");
        exit(1);
    }
    return $json;
}

function tw_state(array $set = null)
{
    $file = TW_LOCAL . '/twilio-state.json';
    $state = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    if ($set !== null) {
        $state = $set + $state;
        @mkdir(TW_LOCAL, 0700, true);
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT));
        chmod($file, 0600);
    }
    return $state;
}

/** The address of Twilio's echo twimlet answering with this TwiML. */
function tw_echo($twiml)
{
    return 'https://twimlets.com/echo?Twiml=' . rawurlencode($twiml);
}

/** What a caller's own number does when it is rung: wait, press keys, stay on the line. */
function tw_callee($keys = '1', $wait = 6, $stay = 90)
{
    return tw_echo('<Response><Pause length="' . (int) $wait . '"/>' . ($keys !== '' ? '<Play digits="' . $keys . '"/>' : '')
        . '<Pause length="' . (int) $stay . '"/></Response>');
}

function tw_provision()
{
    $state = tw_state();
    $account = tw_must(tw('GET', '.json'), 'reading the account');
    echo 'account: ' . ($account['friendly_name'] ?? '?') . ' (' . ($account['status'] ?? '?') . ")\n";

    foreach (['biz', 'a', 'b'] as $role) {
        if (!empty($state['numbers'][$role])) {
            continue;
        }
        $found = tw_must(tw('GET', '/AvailablePhoneNumbers/CA/Local.json?SmsEnabled=true&VoiceEnabled=true&PageSize=5'), 'finding a number');
        if (empty($found['available_phone_numbers'])) {
            fwrite(STDERR, "no Canadian numbers with voice and texts on offer\n");
            exit(1);
        }
        $bought = tw_must(tw('POST', '/IncomingPhoneNumbers.json', ['PhoneNumber' => $found['available_phone_numbers'][0]['phone_number'],
            'FriendlyName' => 'ocb-test-' . $role]), 'renting a number');
        $state['numbers'][$role] = ['sid' => $bought['sid'], 'number' => $bought['phone_number']];
        $state = tw_state($state);
        echo "rented $role: " . $bought['phone_number'] . "\n";
    }

    if (empty($state['credlist'])) {
        $list = tw_must(tw('POST', '/SIP/CredentialLists.json', ['FriendlyName' => 'ocb-test']), 'making the SIP credential list');
        $password = 'Oc' . bin2hex(random_bytes(12)) . 'B7';
        tw_must(tw('POST', '/SIP/CredentialLists/' . $list['sid'] . '/Credentials.json', ['Username' => 'ocbpbx', 'Password' => $password]),
            'making the SIP sign-in');
        $state = tw_state(['credlist' => $list['sid'], 'sip_user' => 'ocbpbx', 'sip_password' => $password]);
    }
    if (empty($state['domain'])) {
        $name = 'ocbtest-' . bin2hex(random_bytes(4)) . '.sip.twilio.com';
        $domain = tw_must(tw('POST', '/SIP/Domains.json', ['DomainName' => $name, 'FriendlyName' => 'ocb-test', 'SipRegistration' => 'true']),
            'making the SIP domain');
        tw_must(tw('POST', '/SIP/Domains/' . $domain['sid'] . '/Auth/Registrations/CredentialListMappings.json',
            ['CredentialListSid' => $state['credlist']]), 'allowing registrations');
        $state = tw_state(['domain' => $domain['sid'], 'domain_name' => $name]);
    }
    if (empty($state['trunk'])) {
        $name = 'ocbtest-' . bin2hex(random_bytes(4)) . '.pstn.twilio.com';
        $trunk = tw_must(tw_request('POST', 'https://trunking.twilio.com/v1/Trunks', ['FriendlyName' => 'ocb-test', 'DomainName' => $name]),
            'making the SIP trunk');
        tw_must(tw_request('POST', 'https://trunking.twilio.com/v1/Trunks/' . $trunk['sid'] . '/CredentialLists',
            ['CredentialListSid' => $state['credlist']]), 'giving the trunk its sign-in');
        $state = tw_state(['trunk' => $trunk['sid'], 'trunk_name' => $name]);
    }

    tw_must(tw('POST', '/IncomingPhoneNumbers/' . $state['numbers']['biz']['sid'] . '.json', ['VoiceMethod' => 'GET', 'VoiceUrl' =>
        tw_echo('<Response><Dial><Sip>sip:ocbin@' . $state['domain_name'] . '</Sip></Dial></Response>')]), 'pointing the business line at the test system');
    foreach (['a', 'b'] as $role) {
        tw_must(tw('POST', '/IncomingPhoneNumbers/' . $state['numbers'][$role]['sid'] . '.json', ['VoiceMethod' => 'GET', 'VoiceUrl' => tw_callee()]),
            "setting up caller $role");
    }
    tw_configure_pbx($state);
    echo "done\n";
}

/** Write the test system's side: SIP sign-in, where calls go, and the module's text settings. */
function tw_configure_pbx(array $state)
{
    $d = $state['domain_name'];
    $t = $state['trunk_name'];
    $files = [
        'pjsip.registration_custom.conf' => "[ocbtw-reg]\ntype=registration\ntransport=0.0.0.0-udp\noutbound_auth=ocbtw-auth\nserver_uri=sip:$d\n"
            . "client_uri=sip:{$state['sip_user']}@$d\ncontact_user=ocbin\nretry_interval=30\nexpiration=300\nline=yes\nendpoint=ocbtw-in\n",
        'pjsip.auth_custom.conf' => "[ocbtw-auth]\ntype=auth\nauth_type=userpass\nusername={$state['sip_user']}\npassword={$state['sip_password']}\n",
        'pjsip.aor_custom.conf' => "[ocbtw-in]\ntype=aor\ncontact=sip:$d\nqualify_frequency=20\n\n[ocbtw-out]\ntype=aor\ncontact=sip:$t\n",
        'pjsip.endpoint_custom.conf' => "[ocbtw-in]\ntype=endpoint\ncontext=ocbtest-twilio-in\ndisallow=all\nallow=ulaw\naors=ocbtw-in\n"
            . "direct_media=no\nrtp_symmetric=yes\nforce_rport=yes\nrewrite_contact=yes\ndtmf_mode=rfc4733\n\n"
            . "[ocbtw-out]\ntype=endpoint\ncontext=ocbtest-twilio-in\ndisallow=all\nallow=ulaw\naors=ocbtw-out\noutbound_auth=ocbtw-auth\n"
            . "direct_media=no\nrtp_symmetric=yes\nforce_rport=yes\ndtmf_mode=rfc4733\nfrom_domain=$t\n",
    ];
    foreach ($files as $name => $content) {
        file_put_contents('/etc/asterisk/' . $name, "; written by opencallback dev/twilio/rig.php\n" . $content);
    }
    $custom = "; ---- Open Queue Callback Twilio rig ----\n[ocbtest-twilio-in]\nexten => ocbin,1,NoOp(from Twilio: \${CALLERID(all)})\n"
        . " same => n,Goto(ext-queues,400,1)\nexten => s,1,Goto(ocbin,1)\n\n[ocbtest-twilio-out]\n"
        . "exten => _+X.,1,Dial(PJSIP/\${EXTEN}@ocbtw-out,45)\nexten => _X.,1,Dial(PJSIP/+\${EXTEN}@ocbtw-out,45)\n; ---- end of Twilio rig ----\n";
    $file = '/etc/asterisk/extensions_custom.conf';
    $now = preg_replace('/; ---- Open Queue Callback Twilio rig ----.*; ---- end of Twilio rig ----\n?/s', '', (string) @file_get_contents($file));
    file_put_contents($file, rtrim($now) . "\n" . $custom);

    $bootstrap_settings['freepbx_auth'] = false;
    include '/etc/freepbx.conf';
    $store = \FreePBX::Opencallback()->store();
    $env = tw_env();
    foreach (['sms_provider' => 'twilio', 'sms_from' => $state['numbers']['biz']['number'], 'twilio_account_sid' => $env['TWILIO_ACCOUNT_SID'],
        'twilio_key_sid' => $env['TWILIO_API_KEY_SID'], 'twilio_secret' => $env['TWILIO_API_KEY_SECRET'], 'inbound_mode' => 'poll'] as $k => $v) {
        $store->setSetting($k, $v);
    }
    $p = $store->profiles()[0];
    $store->saveProfile($p['id'], $p['name'], ['public_number' => $state['numbers']['biz']['number'],
        'cid' => 'Callback Test <' . $state['numbers']['biz']['number'] . '>', 'dial_context' => 'ocbtest-twilio-out',
        'dial_format' => 'e164'] + $p);
    exec('fwconsole reload 2>&1; asterisk -rx "module reload res_pjsip.so" 2>&1; fwconsole opencallback restart 2>&1');
}

function tw_teardown()
{
    $state = tw_state();
    foreach ($state['numbers'] ?? [] as $role => $n) {
        list($code) = tw('DELETE', '/IncomingPhoneNumbers/' . $n['sid'] . '.json');
        echo "released $role {$n['number']}: HTTP $code\n";
    }
    if (!empty($state['trunk'])) {
        list($code) = tw_request('DELETE', 'https://trunking.twilio.com/v1/Trunks/' . $state['trunk']);
        echo "trunk: HTTP $code\n";
    }
    if (!empty($state['domain'])) {
        list($code) = tw('DELETE', '/SIP/Domains/' . $state['domain'] . '.json');
        echo "SIP domain: HTTP $code\n";
    }
    if (!empty($state['credlist'])) {
        list($code) = tw('DELETE', '/SIP/CredentialLists/' . $state['credlist'] . '.json');
        echo "credential list: HTTP $code\n";
    }
    @unlink(TW_LOCAL . '/twilio-state.json');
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
            unset($s['sip_password']);
            echo json_encode($s, JSON_PRETTY_PRINT) . "\n";
            break;
        case 'teardown':
            tw_teardown();
            break;
        default:
            echo "php rig.php check | provision | status | teardown\n";
    }
}
