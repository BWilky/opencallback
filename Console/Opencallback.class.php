<?php
namespace FreePBX\Console\Command;

use FreePBX\modules\Opencallback\CommandClient;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * fwconsole opencallback <start|stop|restart|status|daemon|list|trace|cancel|callnow|text|reply|hello|line|move|put>
 */
class Opencallback extends Command
{
    protected function configure()
    {
        $this->setName('opencallback')
            ->setDescription(_('Open Queue Callback: the service and its call backs'))
            ->setDefinition([
                new InputArgument('action', InputArgument::OPTIONAL,
                    'start | stop | restart | status | daemon | list | trace | cancel | callnow | text | reply | hello | line | move | put',
                    'status'),
                new InputArgument('args', InputArgument::IS_ARRAY, 'trace/cancel/callnow <id>; text <number>; reply <number> <words>; '
                    . 'line <queue>; move <call id> <front|old|place> [name]; put <channel> <queue> <front|old|place> [name]'),
                new InputOption('queue', null, InputOption::VALUE_REQUIRED, _('list: only this queue')),
                new InputOption('all', null, InputOption::VALUE_NONE, _('list: every call, not just saved places')),
            ]);
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $module = \FreePBX::create()->Opencallback;
        $store = $module->store();
        $args = $input->getArgument('args');
        switch ($input->getArgument('action')) {
            case 'daemon':
                // Runs in the foreground until stopped; "start" puts it in the background.
                if (!$module->lockDaemon()) {
                    $output->writeln('<error>' . _('The service is already running.') . '</error>');
                    return 1;
                }
                global $amp_conf;
                $daemon = new \FreePBX\modules\Opencallback\Daemon($amp_conf, '');
                $daemon->run();
                return 0;
            case 'start':
                $pid = $module->startDaemon();
                $output->writeln($pid ? sprintf(_('Running, PID %s'), $pid) : '<error>' . _('It did not start; see ') . $module->logFile() . '</error>');
                return $pid ? 0 : 1;
            case 'stop':
                $module->stopDaemon();
                $output->writeln(_('Stopped'));
                return 0;
            case 'restart':
                $module->stopDaemon();
                $pid = $module->startDaemon();
                $output->writeln($pid ? sprintf(_('Running, PID %s'), $pid) : '<error>' . _('It did not start; see ') . $module->logFile() . '</error>');
                return $pid ? 0 : 1;
            case 'status':
                $s = $module->daemonStatus();
                $output->writeln(sprintf(_('Service: %s'), $s['running'] ? sprintf(_('running since %s (PID %s)'), $s['since'], $s['pid']) : _('NOT running')));
                $output->writeln(sprintf(_('Asterisk: %s'), $s['asterisk'] ? _('connected') : _('not connected')));
                $output->writeln(sprintf(_('Saved places waiting: %s'), $s['pending']));
                $output->writeln(sprintf(_('Texts today: %s sent, %s not sent'), $s['texts_today']['sent'], $s['texts_today']['failed']));
                return $s['running'] ? 0 : 1;
            case 'list':
                $rows = [];
                $calls = $input->getOption('all') ? $store->activeCalls() : $store->report('pending');
                foreach ($calls as $c) {
                    if ($input->getOption('queue') && $c['queue'] !== (string) $input->getOption('queue')) {
                        continue;
                    }
                    $rows[] = [$c['id'], $c['queue'], $c['state'], $c['position'], $c['dial'] !== '' ? $c['dial'] : $c['cidnum'],
                        date('H:i:s', $c['joined_at']), $c['attempts'], (string) $c['requested_via']];
                }
                $table = new Table($output);
                $table->setHeaders([_('ID'), _('Queue'), _('State'), _('Place'), _('Number'), _('Joined'), _('Tries'), _('Asked by')]);
                $table->setRows($rows);
                $table->render();
                return 0;
            case 'trace':
                $id = (int) ($args[0] ?? 0);
                $call = $store->call($id);
                if (!$call) {
                    $output->writeln('<error>' . _('No such call.') . '</error>');
                    return 1;
                }
                $output->writeln(sprintf('#%s  queue %s  %s  %s  place %s', $call['id'], $call['queue'], $call['state'],
                    $call['dial'] !== '' ? $call['dial'] : $call['cidnum'], $call['position']));
                foreach ($store->eventsForCall($id) as $e) {
                    $output->writeln('  ' . date('Y-m-d H:i:s', $e['at']) . '  ' . str_pad($e['event'], 12) . ' ' . $e['detail']);
                }
                foreach ($store->textsForCall($id) as $t) {
                    $output->writeln('  ' . date('Y-m-d H:i:s', $t['at']) . '  text ' . $t['direction'] . ' [' . $t['status'] . '] ' . $t['body']);
                }
                return 0;
            case 'cancel':
                $ok = $module->cancelCall((int) ($args[0] ?? 0));
                $output->writeln($ok ? _('Cancelled') : '<error>' . _('Nothing to cancel with that id.') . '</error>');
                return $ok ? 0 : 1;
            case 'callnow':
                $ok = $module->callNow((int) ($args[0] ?? 0));
                $output->writeln($ok ? _('Will be called in a moment') : '<error>' . _('No saved place with that id.') . '</error>');
                return $ok ? 0 : 1;
            case 'text':
                list($ok, $message) = $module->sendTestText((string) ($args[0] ?? ''));
                $output->writeln($ok ? $message : '<error>' . $message . '</error>');
                return $ok ? 0 : 1;
            case 'reply':
                // Hand the service a text as if a caller had sent it: for trying things out.
                $from = (string) ($args[0] ?? '');
                $body = implode(' ', array_slice($args, 1));
                if ($from === '' || $body === '') {
                    $output->writeln('<error>fwconsole opencallback reply <number> <words></error>');
                    return 1;
                }
                $store->inboxAdd('manual-' . uniqid(), $from, '', $body, time());
                $output->writeln(_('Handed to the service'));
                return 0;
            case 'hello':
                $r = $this->ask($output, ['Do' => 'hello']);
                if (!$r) {
                    return 1;
                }
                $r = $r['result'];
                $output->writeln(sprintf(_('Open Queue Callback %s'), $r['Version'] ?? ''));
                $output->writeln(sprintf(_('Commands from other programs: %s'), ($r['Commands'] ?? '') === '1' ? _('on') : _('off')));
                $output->writeln(sprintf(_('Moving a waiting caller: %s (Asterisk %s)'),
                    ($r['Moves'] ?? '') === '1' ? _('supported') : _('not supported'), $r['Asterisk'] ?? '?'));
                $output->writeln(sprintf(_('Queues: %s'), ($r['Queues'] ?? '') !== '' ? $r['Queues'] : _('none')));
                return 0;
            case 'line':
                if (($args[0] ?? '') === '') {
                    $output->writeln('<error>fwconsole opencallback line <queue></error>');
                    return 1;
                }
                $r = $this->ask($output, ['Do' => 'line', 'Queue' => (string) $args[0]]);
                if (!$r) {
                    return 1;
                }
                $rows = [];
                foreach ($r['entries'] as $e) {
                    $rows[] = [$e['Place'] ?? '', $e['Call'] ?? '', $e['State'] ?? '', $e['Number'] ?? '', $e['Name'] ?? '',
                        !empty($e['Joined']) ? date('H:i:s', (int) $e['Joined']) : '', $e['Priority'] ?? '', $e['OldPlace'] ?? ''];
                }
                $table = new Table($output);
                $table->setHeaders([_('Place'), _('Call'), _('State'), _('Number'), _('Name'), _('Joined'), _('Priority'), _('Old place')]);
                $table->setRows($rows);
                $table->render();
                return 0;
            case 'move':
                $call = $store->call((int) ($args[0] ?? 0));
                if (!$call || ($args[1] ?? '') === '') {
                    $output->writeln('<error>' . ($call ? 'fwconsole opencallback move <call id> <front|old|place> [name]' : _('No such call.')) . '</error>');
                    return 1;
                }
                $r = $this->ask($output, ['Do' => 'move', 'Queue' => $call['queue'], 'Call' => (string) $call['id'],
                    'Place' => (string) $args[1], 'By' => self::name($args, 2)]);
                if (!$r) {
                    return 1;
                }
                $output->writeln(sprintf(_('Moved from place %s to place %s.'), $r['result']['From'] ?? '?', $r['result']['Place'] ?? '?'));
                return 0;
            case 'put':
                if (count($args) < 3) {
                    $output->writeln('<error>fwconsole opencallback put <channel> <queue> <front|old|place> [name]</error>');
                    return 1;
                }
                $r = $this->ask($output, ['Do' => 'put', 'Queue' => (string) $args[1], 'Channel' => (string) $args[0],
                    'Place' => (string) $args[2], 'By' => self::name($args, 3)]);
                if (!$r) {
                    return 1;
                }
                $output->writeln(sprintf(($r['result']['Joined'] ?? '1') === '0' ? _('On its way in, to place %s.') : _('Put in at place %s.'),
                    $r['result']['Place'] ?? '?'));
                return 0;
        }
        $output->writeln('<error>' . _('Unknown action. Try: fwconsole opencallback --help') . '</error>');
        return 1;
    }

