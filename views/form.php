<?php
// One call back profile. License: GPLv3 or later, see LICENSE.
use FreePBX\modules\Opencallback\Phone;
use FreePBX\modules\Opencallback\Profile;

require __DIR__ . '/_helpers.php';

$p = $profile ?: (['id' => '', 'name' => ''] + Profile::defaults());
$links = $ocb->store()->queueLinks();
$queues = $ocb->queues();
$recordings = [0 => _('Built-in recording')] + $ocb->recordings();
$countries = array_combine(Phone::countries(), Phone::countries());
$queueChoice = ['' => _('The queue they were waiting in')];
foreach ($queues as $num => $qname) {
    $queueChoice[$num] = $num . ' ' . $qname;
}
$queueBoxes = '';
foreach ($queues as $num => $qname) {
    $mine = isset($links[$num]) && $p['id'] !== '' && $links[$num] === (int) $p['id'];
    $other = isset($links[$num]) && !$mine;
    $queueBoxes .= '<div class="checkbox"><label><input type="checkbox" name="queues[]" value="' . ocb_e($num) . '"' . ($mine ? ' checked' : '') . '> '
        . ocb_e($num . ' ' . $qname) . ($other ? ' <em>(' . _('now on another profile; ticking moves it here') . ')</em>' : '') . '</label></div>';
}
if ($queueBoxes === '') {
    $queueBoxes = '<p class="form-control-static">' . _('There are no queues yet.') . '</p>';
}
$tabs = ['general' => _('General'), 'callback' => _('Call back'), 'recordings' => _('Recordings'), 'place' => _('Spoken place'),
    'texts' => _('Texts'), 'lost' => _('Lost calls'), 'messages' => _('Messages')];
// This profile's queues that also announce positions themselves.
$mine = [];
foreach ($links as $num => $cbid) {
    if ($p['id'] !== '' && $cbid === (int) $p['id']) {
        $mine[] = (string) $num;
    }
}
$sayClash = $p['say_place'] ? $ocb->queuesAnnouncingPosition($mine) : [];
$messages = [
    'msg_first' => [_('First text, on the line'), _('Sent to a caller waiting on the phone once they have waited the time set under Texts.')],
    'msg_moving' => [_('Moving up, on the line'), _('Sent as a waiting caller moves up.')],
    'msg_comeback' => [_('Come back to the phone'), _('Sent once when a caller who was texted nears the front.')],
    'msg_armed' => [_('Asked for a call back by text'), _('The answer when a caller on the line replies to switch to a call back.')],
    'msg_cb_confirm' => [_('Call back saved'), _('Sent when a place is saved for a call back.')],
    'msg_cb_moving' => [_('Moving up, call back'), _('Sent as someone waiting for a call back moves up.')],
    'msg_cb_calling' => [_('Calling now'), _('Sent just before the call back is made.')],
    'msg_cb_missed' => [_('Missed the call back'), _('Sent when a call back is not answered and another try is coming.')],
    'msg_cb_failed' => [_('Could not reach, place kept'), _('Sent after the last try, when the place is kept for a while so they can ring in.')],
    'msg_cb_closed' => [_('Could not reach, closed'), _('Sent after the last try when the place is not kept.')],
    'msg_lost' => [_('Lost call'), _('Sent when a caller hangs up or is cut off while waiting.')],
    'msg_cancelled' => [_('Cancelled'), _('The answer when a call back is cancelled.')],
    'msg_status' => [_('Place in line'), _('The answer when someone asks for their place with "?".')],
    'msg_expired' => [_('Gave up'), _('Sent when a call back could not be made within the longest wait.')],
    'msg_help' => [_('Help'), _('The answer to a reply that was not understood.')],
];
?>
<form class="fpbx-submit" autocomplete="off" name="ocbProfile" action="config.php?display=opencallback&amp;view=form" method="post" onsubmit="return ocbCheckProfile(this);" data-fpbx-delete="config.php?display=opencallback&amp;action=delete&amp;id=<?php echo urlencode((string) $p['id']) ?>">
<input type="hidden" name="display" value="opencallback">
<input type="hidden" name="view" value="form">
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?php echo ocb_e($p['id']) ?>">
<div class="nav-container">
	<div class="scroller scroller-left"><i class="fa fa-chevron-left"></i></div>
	<div class="scroller scroller-right"><i class="fa fa-chevron-right"></i></div>
	<div class="wrapper">
		<ul class="nav nav-tabs list" role="tablist">
			<?php $first = true; foreach ($tabs as $key => $label) { ?>
			<li role="presentation" data-name="ocb-<?php echo $key ?>" class="<?php echo $first ? 'active' : 'change-tab' ?>">
				<a href="#ocb-<?php echo $key ?>" aria-controls="ocb-<?php echo $key ?>" role="tab" data-toggle="tab"><?php echo $label ?></a>
			</li>
			<?php $first = false; } ?>
		</ul>
	</div>
