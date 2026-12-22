<?php
namespace FreePBX\modules\Opencallback;

use FreePBX\modules\Backup as Base;

class Restore extends Base\RestoreBase
{
    public function runRestore()
    {
        $configs = $this->getConfigs();
        $db = $this->FreePBX->Database;
        if (isset($configs['profiles'])) {
            $db->query('DELETE FROM opencallback_config');
            $st = $db->prepare('INSERT INTO opencallback_config (id, name, settings) VALUES (?, ?, ?)');
            foreach ($configs['profiles'] as $r) {
                $st->execute([$r['id'], $r['name'], $r['settings']]);
            }
        }
        if (isset($configs['queues'])) {
            $db->query('DELETE FROM opencallback_queues');
            $st = $db->prepare('INSERT INTO opencallback_queues (queue, cbid) VALUES (?, ?)');
            foreach ($configs['queues'] as $r) {
                $st->execute([$r['queue'], $r['cbid']]);
            }
        }
        if (isset($configs['settings'])) {
            $st = $db->prepare('DELETE FROM opencallback_settings WHERE keyword = ?');
            $in = $db->prepare('INSERT INTO opencallback_settings (keyword, value) VALUES (?, ?)');
            foreach ($configs['settings'] as $r) {
                $st->execute([$r['keyword']]);
                $in->execute([$r['keyword'], $r['value']]);
            }
        }
    }

    public function processLegacy($pdo, $data, $tables, $unknownTables)
    {
        // There is no older version of this module to bring settings over from.
    }
}
