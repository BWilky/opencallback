<?php
/**
 * A stand-in for Twilio's API, for dry runs of rig.php and real.php: nothing is rented, nothing is
 * sent, no sign-in is needed. It remembers what it was asked to make and answers as Twilio would,
 * as far as these scripts look. It checks the scripts' own steps, not Twilio's behaviour.
 *
 *   php -S 127.0.0.1:8099 dev/twilio/fake.php &
 *   OCB_TWILIO_API=http://127.0.0.1:8099 php dev/twilio/rig.php provision
 *   OCB_TWILIO_API=http://127.0.0.1:8099 php dev/twilio/real.php selftest
 *   OCB_TWILIO_API=http://127.0.0.1:8099 php dev/twilio/rig.php teardown
 *
 * GET /_made lists everything it still holds (empty after a clean teardown).
 * POST /_seed adds a number the account already has, to try borrowing: PhoneNumber and any settings.
 */
require_once __DIR__ . '/guard.php';
$file = sys_get_temp_dir() . '/ocb-fake-twilio.json';
$db = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
$db += ['numbers' => [], 'credlists' => [], 'credentials' => [], 'domains' => [], 'mappings' => [],
    'messages' => [], 'calls' => [], 'recordings' => [], 'seq' => 0];

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
parse_str((string) file_get_contents('php://input'), $post);

$answer = function ($code, array $body = []) use (&$db, $file) {
    file_put_contents($file, json_encode($db));
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    return true;
};
$sid = function ($prefix) use (&$db) {
    return $prefix . str_pad(dechex(++$db['seq']), 32, '0', STR_PAD_LEFT);
};
$now = function () {
    return gmdate('D, d M Y H:i:s') . ' +0000';
};
/** Make, read, change or remove one thing of a kind, the way Twilio's lists behave. */
$thing = function ($kind, $id, ?array $fields = null) use (&$db, $method, $answer) {
    if (!isset($db[$kind][$id])) {
        return $answer(404, ['code' => 20404, 'message' => 'not found']);
    }
    if ($method === 'DELETE') {
        unset($db[$kind][$id]);
        return $answer(204);
    }
    if ($method === 'POST' && $fields) {
        $db[$kind][$id] = $fields + $db[$kind][$id];
    }
    return $answer(200, $db[$kind][$id]);
};

if ($path === '/_made') {
    $left = array_filter(array_diff_key($db, ['seq' => 0, 'messages' => 0, 'calls' => 0]));
    return $answer(200, $left);
}
if ($path === '/_reset') {
    $db = ['seq' => 0];
    return $answer(200);
}
/** The number settings in a request, by the names Twilio shows them under. */
$settings = function () use ($post) {
    $out = [];
    foreach (TW_NUMBER_SETTINGS as $write => $read) {
        if (isset($post[$write])) {
            $out[$read] = $post[$write];
        }
    }
    return $out;
};
if ($path === '/_seed' && $method === 'POST') {
    $id = $sid('PN');
    $db['numbers'][$id] = ['sid' => $id, 'phone_number' => $post['PhoneNumber']] + $settings();
    return $answer(201, $db['numbers'][$id]);
}
if (empty($_SERVER['PHP_AUTH_USER'])) {
    return $answer(401, ['code' => 20003, 'message' => 'Authenticate']);
}

if (strpos($path, '/messaging/') === 0) {
    return $answer(200, ['services' => []]);
}
if (!preg_match('#^/api/2010-04-01/Accounts/(AC\w+)(\.json|/.*)$#', $path, $m)) {
    return $answer(404, ['code' => 20404, 'message' => 'the fake does not know ' . $path]);
}
$rest = $m[2];

if ($rest === '.json') {
    return $answer(200, ['sid' => $m[1], 'friendly_name' => 'Dry run (fake Twilio)', 'status' => 'active']);
}