</div>
<div class="tab-content display">
	<div role="tabpanel" id="ocb-general" class="tab-pane active">
		<?php
		echo ocb_row('name', _('Name'), _('A name for this profile. It is what you pick as a destination.'), ocb_text('name', $p['name'], 'maxlength="60" required'));
		echo ocb_row('queues', _('Queues'), _('Queues that use this profile for place-in-line texts and lost calls, and where a returning caller gets their place back. A queue can use one profile. To offer the call back itself, send callers to this profile as a destination: from the queue\'s IVR break out menu, from its fail over destination, or from any IVR.'), $queueBoxes);
		echo ocb_row('country', _('Country'), _('Used to read phone numbers that arrive without a country code.'), ocb_select('country', $countries, $p['country']));
		echo ocb_row('brand', _('Name in texts'), _('Starts some texts, so people know who is writing: {brand} in the messages.'), ocb_text('brand', $p['brand'], 'maxlength="40"'));
		echo ocb_row('public_number', _('Number to call'), _('Your number as callers should dial it: {number} in the messages.'), ocb_text('public_number', $p['public_number'], 'maxlength="30"'));
		?>
	</div>
	<div role="tabpanel" id="ocb-callback" class="tab-pane">
		<?php
		echo ocb_row('cid', _('Caller ID'), _('Caller ID to show when calling back, like: Sales Callback &lt;6045550100&gt;. Leave empty to use the trunk\'s own.'), ocb_text('cid', $p['cid'], 'maxlength="80"'));
		echo ocb_row('numprepend', _('Number Prepend'), _('Digits put in front of the number that is called back, for example to pick an outbound route.'), ocb_text('numprepend', $p['numprepend'], 'maxlength="20"'));
		echo ocb_row('patterns', _('Dial Matches'), _('Number patterns that may be called back, one per line, like NXXNXXXXXX. X is 0-9, Z is 1-9, N is 2-9. Empty allows only numbers of the country above (in North America: any +1 number except 900 and 976).'), ocb_textarea('patterns', $p['patterns'], 3));
		echo ocb_row('forcecid', _('Force CID'), _('Always call back the number the caller rang from, and do not offer to enter another one.'), ocb_yesno('forcecid', $p['forcecid']));
		echo ocb_row('cbqueue', _('Callback Queue'), _('The queue the caller is put into after they answer the call back.'), ocb_select('cbqueue', $queueChoice, $p['cbqueue']));
		echo ocb_row('timeout', _('Timeout'), _('How long to let the caller\'s phone ring.'), ocb_number('timeout', $p['timeout'], 5, 300, _('seconds')));
		echo ocb_row('retries', _('Retries'), _('How many more times to try after a call back is not answered.'), ocb_number('retries', $p['retries'], 0, 20));
		echo ocb_row('retrydelay', _('Retry Delay'), _('How long to wait between tries.'), ocb_number('retrydelay', $p['retrydelay'], 10, 7200, _('seconds')));
		echo ocb_row('maxcallbacks', _('Most call backs waiting'), _('When this many call backs are waiting, callers are not offered another and go back to the line. 0 is no limit.'), ocb_number('maxcallbacks', $p['maxcallbacks'], 0, 10000));
		echo ocb_row('cbtiming', _('Enable Callback Timings'), _('Only call back between the two times below.'), ocb_yesno('cbtiming', $p['cbtiming']));
		echo ocb_row('cbstarttime', _('Start Time (24 hour format)'), _('Like 09:00.'), ocb_text('cbstarttime', $p['cbstarttime'], 'maxlength="5" pattern="[0-2]?[0-9]:[0-5][0-9]"'));
		echo ocb_row('cbendtime', _('End Time (24 hour format)'), _('Like 17:00. May be earlier than the start, for a window that runs past midnight.'), ocb_text('cbendtime', $p['cbendtime'], 'maxlength="5" pattern="[0-2]?[0-9]:[0-5][0-9]"'));
		echo ocb_row('timezone', _('Time zone'), _('The time zone for those times and for times in texts, like America/Vancouver. Empty uses the one in Settings.'), ocb_text('timezone', $p['timezone'], 'maxlength="40"'));
		echo ocb_section(_('More'));
		echo ocb_row('call_at_place', _('Call back at place'), _('Start calling when the caller reaches this place in line. 1 calls when they are next; a higher number calls a little early, so they are back on the line when an agent frees up.'), ocb_number('call_at_place', $p['call_at_place'], 1, 50));
		echo ocb_row('agents', _('Agents needed'), _('What must be true of the queue\'s agents before a call back is made. "Logged in" stops calls into an empty office.'), ocb_select('agents', ['loggedin' => _('At least one agent logged in'), 'free' => _('At least one agent free right now'), 'none' => _('Do not look at agents')], $p['agents']));
		echo ocb_row('max_hold_minutes', _('Give up after'), _('A call back that could not be made in this time is closed, and the caller is told by text. 0 never gives up.'), ocb_number('max_hold_minutes', $p['max_hold_minutes'], 0, 10080, _('minutes')));
		echo ocb_row('cid_prefix', _('Name prefix for agents'), _('Put in front of the caller\'s name when they return from a call back, so agents can tell.'), ocb_text('cid_prefix', $p['cid_prefix'], 'maxlength="20"'));
		echo ocb_row('dial_format', _('Number format'), _('How the number is written when it is dialled. "As it arrived" suits most systems. Choose another if your outbound routes expect one form.'), ocb_select('dial_format', ['asis' => _('As it arrived'), 'national' => _('National (no country code)'), 'e164' => _('With + and country code'), 'digits' => _('Country code, no +')], $p['dial_format']));
		echo ocb_row('dial_context', _('Dial through'), _('The dialplan context call backs are dialled in. from-internal uses your outbound routes.'), ocb_text('dial_context', $p['dial_context'], 'maxlength="60"'));
		?>
	</div>
	<div role="tabpanel" id="ocb-recordings" class="tab-pane">
		<?php
		echo '<p class="ocb-note">' . _('Each of these can be one of your System Recordings. The built-in ones are in English.') . '</p>';
		echo ocb_row('prompt_number', _('Number Prompt'), _('Played when asking the caller for the number to call back.'), ocb_select('prompt_number', $recordings, $p['prompt_number']));
		echo ocb_row('recordname', _('Allow caller to record a name'), _('Ask the caller to say their name. It is played when they are called back.'), ocb_yesno('recordname', $p['recordname']));
		echo ocb_row('prompt_name', _('Caller Message Prompt'), _('Played when asking the caller to say their name.'), ocb_select('prompt_name', $recordings, $p['prompt_name']));
		echo ocb_row('prompt_confirmed', _('Confirmed Prompt'), _('Played once the call back is saved, before the call ends.'), ocb_select('prompt_confirmed', $recordings, $p['prompt_confirmed']));
		echo ocb_row('prompt_callback', _('Callback Prompt'), _('Played when the caller picks up the call back. The recorded name follows it, if there is one.'), ocb_select('prompt_callback', $recordings, $p['prompt_callback']));
		echo ocb_row('prompt_accept', _('Accept Prompt'), _('Asks the caller to press 1 to be connected, or 2 if they no longer need the call.'), ocb_select('prompt_accept', $recordings, $p['prompt_accept']));
		echo ocb_row('announcement', _('Announcement'), _('Played after they press 1, before they join the queue.'), ocb_select('announcement', $recordings, $p['announcement']));
		echo ocb_section(_('More recordings'));
		echo ocb_row('prompt_callat', _('"We will call you back at"'), _('Played before the number is read out.'), ocb_select('prompt_callat', $recordings, $p['prompt_callat']));
		echo ocb_row('prompt_confirm', _('Confirm or change'), _('"To confirm, press 1. To enter a different number, press 2. To go back to waiting on the line, press star."'), ocb_select('prompt_confirm', $recordings, $p['prompt_confirm']));
		echo ocb_row('prompt_confirm_only', _('Confirm (Force CID)'), _('"To confirm, press 1. To go back to waiting on the line, press star."'), ocb_select('prompt_confirm_only', $recordings, $p['prompt_confirm_only']));
		echo ocb_row('prompt_invalid', _('Number not allowed'), _('Played when the number keyed in cannot be called back.'), ocb_select('prompt_invalid', $recordings, $p['prompt_invalid']));
		echo ocb_row('prompt_unavailable', _('Call backs not available'), _('Played when a call back cannot be offered; the caller then goes back to the line.'), ocb_select('prompt_unavailable', $recordings, $p['prompt_unavailable']));
		echo ocb_row('prompt_returning', _('Returning to the line'), _('Played when the caller goes back to the queue from the menu.'), ocb_select('prompt_returning', $recordings, $p['prompt_returning']));
		echo ocb_row('prompt_cancelled', _('Call back cancelled'), _('Played when the caller presses 2 on being called back.'), ocb_select('prompt_cancelled', $recordings, $p['prompt_cancelled']));
		echo ocb_row('prompt_welcome', _('Welcome back recording'), _('Played to a caller who rings in again and gets their place back.'), ocb_select('prompt_welcome', $recordings, $p['prompt_welcome']));
		echo ocb_row('welcome_back', _('Welcome back'), _('Tell a caller who rings in again that their place was kept.'), ocb_yesno('welcome_back', $p['welcome_back']));
		?>
	</div>
	<div role="tabpanel" id="ocb-place" class="tab-pane">
		<?php
		echo '<p class="ocb-note">' . _('The queue\'s own "you are caller number ..." only counts callers on the line, so with saved places ahead it gives too low a number. Here the module says the true place instead, in the same words. The caller stays in the queue, and the hold music keeps playing under the voice.') . '</p>';
		if ($sayClash) {
			echo '<div class="alert alert-warning" id="ocb-say-clash">' . sprintf(_('These queues also announce positions themselves, so their callers would hear two different numbers: %s. Switch it off in each of them: Applications > Queues > Caller Announcements > Announce Position.'), ocb_e(implode(', ', $sayClash))) . '</div>';
		}
		echo ocb_row('say_place', _('Say their place in line'), _('Tell callers waiting on the line their true place, counting saved places. When you switch this on, switch the queue\'s own Announce Position off.'), ocb_yesno('say_place', $p['say_place']));
		echo ocb_row('say_first_after', _('First time after'), _('How long someone waits before they are first told their place.'), ocb_number('say_first_after', $p['say_first_after'], 0, 3600, _('seconds')));
		echo ocb_row('say_every', _('Then every'), _('How often it is said again. It is held back for a moment when the queue\'s own repeating announcement, such as the call back offer, is about to play.'), ocb_number('say_every', $p['say_every'], 20, 3600, _('seconds')));
		?>
	</div>
	<div role="tabpanel" id="ocb-texts" class="tab-pane">
		<?php
		echo '<p class="ocb-note">' . _('Texts need a text provider, chosen in Settings.') . '</p>';
		echo ocb_row('texts', _('Send texts'), _('The switch for every text of this profile.'), ocb_yesno('texts', $p['texts']));
		echo ocb_row('text_patterns', _('Numbers to text'), _('Patterns of numbers that may be texted, one per line, with the country code, like +1NXXNXXXXXX or +44. Empty texts only numbers of the country on the General tab.'), ocb_textarea('text_patterns', $p['text_patterns'], 2));
		echo ocb_section(_('Callers waiting on the line'));
		echo ocb_row('hold_texts', _('Text their place in line'), _('Text callers who are waiting on the phone as they move up, so they can do something else meanwhile.'), ocb_yesno('hold_texts', $p['hold_texts']));
		echo ocb_row('first_after', _('First text after'), _('How long someone waits before their first text.'), ocb_number('first_after', $p['first_after'], 0, 7200, _('seconds')));
		echo ocb_row('min_gap', _('Then at least'), _('The shortest time between two texts to the same caller.'), ocb_number('min_gap', $p['min_gap'], 30, 14400, _('seconds apart')));
		echo ocb_row('min_places', _('Only if they have moved up'), _('How many places a caller must have moved since their last text.'), ocb_number('min_places', $p['min_places'], 1, 50, _('places')));
		echo ocb_row('comeback_place', _('"Come back" text at place'), _('A caller who was texted gets one "come back to the phone" text on reaching this place. Callers already at or ahead of it get no first text. 0 switches it off.'), ocb_number('comeback_place', $p['comeback_place'], 0, 50));
		echo ocb_row('max_texts', _('No more than'), _('The most place-in-line texts for one call.'), ocb_number('max_texts', $p['max_texts'], 1, 50, _('texts per call')));
		echo ocb_row('sms_callback', _('Call back by text'), _('A caller on the line can reply 1 to switch to a call back, then hang up. If you switch this off, take that sentence out of the first message.'), ocb_yesno('sms_callback', $p['sms_callback']));
		?>
	</div>
	<div role="tabpanel" id="ocb-lost" class="tab-pane">
		<?php
		echo '<p class="ocb-note">' . _('When a caller hangs up or is cut off while waiting, their place can be kept for a while. They get it back by ringing in again, or by replying to the text.') . '</p>';
		echo ocb_row('rescue', _('Keep the place of lost calls'), _('The switch for everything on this tab.'), ocb_yesno('rescue', $p['rescue']));
		echo ocb_row('rescue_min_wait', _('Only after waiting'), _('Callers who hang up sooner than this are not kept: they most likely changed their mind.'), ocb_number('rescue_min_wait', $p['rescue_min_wait'], 0, 3600, _('seconds')));
		echo ocb_row('rescue_minutes', _('Keep the place for'), _('How long the place is kept.'), ocb_number('rescue_minutes', $p['rescue_minutes'], 1, 720, _('minutes')));
		echo ocb_row('rescue_delay', _('Text them after'), _('A short wait before the text, in case they ring straight back.'), ocb_number('rescue_delay', $p['rescue_delay'], 0, 600, _('seconds')));
		echo ocb_row('rescue_rejoin', _('Ringing in again takes up the place'), _('A caller who rings in again within the time goes back to their place in the queue. This also keeps the place of someone who missed every call back try.'), ocb_yesno('rescue_rejoin', $p['rescue_rejoin']));
		echo ocb_row('max_rescues', _('At most'), _('How many times one call can be kept.'), ocb_number('max_rescues', $p['max_rescues'], 1, 20, _('times per call')));
		?>
	</div>
	<div role="tabpanel" id="ocb-messages" class="tab-pane">
		<?php
		echo '<p class="ocb-note">' . _('Fields: {place} place in line, {brand} name in texts, {number} number to call, {until} the time a kept place runs out, {minutes} minutes to the next try. An empty message is not sent. Replies callers can send: 1 call back, 2 call now, X cancel, ? place in line.') . '</p>';
		foreach ($messages as $key => $m) {
			echo ocb_row($key, $m[0], $m[1], ocb_textarea($key, $p[$key], 2, 'maxlength="480" data-default="' . ocb_e(Profile::messages()[$key]) . '"')
				. '<span class="ocb-count" data-for="' . $key . '"></span>');
		}
		?>
	</div>
</div>
</form>
