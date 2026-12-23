<?php
require_once __DIR__ . '/../../dev/twilio/guard.php';

const GUARD_API = 'https://api.twilio.com/2010-04-01/Accounts/ACtest';
const GUARD_TRUNKS = 'https://trunking.twilio.com/v1/Trunks';

/** Three borrowed numbers, one of them wrongly a protected one when $wrong is set. */
function guard_may(array $more = [])
{
    return $more + ['numbers' => ['PN1' => '+16045550101', 'PN2' => '+16045550102', 'PN3' => '+16045550103'], 'rented' => [],
        'rent' => false, 'protected' => ['+16045550199'], 'calls' => ['CA1'], 'made' => ['SD1', 'CL1']];
}

function guard_ok($method, $url, ?array $fields = null, array $more = [])
{
    eq(null, tw_guard($method, $url, $fields, guard_may($more)), "$method $url");
}

function guard_no($method, $url, ?array $fields = null, array $more = [])
{
    ok(is_string(tw_guard($method, $url, $fields, guard_may($more))), "$method $url " . show($fields) . ' should be refused');
}

test('the gate: reading is always allowed', function () {
    guard_ok('GET', GUARD_API . '/IncomingPhoneNumbers.json?PhoneNumber=%2B16045550199');
});

test('the gate: calls and texts only between borrowed numbers', function () {
    foreach (['/Calls.json', '/Messages.json'] as $path) {
        guard_ok('POST', GUARD_API . $path, ['From' => '+16045550102', 'To' => '+16045550101']);
        guard_no('POST', GUARD_API . $path, ['From' => '+16045550102', 'To' => '+16045550150']);
        guard_no('POST', GUARD_API . $path, ['From' => '+16045550150', 'To' => '+16045550101']);
        guard_no('POST', GUARD_API . $path, ['From' => '+16045550102', 'To' => '911']);
        guard_no('POST', GUARD_API . $path, ['From' => '+16045550102', 'To' => 'sip:someone@example.com']);
        guard_no('POST', GUARD_API . $path, ['To' => '+16045550101', 'MessagingServiceSid' => 'MG1']);
    }
});

test('the gate: a protected number is refused even when it was borrowed by mistake', function () {
    $wrong = ['numbers' => ['PN1' => '+16045550199', 'PN2' => '+16045550102']];
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers/PN1.json', ['VoiceUrl' => ''], $wrong);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550102', 'To' => '+16045550199'], $wrong);
    guard_no('POST', GUARD_API . '/Messages.json', ['From' => '+16045550199', 'To' => '+16045550102'], $wrong);
});

test('the gate: an extra caller may ring the business line, and nothing else', function () {
    $may = ['callers' => ['+16045550104'], 'line' => '+16045550101'];
    guard_ok('POST', GUARD_API . '/Calls.json', ['From' => '+16045550104', 'To' => '+16045550101'], $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550104', 'To' => '+16045550102'], $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550104', 'To' => '+16045550104'], $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550101', 'To' => '+16045550104'], $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550105', 'To' => '+16045550101'], $may);
    guard_no('POST', GUARD_API . '/Messages.json', ['From' => '+16045550104', 'To' => '+16045550101'], $may);
    guard_no('POST', GUARD_API . '/Messages.json', ['From' => '+16045550101', 'To' => '+16045550104'], $may);
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers/PN4.json', ['VoiceUrl' => ''], $may);
    // Not when it is protected, and not when no business line is known.
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550199', 'To' => '+16045550101'], ['callers' => ['+16045550199']] + $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550104', 'To' => ''], ['line' => ''] + $may);
    guard_no('POST', GUARD_API . '/Calls.json', ['From' => '+16045550104', 'To' => '+16045550199'], ['line' => '+16045550199'] + $may);
});

test('the gate: only borrowed numbers can be changed, and never handed over', function () {
    guard_ok('POST', GUARD_API . '/IncomingPhoneNumbers/PN1.json', ['VoiceUrl' => '']);
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers/PN9.json', ['VoiceUrl' => '']);
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers/PN1.json', ['AccountSid' => 'ACother']);
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers/PN1.json', ['EmergencyStatus' => 'Inactive']);
});

test('the gate: numbers are rented and released only when renting', function () {
    guard_no('POST', GUARD_API . '/IncomingPhoneNumbers.json', ['PhoneNumber' => '+16045550160']);
    guard_ok('POST', GUARD_API . '/IncomingPhoneNumbers.json', ['PhoneNumber' => '+16045550160'], ['rent' => true]);
    guard_no('DELETE', GUARD_API . '/IncomingPhoneNumbers/PN1.json');
    guard_ok('DELETE', GUARD_API . '/IncomingPhoneNumbers/PN1.json', null, ['rented' => ['PN1']]);
    guard_no('DELETE', GUARD_API . '/IncomingPhoneNumbers/PN1.json', null, ['rented' => ['PN1'], 'protected' => ['+16045550101']]);
});

