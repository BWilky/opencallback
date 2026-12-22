<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}
// Open Queue Callback: report. License: GPLv3 or later, see LICENSE.
?>
<div class="container-fluid">
	<h1><?php echo _('Open Queue Callback Report') ?></h1>
	<div class="display full-border">
		<div class="row">
			<div class="col-sm-12">
				<div class="fpbx-container">
					<div class="display no-border">
						<?php echo load_view(__DIR__ . '/views/report.php', ['ocb' => FreePBX::Opencallback()]) ?>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>