// ---- Numbers ------------------------------------------------------------------------------
if (preg_match('#^/AvailablePhoneNumbers/([A-Z]{2})/Local\.json$#', $rest)) {
    $offers = [['phone_number' => '+16045550199', 'address_requirements' => 'any']];   // one the rig must skip
    for ($i = 150; $i < 160; $i++) {
        if (!in_array('+1604555' . sprintf('%04d', $i), array_column($db['numbers'], 'phone_number'), true)) {
            $offers[] = ['phone_number' => '+1604555' . sprintf('%04d', $i), 'address_requirements' => 'none'];
        }
    }
    return $answer(200, ['available_phone_numbers' => $offers]);
}
if ($rest === '/IncomingPhoneNumbers.json') {
    if ($method === 'GET') {
        $want = $query['PhoneNumber'] ?? '';
        return $answer(200, ['incoming_phone_numbers' => array_values(array_filter($db['numbers'], function ($n) use ($want) {
            return $want === '' || $n['phone_number'] === $want;
        }))]);
    }
    if (in_array($post['PhoneNumber'] ?? '', array_column($db['numbers'], 'phone_number'), true) || empty($post['PhoneNumber'])) {
        return $answer(400, ['code' => 21422, 'message' => 'PhoneNumber is not available']);
    }
    $id = $sid('PN');
    $db['numbers'][$id] = ['sid' => $id, 'phone_number' => $post['PhoneNumber'], 'friendly_name' => $post['FriendlyName'] ?? '',
        'voice_url' => '', 'voice_method' => 'POST', 'voice_application_sid' => '', 'trunk_sid' => null, 'sms_url' => '',
        'sms_application_sid' => ''];
    return $answer(201, $db['numbers'][$id]);
}
if (preg_match('#^/IncomingPhoneNumbers/(PN\w+)\.json$#', $rest, $x)) {
    $fields = $settings();
    return $thing('numbers', $x[1], $fields);
}

// ---- SIP sign-ins and domains -------------------------------------------------------------
if (preg_match('#^/SIP/(Domains|CredentialLists)\.json$#', $rest, $x) && $method === 'GET') {
    return $answer(200, $x[1] === 'Domains' ? ['domains' => array_values($db['domains'])] : ['credential_lists' => array_values($db['credlists'])]);
}
if ($rest === '/SIP/CredentialLists.json' && $method === 'POST') {
    $id = $sid('CL');
    $db['credlists'][$id] = ['sid' => $id, 'friendly_name' => $post['FriendlyName'] ?? ''];
    return $answer(201, $db['credlists'][$id]);
}
if (preg_match('#^/SIP/CredentialLists/(CL\w+)/Credentials\.json$#', $rest, $x) && $method === 'POST') {
    $p = (string) ($post['Password'] ?? '');
    if (!isset($db['credlists'][$x[1]]) || strlen($p) < 12 || !preg_match('/[a-z]/', $p) || !preg_match('/[A-Z]/', $p) || !preg_match('/\d/', $p)) {
        return $answer(400, ['code' => 21701, 'message' => 'no such list, or the password is too weak']);
    }
    $id = $sid('CR');
    $db['credentials'][$id] = ['sid' => $id, 'username' => $post['Username'] ?? '', 'credential_list_sid' => $x[1]];
    return $answer(201, $db['credentials'][$id]);
}
if (preg_match('#^/SIP/CredentialLists/(CL\w+)\.json$#', $rest, $x)) {
    if ($method === 'DELETE') {
        if (in_array($x[1], $db['mappings'], true)) {
            return $answer(400, ['code' => 21705, 'message' => 'the credential list is still in use']);
        }
        foreach ($db['credentials'] as $id => $c) {
            if ($c['credential_list_sid'] === $x[1]) {
                unset($db['credentials'][$id]);
            }
        }
    }
    return $thing('credlists', $x[1]);
}
if ($rest === '/SIP/Domains.json' && $method === 'POST') {
    $name = (string) ($post['DomainName'] ?? '');
    if (substr($name, -8) !== '.invalid' && substr($name, -15) !== '.sip.twilio.com') {
        return $answer(400, ['code' => 21245, 'message' => 'DomainName must end with sip.twilio.com']);
    }
    $id = $sid('SD');
    $db['domains'][$id] = ['sid' => $id, 'domain_name' => $name, 'friendly_name' => $post['FriendlyName'] ?? '', 'sip_registration' => ($post['SipRegistration'] ?? '') === 'true'];
    return $answer(201, $db['domains'][$id]);
}
if (preg_match('#^/SIP/Domains/(SD\w+)/Auth/(Registrations|Calls)/CredentialListMappings\.json$#', $rest, $x) && $method === 'POST') {
    if (!isset($db['domains'][$x[1]], $db['credlists'][$post['CredentialListSid'] ?? ''])) {
        return $answer(404, ['code' => 20404, 'message' => 'no such domain or credential list']);
    }
    $db['mappings'][$x[1] . $x[2]] = $post['CredentialListSid'];
    return $answer(201, ['sid' => $post['CredentialListSid']]);
}
if (preg_match('#^/SIP/Domains/(SD\w+)\.json$#', $rest, $x)) {
    if ($method === 'DELETE') {
        unset($db['mappings'][$x[1] . 'Registrations'], $db['mappings'][$x[1] . 'Calls']);
    }
    return $thing('domains', $x[1]);
}

