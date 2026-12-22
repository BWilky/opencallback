<?php
// The short guide, shown under Open Queue Callback > Help. The full one is docs/GUIDE.md.
$guide = 'https://github.com/BWilky/opencallback/blob/main/docs/GUIDE.md';
?>
<div id="ocb-help">
	<p><?php echo _('Callers can leave a queue without losing their place: they are called back when it is their turn, get texts with their place in line, and get their place back after a dropped call.') ?></p>

	<h3><?php echo _('Set up call backs') ?></h3>
	<ol>
		<li><?php echo _('<b>Add profile.</b> Give it a name, tick the queues that use it, pick your country, and on the Call back tab set the Caller ID your callers should see.') ?></li>
		<li><?php echo _('<b>Add the offer.</b> Under Admin &gt; System Recordings add the recording <code>ocb-offer</code> ("To keep your place in line and have us call you back, press 1"), or record your own.') ?></li>
		<li><?php echo _('<b>Make an IVR</b> with that recording as its announcement and one entry: digit 1, destination Open Queue Callback &gt; your profile.') ?></li>
		<li><?php echo _('<b>In the queue</b>, under Caller Announcements, set Break Out Type to IVR Break Out Menu, choose that IVR, and set a Repeat Frequency.') ?></li>
		<li><?php echo _('<b>Apply Config</b>, then ring the queue from a mobile and press 1.') ?></li>
	</ol>

	<h3><?php echo _('Add texts') ?></h3>
	<ol>
		<li><?php echo _('<b>Settings.</b> Choose the text provider, enter its sign-in and the number to send from, and use Send a test text. Practice sends nothing and shows every text in the report.') ?></li>
		<li><?php echo _('<b>Profile &gt; Texts.</b> Switch Send texts on, and choose when callers on hold are texted.') ?></li>
		<li><?php echo _('<b>Profile &gt; Lost calls.</b> Choose how long a caller who was cut off keeps their place.') ?></li>
		<li><?php echo _('<b>Profile &gt; Messages.</b> Change the wording of any text.') ?></li>
	</ol>

	<h3><?php echo _('Say their place in line') ?></h3>
	<p><?php echo _('The queue\'s own "you are caller number 3" only counts callers on the line, not saved places. To have the true place said instead, switch on <b>Say their place in line</b> on the profile\'s Spoken place tab, and set the queue\'s own <b>Announce Position</b> to No. The hold music keeps playing under the voice.') ?></p>

	<h3><?php echo _('What callers can reply') ?></h3>
	<table class="table table-condensed" style="max-width: 640px">
		<tr><td><code>1</code> (C, CALL, YES)</td><td><?php echo _('Call me back when it is my turn') ?></td></tr>
		<tr><td><code>2</code> (NOW)</td><td><?php echo _('Call me now and put me back in my place') ?></td></tr>
		<tr><td><code>X</code> (0, NO)</td><td><?php echo _('Cancel my call back') ?></td></tr>
		<tr><td><code>?</code></td><td><?php echo _('What is my place in line?') ?></td></tr>
		<tr><td><code>STOP</code>, <code>START</code></td><td><?php echo _('No more texts, and texts again') ?></td></tr>
	</table>

	<h3><?php echo _('If something is wrong') ?></h3>
	<ul>
		<li><?php echo _('<b>Callers who press the key go straight back to the queue:</b> the service is not running (the list of profiles says so and has a button to start it), or the profile\'s Most call backs waiting is reached.') ?></li>
		<li><?php echo _('<b>Nobody is called back:</b> look at Reports &gt; Open Queue Callback Report. The usual reasons are no agent logged in to the queue, the call back hours, or an outbound route that cannot dial the number.') ?></li>
		<li><?php echo _('<b>No texts:</b> try Send a test text in Settings, and check that Send texts is on in the profile.') ?></li>
		<li><?php echo _('<b>One call, step by step:</b> <code>fwconsole opencallback trace &lt;id&gt;</code> with the ID from the report.') ?></li>
	</ul>

	<p><a href="<?php echo $guide ?>" target="_blank" rel="noopener" class="btn btn-default"><i class="fa fa-book"></i> <?php echo _('The full guide') ?></a></p>
</div>
