<?php
namespace FreePBX\modules\Opencallback;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs every minute: starts the service again if it has stopped.
 */
class Job implements \FreePBX\Job\TaskInterface
{
    public static function run(InputInterface $input, OutputInterface $output)
    {
        $module = \FreePBX::Opencallback();
        if (!$module->daemonPid()) {
            $pid = $module->startDaemon();
            $output->writeln($pid ? 'Open Queue Callback service started, PID ' . $pid : 'Open Queue Callback service did not start');
        }
        return true;
    }
}