// ---- Texts --------------------------------------------------------------------------------
if ($rest === '/Messages.json') {
    if ($method === 'POST') {
        $out = ['sid' => $sid('SM'), 'from' => $post['From'] ?? '', 'to' => $post['To'] ?? '', 'body' => $post['Body'] ?? '',
            'direction' => 'outbound-api', 'status' => 'delivered', 'date_sent' => $now(), 'date_created' => $now()];
        $db['messages'][] = $out;
        // The other end is one of the account's numbers too, so it shows up there as a text that came in.
        $db['messages'][] = ['sid' => $sid('SM'), 'direction' => 'inbound', 'status' => 'received'] + $out;
        return $answer(201, $out);
    }
    return $answer(200, ['messages' => array_values(array_reverse(array_filter($db['messages'], function ($m) use ($query) {
        return (empty($query['To']) || $m['to'] === $query['To']) && (empty($query['From']) || $m['from'] === $query['From']);
    })))]);
}

// ---- Calls --------------------------------------------------------------------------------
if ($rest === '/Calls.json') {
    if ($method === 'POST') {
        if (empty($post['Twiml']) && empty($post['Url'])) {
            return $answer(400, ['code' => 21205, 'message' => 'Url or Twiml is needed']);
        }
        $id = $sid('CA');
        $db['calls'][$id] = ['sid' => $id, 'from' => $post['From'] ?? '', 'to' => $post['To'] ?? '', 'status' => 'in-progress',
            'direction' => 'outbound-api', 'start_time' => $now()];
        if (($post['Record'] ?? '') === 'true') {
            $rec = $sid('RE');
            $db['recordings'][$rec] = ['sid' => $rec, 'call_sid' => $id, 'channels' => ($post['RecordingChannels'] ?? '') === 'dual' ? 2 : 1];
        }
        return $answer(201, $db['calls'][$id]);
    }
    return $answer(200, ['calls' => array_values(array_reverse(array_filter($db['calls'], function ($c) use ($query) {
        return (empty($query['To']) || $c['to'] === $query['To']) && (empty($query['From']) || $c['from'] === $query['From'])
            && (empty($query['Status']) || $c['status'] === $query['Status']);
    })))]);
}
$ended = function ($recording) use (&$db) {
    return ($db['calls'][$recording['call_sid']]['status'] ?? '') === 'completed';
};
if (preg_match('#^/Calls/(CA\w+)/Recordings\.json$#', $rest, $x)) {
    $list = [];
    foreach ($db['recordings'] as $r) {
        if ($r['call_sid'] === $x[1]) {
            $list[] = $r + ['status' => $ended($r) ? 'completed' : 'in-progress'];
        }
    }
    return $answer(200, ['recordings' => $list]);
}
if (preg_match('#^/Recordings/(RE\w+)\.(json|wav)$#', $rest, $x) && isset($db['recordings'][$x[1]])) {
    $r = $db['recordings'][$x[1]];
    if (!$ended($r)) {
        return $answer(400, ['code' => 21220, 'message' => 'the recording is not finished']);
    }
    if ($x[2] === 'json') {
        return $thing('recordings', $x[1]);
    }
    // 3 s of silence, a 2 s tone, 3 s of silence; with two channels the tone is on the second.
    $sound = '';
    for ($i = 0; $i < 8 * 8000; $i++) {
        $v = $i >= 3 * 8000 && $i < 5 * 8000 ? (int) (6000 * sin(2 * M_PI * 440 * $i / 8000)) : 0;
        $sound .= ($r['channels'] === 2 ? pack('v', 0) : '') . pack('v', $v & 0xFFFF);
    }
    header('Content-Type: audio/x-wav');
    echo 'RIFF' . pack('V', 36 + strlen($sound)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, $r['channels'], 8000, 16000 * $r['channels'], 2 * $r['channels'], 16)
        . 'data' . pack('V', strlen($sound)) . $sound;
    return true;
}
if (preg_match('#^/Calls/(CA\w+)\.json$#', $rest, $x)) {
    return $thing('calls', $x[1], isset($post['Status']) ? ['status' => $post['Status']] : []);
}

return $answer(404, ['code' => 20404, 'message' => 'the fake does not know ' . $path]);