    /** The name a command is recorded under: the words after its other arguments. */
    private static function name(array $args, $from)
    {
        $name = trim(implode(' ', array_slice($args, $from)));
        return $name !== '' ? $name : 'command line';
    }

    /**
     * Send a command to the service, as any other program would, and wait for its answer.
     *
     * @return array|null result and entries when the answer was "ok"; otherwise the reason is printed
     */
    private function ask(OutputInterface $output, array $fields)
    {
        global $amp_conf;
        $ami = new \FreePBX\modules\Opencallback\Ami($amp_conf['ASTMANAGERHOST'] ?? '127.0.0.1', $amp_conf['ASTMANAGERPORT'] ?? 5038,
            $amp_conf['AMPMGRUSER'], $amp_conf['AMPMGRPASS']);
        if (!$ami->connect(CommandClient::FILTERS)) {
            $output->writeln('<error>' . sprintf(_('Asterisk: %s'), $ami->error) . '</error>');
            return null;
        }
        // Commands are worked on one at a time, and one that puts a call in can take four seconds.
        $answer = CommandClient::ask($ami, $fields, 10.0);
        $ami->close();
        if (!$answer['result']) {
            $output->writeln('<error>' . _('No answer. Is the service running? Try: fwconsole opencallback status') . '</error>');
            return null;
        }
        if (($answer['result']['Ok'] ?? '') !== '1') {
            $output->writeln('<error>' . CommandClient::explain($answer['result']['Error'] ?? '') . '</error>');
            return null;
        }
        return $answer;
    }
}
