<?php
/**
 * Sets up the test phone system for trying Open Queue Callback: a profile, a break-out menu,
 * queues 400 and 401, and pretend callers and agents (extensions_custom.conf).
 * Run inside the container:  php /var/www/html/admin/modules/opencallback/dev/pbx/setup.php
 */
$bootstrap_settings['freepbx_auth'] = false;
include '/etc/freepbx.conf';
$fpbx = FreePBX::create();
$ocb = $fpbx->Opencallback;
$store = $ocb->store();

// 1. The profile.
$existing = $store->profiles();
$profileId = $existing ? $existing[0]['id'] : null;
$profileId = $store->saveProfile($profileId, 'Main line', [
    'country' => 'CA', 'brand' => 'Open Callback Test', 'public_number' => getenv('OCB_BIZ') ?: '604-555-0100',
    'cid' => 'Callback Test <' . (getenv('OCB_BIZ_DIGITS') ?: '6045550100') . '>',
    'texts' => 1, 'first_after' => 20, 'min_gap' => 30, 'min_places' => 1, 'comeback_place' => 1,
    'retries' => 1, 'retrydelay' => 20, 'timeout' => 25, 'rescue_min_wait' => 5, 'rescue_delay' => 2, 'rescue_minutes' => 5,
    'dial_context' => getenv('OCB_DIAL_CONTEXT') ?: 'ocbtest-out',
]);
if ($store->setting('sms_provider', '') === '') {
    $store->setSetting('sms_provider', 'log');
    $store->setSetting('sms_from', '+16045550100');
}
$store->setSetting('country', 'CA');

// 2. The break-out menu: 1 = call back.
$ivrId = $fpbx->Database->query("SELECT id FROM ivr_details WHERE name = 'Queue break-out'")->fetchColumn();
$ivrId = $fpbx->Ivr->saveDetails([
    'id' => $ivrId ?: '', 'name' => 'Queue break-out', 'description' => 'Press 1 for a call back', 'announcement' => null,
    'directdial' => '', 'invalid_loops' => '1', 'invalid_retry_recording' => '', 'invalid_destination' => '',
    'timeout_enabled' => '', 'invalid_recording' => '', 'retvm' => '', 'timeout_time' => 5, 'timeout_recording' => '',
    'timeout_retry_recording' => '', 'timeout_destination' => '', 'timeout_loops' => '1',
    'timeout_append_announce' => 0, 'invalid_append_announce' => 0, 'timeout_ivr_ret' => 0, 'invalid_ivr_ret' => 0,
    'alertinfo' => '', 'rvolume' => '', 'strict_dial_timeout' => 2, 'accept_pound_key' => 0,
]);
$fpbx->Ivr->saveEntries($ivrId, ['ext' => ['1'], 'goto' => ['opencallback,' . $profileId . ',1'], 'ivr_ret' => [0]]);

// 3. The queues.
$_REQUEST += ['maxlen' => '0', 'joinempty' => 'yes', 'leavewhenempty' => 'no', 'strategy' => 'ringall', 'timeout' => '15',
    'retry' => '2', 'wrapuptime' => '0', 'announcefreq' => '0', 'min-announce' => '15', 'announceholdtime' => 'no',
    'announceposition' => 'no', 'pannouncefreq' => '0', 'monitor-format' => '', 'monitor-join' => 'yes',
    'eventwhencalled' => 'no', 'eventmemberstatus' => 'no', 'weight' => '0', 'autofill' => 'yes', 'ringing' => '0',
    'reportholdtime' => 'no', 'servicelevel' => '60', 'memberdelay' => '0', 'timeoutrestart' => 'no',
    'timeoutpriority' => 'app', 'penaltymemberslimit' => '0', 'autopause' => 'no', 'autopausedelay' => '0',
    'autopausebusy' => 'no', 'autopauseunavail' => 'no', 'skip_joinannounce' => '', 'music' => 'default',
    'rtone' => '0', 'answered_elsewhere' => '0', 'announcemenu' => $ivrId, 'breakouttype' => 'announcemenu',
    'recording' => 'dontcare', 'rvolume' => '', 'rvol_mode' => 'dontcare', 'callback' => 'none'];
foreach (['400' => 'Test queue', '401' => 'Second queue'] as $num => $name) {
    queues_del($num);
    // cwignore 2: do not ring agents who are on a call.
    queues_add($num, $name, '', '', 'app-blackhole,hangup,1', '', [], '', '', '', '2', '', '0', '0', [], 'no', '0', '0', '0', '',
        '', '0', '0', '0');
}
$store->linkQueue('400', $profileId);

// 4. An outbound route (to a pretend carrier), so call backs can be tried through FreePBX's own routing.
$trunkId = $fpbx->Database->query("SELECT trunkid FROM trunks WHERE name = 'ocbtest'")->fetchColumn();
if (!$trunkId) {
    $trunkId = core_trunks_add('custom', 'Local/$OUTNUM$@ocbtest-out', '', '', '', '', '', '', '', 'off', '', 'off', 'ocbtest', '', 'off', '');
}
if (!$fpbx->Database->query("SELECT route_id FROM outbound_routes WHERE name = 'ocbtest-route'")->fetchColumn()) {
    $routing = new \FreePBX\modules\Core\Components\Outboundrouting();
    $routing->add('ocbtest-route', '', '', '', '', '', 'default', '', [
        ['match_pattern_prefix' => '', 'match_pattern_pass' => 'NXXNXXXXXX', 'match_cid' => '', 'prepend_digits' => ''],
        ['match_pattern_prefix' => '', 'match_pattern_pass' => '1NXXNXXXXXX', 'match_cid' => '', 'prepend_digits' => ''],
    ], [$trunkId]);
}