test('the gate: only calls this run placed can be ended', function () {
    guard_ok('POST', GUARD_API . '/Calls/CA1.json', ['Status' => 'completed']);
    guard_no('POST', GUARD_API . '/Calls/CA2.json', ['Status' => 'completed']);
    guard_no('POST', GUARD_API . '/Calls/CA1.json', ['Url' => 'https://example.com/']);
});

test('the gate: only recordings of calls this run recorded can be removed', function () {
    $mine = ['recordings' => ['RE1']];
    guard_ok('DELETE', GUARD_API . '/Recordings/RE1.json', null, $mine);
    guard_no('DELETE', GUARD_API . '/Recordings/RE2.json', null, $mine);
    guard_no('DELETE', GUARD_API . '/Recordings/RE1.json');
    guard_no('POST', GUARD_API . '/Recordings/RE1.json', ['Status' => 'stopped'], $mine);
    guard_no('DELETE', GUARD_API . '/Recordings.json', null, $mine);
    guard_no('POST', GUARD_API . '/Calls/CA1/Recordings.json', [], $mine);
    guard_ok('GET', GUARD_API . '/Calls/CA1/Recordings.json');
});

test('the gate: SIP things can be made, but only our own changed or removed', function () {
    guard_ok('POST', GUARD_API . '/SIP/CredentialLists.json', ['FriendlyName' => 'ocb-test']);
    guard_ok('POST', GUARD_API . '/SIP/Domains.json', ['FriendlyName' => 'ocb-test']);
    guard_no('POST', GUARD_API . '/SIP/Domains.json', ['FriendlyName' => 'Office']);
    foreach (['SD1' => 'Domains', 'CL1' => 'CredentialLists'] as $sid => $kind) {
        guard_ok('DELETE', GUARD_API . "/SIP/$kind/$sid.json");
        guard_no('DELETE', GUARD_API . "/SIP/$kind/" . substr($sid, 0, 2) . '9.json');
    }
    guard_ok('POST', GUARD_API . '/SIP/CredentialLists/CL1/Credentials.json', ['Username' => 'x']);
    guard_no('POST', GUARD_API . '/SIP/CredentialLists/CL9/Credentials.json', ['Username' => 'x']);
    guard_ok('POST', GUARD_API . '/SIP/Domains/SD1/Auth/Registrations/CredentialListMappings.json', ['CredentialListSid' => 'CL1']);
    guard_ok('POST', GUARD_API . '/SIP/Domains/SD1/Auth/Calls/CredentialListMappings.json', ['CredentialListSid' => 'CL1']);
    guard_no('POST', GUARD_API . '/SIP/Domains/SD9/Auth/Registrations/CredentialListMappings.json', ['CredentialListSid' => 'CL1']);
});

test('the gate: anything it does not know is refused', function () {
    guard_no('POST', GUARD_API . '/Applications.json', ['FriendlyName' => 'x']);
    // SIP trunks carry real lines, so nothing about them is ever changed.
    guard_no('POST', GUARD_TRUNKS, ['FriendlyName' => 'ocb-test']);
    guard_no('POST', GUARD_TRUNKS . '/TK1/PhoneNumbers', ['PhoneNumberSid' => 'PN1']);
    guard_no('DELETE', GUARD_TRUNKS . '/TK1');
    guard_no('POST', 'https://messaging.twilio.com/v1/Services', []);
    guard_no('POST', 'https://example.com/2010-04-01/Accounts/ACtest/Calls.json', ['From' => '+16045550102', 'To' => '+16045550101']);
    guard_no('PUT', GUARD_API . '/IncomingPhoneNumbers/PN1.json');
});

test('a number\'s settings are read by the names Twilio takes them back under', function () {
    $s = tw_number_settings(['voice_url' => 'https://example.com/v', 'voice_method' => 'POST', 'trunk_sid' => null, 'sms_url' => '',
        'phone_number' => '+16045550101', 'date_updated' => 'today', 'voice_caller_id_lookup' => false, 'sms_application_sid' => 'AP1']);
    eq('https://example.com/v', $s['VoiceUrl']);
    eq('', $s['TrunkSid'], 'nothing set reads as empty');
    eq('AP1', $s['SmsApplicationSid']);
    eq('false', $s['VoiceCallerIdLookup']);
    ok(!isset($s['PhoneNumber']) && !isset($s['DateUpdated']), 'only settings that can be written');
});

test('differences between two readings of a number are named', function () {
    $a = tw_number_settings(['voice_url' => 'https://example.com/v', 'sms_url' => 'https://example.com/s']);
    $b = tw_number_settings(['voice_url' => 'https://example.com/v', 'sms_url' => '']);
    eq([], tw_differences($a, $a));
    eq(['SmsUrl' => ['https://example.com/s', '']], tw_differences($a, $b));
});
