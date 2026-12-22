<?php
/**
 * Open Queue Callback: the hooks FreePBX looks up by function name (destinations).
 */
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

/** The destinations this module offers: one per profile. */
function opencallback_destinations()
{
    $out = [];
    foreach (\FreePBX::Opencallback()->profiles() as $p) {
        $out[] = ['destination' => 'opencallback,' . $p['id'] . ',1', 'description' => $p['name'],
            'category' => _('Open Queue Callback'), 'id' => 'opencallback'];
    }
    return $out;
}

function opencallback_getdest($id)
{
    return ['opencallback,' . $id . ',1'];
}

function opencallback_getdestinfo($dest)
{
    if (strncmp(trim((string) $dest), 'opencallback,', 13) !== 0) {
        return false;
    }
    $parts = explode(',', $dest);
    $p = \FreePBX::Opencallback()->profile((int) $parts[1]);
    if (!$p) {
        return [];
    }
    return ['description' => sprintf(_('Open Queue Callback: %s'), $p['name']),
        'edit_url' => 'config.php?display=opencallback&view=form&id=' . urlencode($p['id'])];
}
