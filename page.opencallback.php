<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}
// Open Queue Callback: profiles and settings. License: GPLv3 or later, see LICENSE.
$ocb = FreePBX::Opencallback();
$request = $_REQUEST;
$view = !empty($request['view']) ? $request['view'] : '';
$heading = _('Open Queue Callback');
$usagehtml = '';
switch ($view) {
    case 'form':
        $profile = !empty($request['id']) ? $ocb->profile((int) $request['id']) : null;
        if ($profile) {
            $heading .= ': ' . htmlspecialchars($profile['name']);
            $usagehtml = FreePBX::View()->destinationUsage(opencallback_getdest($profile['id']));
        } else {
            $heading .= ': ' . _('New profile');
        }
        $content = load_view(__DIR__ . '/views/form.php', ['profile' => $profile, 'ocb' => $ocb]);
        break;
    case 'settings':
        $heading .= ': ' . _('Settings');
        $content = load_view(__DIR__ . '/views/settings.php', ['ocb' => $ocb]);
        break;
    case 'help':
        $heading .= ': ' . _('Help');
        $content = load_view(__DIR__ . '/views/help.php', []);
        break;
    default:
        $content = load_view(__DIR__ . '/views/grid.php', ['ocb' => $ocb]);
        break;
}
?>
<div class="container-fluid">
	<h1><?php echo $heading ?></h1>
	<?php echo $usagehtml ?>
	<div class="display full-border">
		<div class="row">
			<div class="col-sm-12">
				<div class="fpbx-container">
					<div class="display <?php echo $view !== '' ? 'full' : 'no' ?>-border">
						<?php echo $content ?>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>
