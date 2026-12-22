<?php
// The list of profiles, with the state of the service above it.
$status = $ocb->daemonStatus();
?>
<div id="ocb-status" class="alert <?php echo $status['running'] && $status['asterisk'] ? 'alert-success' : 'alert-danger' ?>">
	<?php if ($status['running'] && $status['asterisk']) { ?>
		<i class="fa fa-check"></i>
		<?php echo sprintf(_('The service is running (since %s). Saved places waiting: %s. Texts today: %s sent, %s not sent.'),
			htmlspecialchars($status['since']), (int) $status['pending'], (int) $status['texts_today']['sent'], (int) $status['texts_today']['failed']) ?>
	<?php } elseif ($status['running']) { ?>
		<i class="fa fa-exclamation-triangle"></i>
		<?php echo _('The service is running but is not connected to Asterisk. No call backs or texts will go out until it is.') ?>
	<?php } else { ?>
		<i class="fa fa-exclamation-triangle"></i>
		<?php echo _('The service is not running, so callers are not offered call backs and no texts go out.') ?>
		<button type="button" class="btn btn-default btn-sm" id="ocb-service"><?php echo _('Start it') ?></button>
	<?php } ?>
</div>
<div id="toolbar-ocb-grid">
	<a href="config.php?display=opencallback&amp;view=form" class="btn btn-primary"><i class="fa fa-plus"></i> <?php echo _('Add profile') ?></a>
	<a href="config.php?display=opencallback&amp;view=settings" class="btn btn-default"><i class="fa fa-cog"></i> <?php echo _('Settings') ?></a>
	<a href="config.php?display=opencallbackreport" class="btn btn-default"><i class="fa fa-table"></i> <?php echo _('Report') ?></a>
	<a href="config.php?display=opencallback&amp;view=help" class="btn btn-default"><i class="fa fa-question-circle"></i> <?php echo _('Help') ?></a>
</div>
<table data-toolbar="#toolbar-ocb-grid" data-escape="true" data-toggle="table" data-url="ajax.php?module=opencallback&amp;command=getJSON" data-cache="false" data-pagination="true" data-search="true" id="ocb-grid" class="table table-striped">
	<thead>
		<tr>
			<th data-sortable="true" data-field="name"><?php echo _('Profile') ?></th>
			<th data-sortable="true" data-field="queues"><?php echo _('Queues') ?></th>
			<th data-field="texts"><?php echo _('Texts') ?></th>
			<th data-field="rescue"><?php echo _('Lost calls') ?></th>
			<th data-field="pending"><?php echo _('Call backs waiting') ?></th>
			<th data-field="id" data-formatter="ocbActions"><?php echo _('Actions') ?></th>
		</tr>
	</thead>
</table>
