<div id="toolbar-ocb-rnav">
	<a href="?display=opencallback" class="btn btn-default"><i class="fa fa-list"></i> <?php echo _('List profiles') ?></a>
	<a href="?display=opencallback&amp;view=form" class="btn btn-default"><i class="fa fa-plus"></i> <?php echo _('Add profile') ?></a>
	<a href="?display=opencallback&amp;view=settings" class="btn btn-default"><i class="fa fa-cog"></i> <?php echo _('Settings') ?></a>
	<a href="?display=opencallback&amp;view=help" class="btn btn-default"><i class="fa fa-question-circle"></i> <?php echo _('Help') ?></a>
</div>
<table id="ocb-rnav" data-escape="true" data-url="ajax.php?module=opencallback&amp;command=getJSON" data-cache="false" data-toolbar="#toolbar-ocb-rnav" data-toggle="table" data-search="true" class="table">
	<thead>
		<tr>
			<th data-field="name" data-sortable="true"><?php echo _('Profile') ?></th>
		</tr>
	</thead>
</table>
