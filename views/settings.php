<?php
// Settings for the whole module: the text provider and the service. License: GPLv3 or later, see LICENSE.
use FreePBX\modules\Opencallback\Phone;
use FreePBX\modules\Opencallback\Sms\Factory;

require __DIR__ . '/_helpers.php';

$s = $ocb->settings();
$status = $ocb->daemonStatus();
$countries = array_combine(Phone::countries(), Phone::countries());
?>
<div id="ocb-status" class="alert <?php echo $status['running'] && $status['asterisk'] ? 'alert-success' : 'alert-danger' ?>">
	<?php
	if ($status['running']) {
		echo sprintf(_('The service is running since %s (PID %s). Asterisk: %s.'), ocb_e($status['since']), (int) $status['pid'],
			$status['asterisk'] ? _('connected') : _('not connected'));
	} else {
		echo _('The service is not running.');
	}
	?>
	<button type="button" class="btn btn-default btn-sm" id="ocb-service"><?php echo $status['running'] ? _('Restart it') : _('Start it') ?></button>
</div>
<form class="fpbx-submit" autocomplete="off" name="ocbSettings" action="config.php?display=opencallback&amp;view=settings" method="post">
<input type="hidden" name="display" value="opencallback">
<input type="hidden" name="view" value="settings">
<input type="hidden" name="action" value="settings">
<?php
echo ocb_section(_('Texts'));
echo ocb_row('sms_provider', _('Text provider'), _('The service that sends and receives texts. "Practice" sends nothing but shows every text in the report, to try out wording and timing.'), ocb_select('sms_provider', Factory::providers(), $s['sms_provider']));
echo ocb_row('sms_from', _('Send texts from'), _('Your text-enabled number, like +16045550100. With Twilio this may also be a Messaging Service SID (MG...).'), ocb_text('sms_from', $s['sms_from'], 'maxlength="40"'));
echo '<div class="ocb-provider" data-provider="twilio">';
echo ocb_row('twilio_account_sid', _('Twilio Account SID'), _('Starts with AC.'), ocb_text('twilio_account_sid', $s['twilio_account_sid'], 'maxlength="40"'));
echo ocb_row('twilio_key_sid', _('Twilio API key SID'), _('Starts with SK. Leave empty to sign in with the account\'s auth token instead.'), ocb_text('twilio_key_sid', $s['twilio_key_sid'], 'maxlength="40"'));
echo ocb_row('twilio_secret', _('Twilio secret'), _('The API key\'s secret, or the auth token when no API key is given.'), ocb_password('twilio_secret', $s['twilio_secret_set']));
echo ocb_row('twilio_auth_token', _('Twilio auth token (webhook)'), _('Optional. When given, texts arriving at the webhook must carry Twilio\'s signature.'), ocb_password('twilio_auth_token', $s['twilio_auth_token_set']));
echo '</div><div class="ocb-provider" data-provider="http">';
echo ocb_row('http_url', _('Address to send to'), _('Each text is POSTed here as JSON: {"from": "...", "to": "...", "body": "..."}.'), ocb_text('http_url', $s['http_url'], 'maxlength="250"'));
echo ocb_row('http_auth_header', _('Authorization header'), _('Optional. Sent as the Authorization header, like: Bearer abc123.'), ocb_password('http_auth_header', $s['http_auth_header_set']));
echo '</div>';
echo ocb_row('inbound_mode', _('Replies'), _('How replies from callers get here. "Fetch" asks the provider every few seconds while callers are waiting; it needs nothing set up at the provider and works behind a firewall (Twilio only). "Webhook" has the provider call the address below.'),
	ocb_select('inbound_mode', ['poll' => _('Fetch them from the provider'), 'webhook' => _('The provider calls the webhook'), 'off' => _('Ignore replies')], $s['inbound_mode']));
echo ocb_row('poll_seconds', _('Fetch every'), _('How often to ask the provider for replies.'), ocb_number('poll_seconds', $s['poll_seconds'], 3, 300, _('seconds')));
echo ocb_row('sms_inbound', _('Replies arrive on'), _('Only needed when texts are sent from a Messaging Service: the number replies come in on.'), ocb_text('sms_inbound', $s['sms_inbound'], 'maxlength="20"'));
echo ocb_row('webhook_url', _('Webhook address'), _('Give this to the provider as the address for incoming messages. Texts posted as form fields (From, Body) or JSON (from, body) are understood. Keep the token private.'),
	'<input type="text" class="form-control" id="webhook_url" readonly value="' . ocb_e($s['webhook_url']) . '">');
echo ocb_row('ocb-test', _('Try it'), _('Save first. The test text goes to the number you give.'),
	'<div class="input-group"><input type="text" class="form-control" id="ocb-test-number" placeholder="' . _('A mobile number') . '">'
	. '<span class="input-group-btn input-group-append"><button type="button" class="btn btn-default" id="ocb-test-send">' . _('Send a test text') . '</button>'
	. '<button type="button" class="btn btn-default" id="ocb-check">' . _('Check the sign-in') . '</button></span></div><span id="ocb-test-result" class="help-block"></span>');
echo ocb_section(_('General'));
echo ocb_row('country', _('Country'), _('For reading numbers of callers in queues that have no profile, and numbers typed on this page.'), ocb_select('country', $countries, $s['country']));
echo ocb_row('timezone', _('Time zone'), _('For call back hours and times in texts, like America/Vancouver. Empty uses the phone system\'s.'), ocb_text('timezone', $s['timezone'], 'maxlength="40"'));
echo ocb_row('retention_days', _('Keep history for'), _('Finished call backs and their texts are removed after this many days.'), ocb_number('retention_days', $s['retention_days'], 1, 365, _('days')));
echo ocb_section(_('Other programs'));
echo ocb_row('commands', _('Take commands from other programs'),
	_('Lets a program that is signed in to the Asterisk Manager Interface, such as a screen for supervisors, move callers in your queues and put live calls into them. Leave this off unless you use such a program. The guide lists the commands.'),
	ocb_yesno('commands', $s['commands'] === '1'));
?>
</form>
