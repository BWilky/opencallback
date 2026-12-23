<?php
/**
 * Open Queue Callback: the hooks FreePBX looks up by function name (destinations).
 */
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

/**
 * The destinations this module offers: one per profile (ask for a call back), and one per watched
 * queue that sends a call to the front of that queue.
 */
function opencallback_destinations()
{
    $out = [];
    $module = \FreePBX::Opencallback();
    foreach ($module->profiles() as $p) {
        $out[] = ['destination' => 'opencallback,' . $p['id'] . ',1', 'description' => $p['name'],
            'category' => _('Open Queue Callback'), 'id' => 'opencallback'];
    }
    foreach ($module->frontQueues() as $queue => $name) {
        $out[] = ['destination' => 'ocb-front,' . $queue . ',1',
            'description' => sprintf(_('Front of queue %s'), $queue . ($name !== '' ? ' (' . $name . ')' : '')),
            'category' => _('Open Queue Callback: front of the queue'), 'id' => 'opencallback'];
    }
    return $out;
}

function opencallback_getdest($id)
{
    return ['opencallback,' . $id . ',1'];
}

function opencallback_getdestinfo($dest)
{
    if (strncmp(trim((string) $dest), 'ocb-front,', 10) === 0) {
        $queue = explode(',', trim((string) $dest))[1] ?? '';
        if (!array_key_exists($queue, \FreePBX::Opencallback()->frontQueues())) {
            return [];
        }
        return ['description' => sprintf(_('Open Queue Callback: front of queue %s'), $queue),
            'edit_url' => 'config.php?display=opencallback'];
    }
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
