<?php
namespace FreePBX\modules\Opencallback;

use FreePBX\modules\Backup as Base;

/**
 * What a FreePBX backup keeps of this module: the profiles, which queues use them, and the
 * settings (the text provider's secrets included, like trunk passwords are). Call history is not kept.
 */
class Backup extends Base\BackupBase
{
    public function runBackup($id, $transaction)
    {
        $this->addDependency('queues');
        $this->addDependency('recordings');
        $db = $this->FreePBX->Database;
        $this->addConfigs([
            'profiles' => $db->query('SELECT id, name, settings FROM opencallback_config')->fetchAll(\PDO::FETCH_ASSOC),
            'queues' => $db->query('SELECT queue, cbid FROM opencallback_queues')->fetchAll(\PDO::FETCH_ASSOC),
            'settings' => $db->query("SELECT keyword, value FROM opencallback_settings WHERE keyword NOT LIKE 'daemon\\_%'")
                ->fetchAll(\PDO::FETCH_ASSOC),
        ]);
    }
}