// 5. Pretend callers and agents.
$custom = <<<'CONF'
; ---- Open Queue Callback test rig (written by dev/pbx/setup.php) ----
[ocbtest-call]
; the phone-system side of a pretend caller: arrives like an outside call and goes to a queue
exten => _X.,1,NoOp(pretend caller ${OCBT_CID} to queue ${EXTEN})
 same => n,Set(CALLERID(num)=${OCBT_CID})
 same => n,Set(CALLERID(name)=${OCBT_NAME})
 same => n,Goto(ext-queues,${EXTEN},1)

[ocbtest-front]
; the same, but the caller is routed to the Front of queue destination
exten => _X.,1,NoOp(pretend caller ${OCBT_CID} to the front of queue ${EXTEN})
 same => n,Set(CALLERID(num)=${OCBT_CID})
 same => n,Set(CALLERID(name)=${OCBT_NAME})
 same => n,Goto(ocb-front,${EXTEN},1)

[ocbtest-idle]
; a pretend caller whose call is live but in no queue (talking to someone, say)
exten => _X.,1,NoOp(pretend caller ${OCBT_CID}, live and in no queue)
 same => n,Set(CALLERID(num)=${OCBT_CID})
 same => n,Set(CALLERID(name)=${OCBT_NAME})
 same => n,Answer()
 same => n,Wait(600)
 same => n,Hangup()

[ocbtest-caller]
; the human side: waits, presses keys (w = half a second), waits, hangs up
exten => s,1,Answer()
 same => n,Wait(${OCBT_WAIT})
 same => n,ExecIf($["${OCBT_KEYS}" != ""]?SendDTMF(${OCBT_KEYS},400,150))
 same => n,Wait(${OCBT_AFTER})
 same => n,Hangup()

[ocbtest-listener]
; a caller whose phone sends silence, as a real line does, and records what it hears
exten => s,1,Answer()
 same => n,MixMonitor(/tmp/ocbtest-heard-${OCBT_CID}.wav)
 same => n,Playback(silence/10&silence/10&silence/10&silence/10&silence/10&silence/10)
 same => n,Hangup()

[ocbtest-agent]
; a pretend agent: answers, marks itself busy, talks for OCBT_TALK seconds
exten => _7XXX,1,NoOp(pretend agent ${EXTEN} answering ${CALLERID(num)})
 same => n,Set(DEVICE_STATE(Custom:agent${EXTEN})=INUSE)
 same => n,Answer()
 same => n,Set(GLOBAL(OCBT_LAST_${EXTEN})=${CALLERID(num)}|${CALLERID(name)})
 same => n,Wait(${IF($["${GLOBAL(OCBT_TALK)}" != ""]?${GLOBAL(OCBT_TALK)}:8)})
 same => n,Hangup()

[ocbtest-out]
; where call backs are dialled on the test rig: a pretend phone that picks up and presses keys.
; OCBT_ANSWER (global): keys to press after picking up ("1" accepts); "none" = do not pick up; "busy" = busy
exten => _X.,1,NoOp(pretend phone ${EXTEN} rung by ${CALLERID(all)})
 same => n,Set(GLOBAL(OCBT_RANG)=${EXTEN}|${CALLERID(num)}|${CALLERID(name)})
 same => n,GotoIf($["${GLOBAL(OCBT_ANSWER)}" = "busy"]?busy)
 same => n,GotoIf($["${GLOBAL(OCBT_ANSWER)}" = "none"]?ring)
 same => n,Wait(2)
 same => n,Answer()
 same => n,Wait(6)
 same => n,ExecIf($["${GLOBAL(OCBT_ANSWER)}" != "silent"]?SendDTMF(${IF($["${GLOBAL(OCBT_ANSWER)}" = ""]?1:${GLOBAL(OCBT_ANSWER)})},400,150))
 same => n,Wait(120)
 same => n,Hangup()
 same => n(ring),Ringing()
 same => n,Wait(120)
 same => n,Hangup()
 same => n(busy),Busy(10)
; ---- end of test rig ----
CONF;
$file = '/etc/asterisk/extensions_custom.conf';
$now = is_file($file) ? file_get_contents($file) : '';
$now = preg_replace('/; ---- Open Queue Callback test rig.*; ---- end of test rig ----\n?/s', '', $now);
file_put_contents($file, rtrim($now) . "\n" . $custom . "\n");

// 6. A sign-in for the web pages (ocbadmin / ocb-test-only), and FreePBX's first-run pages marked as
//    done. The test system only listens on this machine, so this password is not a secret.
if (!$fpbx->Database->query("SELECT username FROM ampusers WHERE username = 'ocbadmin'")->fetchColumn()) {
    $fpbx->Database->prepare("INSERT INTO ampusers (username, password_sha1, sections) VALUES ('ocbadmin', ?, '*')")
        ->execute([sha1('ocb-test-only')]);
}
$fpbx->OOBE->setConfig('completed', ['framework' => 'framework', 'soundlang' => 'soundlang']);

needreload();
echo "profile $profileId, break-out menu $ivrId, queues 400 and 401, web sign-in ocbadmin\n";
