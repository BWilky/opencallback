<?php
// The report: saved places waiting, finished and failed call backs, and texts. License: GPLv3 or later, see LICENSE.
$tabs = ['pending' => _('Waiting'), 'success' => _('Reached an agent'), 'failed' => _('Not completed'), 'texts' => _('Texts')];
?>
<div class="nav-container">
	<div class="wrapper">
		<ul class="nav nav-tabs list" role="tablist">
			<?php $first = true; foreach ($tabs as $key => $label) { ?>
			<li role="presentation" data-name="ocbr-<?php echo $key ?>" class="<?php echo $first ? 'active' : 'change-tab' ?>">
				<a href="#ocbr-<?php echo $key ?>" aria-controls="ocbr-<?php echo $key ?>" role="tab" data-toggle="tab"><?php echo $label ?></a>
			</li>
			<?php $first = false; } ?>
		</ul>
	</div>
</div>
<div class="tab-content display">
	<?php foreach (['pending', 'success', 'failed'] as $i => $kind) { ?>
	<div role="tabpanel" id="ocbr-<?php echo $kind ?>" class="tab-pane <?php echo $i === 0 ? 'active' : '' ?>">
		<div id="toolbar-ocbr-<?php echo $kind ?>">
			<button type="button" class="btn btn-default ocb-refresh" data-table="#ocbr-table-<?php echo $kind ?>"><i class="fa fa-refresh"></i> <?php echo _('Refresh') ?></button>
			<?php if ($kind !== 'pending') { ?>
			<button type="button" class="btn btn-danger ocb-clear" data-kind="<?php echo $kind ?>"><i class="fa fa-trash"></i> <?php echo _('Clear this list') ?></button>
			<?php } ?>
		</div>
		<table id="ocbr-table-<?php echo $kind ?>" class="table table-striped ocb-report" data-toolbar="#toolbar-ocbr-<?php echo $kind ?>" data-escape="true" data-toggle="table" data-url="ajax.php?module=opencallback&amp;command=report&amp;kind=<?php echo $kind ?>" data-cache="false" data-pagination="true" data-page-size="25" data-search="true" data-show-columns="true">
			<thead>
				<tr>
					<th data-field="id" data-sortable="true">#</th>
					<th data-field="queue" data-sortable="true"><?php echo _('Queue') ?></th>
					<th data-field="number" data-sortable="true"><?php echo _('Callback Number') ?></th>
					<th data-field="name"><?php echo _('Name') ?></th>
					<th data-field="state" data-formatter="ocbState"><?php echo _('State') ?></th>
					<?php if ($kind === 'pending') { ?>
					<th data-field="position" data-sortable="true"><?php echo _('Place') ?></th>
					<?php } ?>
					<th data-field="joined" data-sortable="true"><?php echo _('Queue Entry time') ?></th>
					<th data-field="requested"><?php echo _('Asked at') ?></th>
					<th data-field="via" data-formatter="ocbVia"><?php echo _('Asked by') ?></th>
					<th data-field="attempts"><?php echo _('Tries') ?></th>
					<?php if ($kind === 'pending') { ?>
					<th data-field="next_try"><?php echo _('Next try') ?></th>
					<th data-field="hold_until"><?php echo _('Kept until') ?></th>
					<?php } else { ?>
					<th data-field="ended" data-sortable="true"><?php echo _('Ended') ?></th>
					<th data-field="<?php echo $kind === 'success' ? 'agent' : 'reason' ?>"><?php echo $kind === 'success' ? _('Agent') : _('Reason') ?></th>
					<?php } ?>
					<th data-field="id" data-formatter="<?php echo $kind === 'pending' ? 'ocbPendingActions' : 'ocbTraceAction' ?>"><?php echo _('Actions') ?></th>
				</tr>
			</thead>
		</table>
	</div>
	<?php } ?>
	<div role="tabpanel" id="ocbr-texts" class="tab-pane">
		<div id="toolbar-ocbr-texts">
			<button type="button" class="btn btn-default ocb-refresh" data-table="#ocbr-table-texts"><i class="fa fa-refresh"></i> <?php echo _('Refresh') ?></button>
		</div>
		<table id="ocbr-table-texts" class="table table-striped" data-toolbar="#toolbar-ocbr-texts" data-escape="true" data-toggle="table" data-url="ajax.php?module=opencallback&amp;command=report&amp;kind=texts" data-cache="false" data-pagination="true" data-page-size="25" data-search="true">
			<thead>
				<tr>
					<th data-field="at" data-sortable="true"><?php echo _('Time') ?></th>
					<th data-field="direction" data-formatter="ocbDirection"><?php echo _('Way') ?></th>
					<th data-field="number" data-sortable="true"><?php echo _('Number') ?></th>
					<th data-field="body"><?php echo _('Text') ?></th>
					<th data-field="status"><?php echo _('Result') ?></th>
					<th data-field="error"><?php echo _('Problem') ?></th>
				</tr>
			</thead>
		</table>
	</div>
</div>
<div class="modal fade" id="ocb-trace" tabindex="-1" role="dialog">
	<div class="modal-dialog modal-lg" role="document">
		<div class="modal-content">
			<div class="modal-header">
				<h4 class="modal-title"><?php echo _('What happened') ?></h4>
				<button type="button" class="close" data-dismiss="modal" aria-label="<?php echo _('Close') ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<div class="modal-body"><pre id="ocb-trace-body"></pre></div>
		</div>
	</div>
</div>
