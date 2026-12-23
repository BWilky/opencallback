<?php
namespace FreePBX\modules\Opencallback;

/**
 * Commands from other programs: move a caller in a queue's line, put a live call into it, list
 * the line. This is the ability only. Who may send commands, and any screen for it, belong to the
 * program that sends them.
 *
 * A command arrives as a user event over the Asterisk Manager Interface and is answered with one:
 *
 *   UserEvent: OpenCallback                 UserEvent: OpenCallbackResult
 *   Do: hello | line | move | put           Ref, Do, Queue (as sent)
 *   Ref: <anything; echoed back>            Ok: 1 | 0
 *   Queue: <queue number>                   Error: <a short code, when Ok is 0>
 *   Call: <call id>  or  Uniqueid: ...      ...
 *   Channel: <channel name>   (put)
 *   Place: front | old | <number>
 *   By: <a name for the record>
 *
 * Commands wait in one list and are worked on one at a time, in the order they came: each needs
 * a fresh picture of the queue before it is planned and another before it is answered.
 */
class Moves extends Calls
{
    /** More waiting commands than this are refused. */
    const MAX_WAITING = 20;
    /** A command that is not finished this long after its turn came is given up on. */
    const DEADLINE_SECONDS = 4;

    private $engine;
    private $pbx;
    private $version;
    private $logger;
    /** the phone system's version, as it reports it */
    private $asterisk = '';
    /** commands waiting, first in first out; the first is the one being worked on */
    private $waiting = [];
    private $seq = 0;

    public function __construct(Store $store, Engine $engine, QueueControlInterface $pbx, ClockInterface $clock, $version = '',
        ?callable $logger = null)
    {
        parent::__construct($store, $clock);
        $this->engine = $engine;
        $this->pbx = $pbx;
        $this->version = (string) $version;
        $this->logger = $logger;
    }

    private function log($message)
    {
        if ($this->logger) {
            call_user_func($this->logger, $message);
        }
    }

    /**
     * Whether this Asterisk can move a caller within a queue without taking them out: the
     * "Immediate" option of QueueChangePriorityCaller, which came with 18.20, 20.5 and 21
     * (certified 18.9-cert8 and 20.7-cert1). Asterisk 16 and 19 never got it.
     */
    public static function canReseat($version)
    {
        $v = trim((string) $version);
        $certified = (bool) preg_match('/^certified[\/-]/i', $v);
        if ($certified) {
            $v = preg_replace('/^certified[\/-]/i', '', $v);
        }
        if (!preg_match('/^(\d+)\.(\d+)/', $v, $m)) {
            return false;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];
        if ($major >= 21) {
            return true;
        }
        if ($certified) {
            if ($major === 20) {
                return $minor >= 7;
            }
            if ($major === 18 && $minor === 9) {
                return preg_match('/-cert(\d+)/', $v, $c) && (int) $c[1] >= 8;
            }
            return $major === 18 && $minor > 9;
        }
        return ($major === 20 && $minor >= 5) || ($major === 18 && $minor >= 20);
    }

    /** The phone system's version, learned when the service connects to it. */
    public function setAsterisk($version)
    {
        $this->asterisk = trim((string) $version);
    }

    private function on()
    {
        return $this->store->setting('commands', '0') === '1';
    }

    // ---- commands come in -------------------------------------------------------------------

    /**
     * Run one of the entry points. A fault in here must never reach the service's loop, where it
     * would cost the queue news read in the same batch. The command being worked on is answered
     * "error" and dropped; a lost database connection is the one thing passed on, for the service
     * to reconnect.
     */
    private function guard(callable $work, $aboutFirst = true)
    {
        try {
            $work();
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->log('commands: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            if ($aboutFirst && $this->waiting) {
                try {
                    $this->finish('error');
                } catch (\PDOException $x) {
                    throw $x;
                } catch (\Throwable $x) {
                    $this->waiting = [];
                }
            }
        }
    }

    /** A "UserEvent: OpenCallback" message. Field names are matched whatever their letter case. */
    public function onCommand(array $fields)
    {
        $this->guard(function () use ($fields) {
            $this->take($fields);
        }, false);
    }

    private function take(array $fields)
    {
        $f = array_change_key_case($fields, CASE_LOWER);
        $text = function ($key) use ($f) {
            return trim((string) ($f[$key] ?? ''));
        };
        $cmd = ['do' => strtolower($text('do')), 'ref' => $text('ref'), 'queue' => $text('queue'), 'by' => self::cleanName($text('by'))];
        if ($cmd['do'] === 'hello') {
            $this->answer($cmd, null, ['Version' => $this->version, 'Commands' => $this->on() ? '1' : '0',
                'Moves' => self::canReseat($this->asterisk) ? '1' : '0', 'Asterisk' => $this->asterisk,
                'Queues' => implode(',', array_keys($this->store->watchedQueues()))]);
            return;
        }
        if (!in_array($cmd['do'], ['line', 'move', 'put'], true)) {
            $this->answer($cmd, 'bad_request');
            return;
        }
        if (!$this->on()) {
            $this->answer($cmd, 'off');
            return;
        }
        if ($cmd['queue'] === '') {
            $this->answer($cmd, 'bad_request');
            return;
        }
        if (!array_key_exists($cmd['queue'], $this->store->watchedQueues())) {
            $this->answer($cmd, 'queue_not_watched');
            return;
        }
        if ($cmd['do'] !== 'line') {
            // An id too long to be one names no call (-1); it is never cut down to another call's.
            $cmd['call'] = ctype_digit($text('call')) ? (strlen(ltrim($text('call'), '0')) > 9 ? -1 : (int) $text('call')) : 0;
            $cmd['uniqueid'] = $text('uniqueid');
            $cmd['channel'] = substr(preg_replace('/[^A-Za-z0-9_.@\/;:+=-]/', '', $text('channel')), 0, 100);
            $missing = $cmd['do'] === 'move' ? (!$cmd['call'] && $cmd['uniqueid'] === '') : $cmd['channel'] === '';
            if ($missing) {
                $this->answer($cmd, 'bad_request');
                return;
            }
            $cmd['place'] = self::place($text('place'));
            if ($cmd['place'] === null) {
                $this->answer($cmd, 'bad_place');
                return;
            }
        }
        if (count($this->waiting) >= self::MAX_WAITING) {
            $this->answer($cmd, 'busy');
            return;
        }
        $cmd['n'] = ++$this->seq;
        $cmd['stage'] = 'new';
        $this->waiting[] = $cmd;
        if (count($this->waiting) === 1) {
            $this->start();
        }
    }

    /** @return string|int|null "front", "old", a place of 1 or more, or null for anything else */
    private static function place($text)
    {
        $t = strtolower($text);
        if ($t === 'front' || $t === 'old') {
            return $t;
        }
        if ($t === '' || !ctype_digit($t)) {
            return null;
        }
        // A number too long to hold is simply far past the end of any line.
        $n = strlen(ltrim($t, '0')) > 9 ? 999999999 : (int) $t;
        return $n >= 1 ? $n : null;
    }

    /** Send a command's answer. */
    private function answer(array $cmd, $error = null, array $more = [])
    {
        $fields = ['Ref' => $cmd['ref'], 'Do' => $cmd['do'], 'Queue' => $cmd['queue'], 'Ok' => $error === null ? '1' : '0'];
        if ($error !== null) {
            $fields['Error'] = $error;
        }
        foreach ($more as $key => $value) {
            $fields[$key] = (string) $value;
        }
        if (isset($more['Call']) || isset($more['Channel'])) {
            // An answer about a call names who asked, as it will stand in the call's history.
            $fields['By'] = $cmd['by'];
        }
        $this->pbx->emit('OpenCallbackResult', $fields);
    }

    // ---- one command at a time --------------------------------------------------------------

    /** Begin work on the first waiting command. */
    private function start()
    {
        $cmd = $this->waiting[0];
        $this->waiting[0]['started'] = $this->clock->now();
        if ($cmd['do'] === 'put') {
            // First whether the channel exists, and whose call it is.
            $this->waiting[0]['stage'] = 'who';
            $sent = $this->pbx->getVar($cmd['channel'], 'CALLERID(num)', $cmd['n'] . '-who');
        } else {
            $this->waiting[0]['stage'] = 'plan';
            $sent = $this->pbx->refresh();
        }
        if (!$sent) {
            $this->reset();
        }
    }

    /** Ask for the picture the command's next stage needs. */
    private function await($stage)
    {
        $this->waiting[0]['stage'] = $stage;
        if (!$this->pbx->refresh()) {
            $this->reset();
        }
    }

    /** Answer the command being worked on and begin the next. */
    private function finish($error = null, array $more = [])
    {
        $cmd = array_shift($this->waiting);
        if ($cmd['do'] === 'put' && !empty($cmd['moving']) && isset($more['Call'])) {
            // It was waiting in the queue already and was moved.
            $more = ['Channel' => $cmd['channel']] + $more + ['Joined' => '1'];
        }
        $this->answer($cmd, $error, $more);
        if ($this->waiting) {
            $this->start();
        }
    }

    /**
     * A full picture of the queues: queue => callers, as Engine::syncQueue() takes them. To be
     * called after the engine has had the same picture, so every caller in it has a record.
     */
    public function onPicture(array $queues)
    {
        $this->guard(function () use ($queues) {
            $this->picture($queues);
        });
    }

    private function picture(array $queues)
    {
        if (!$this->waiting || !in_array($this->waiting[0]['stage'], ['plan', 'verify'], true)) {
            return;
        }
        $cmd = $this->waiting[0];
        if (!isset($queues[$cmd['queue']])) {
            $this->finish('no_queue');
            return;
        }
        $callers = $queues[$cmd['queue']];
        if ($cmd['do'] === 'line') {
            $this->listLine($cmd, $callers);
        } elseif ($cmd['do'] === 'move' || !empty($cmd['moving'])) {
            $cmd['stage'] === 'plan' ? $this->planMove($callers) : $this->checkMove($callers);
        } else {
            $cmd['stage'] === 'plan' ? $this->planPut($callers, $queues) : $this->checkPut($callers);
        }
    }

    /** The answer to a request made with a tag: "<command number>-<step>". */
    public function onReply($tag, $ok, $text = '')
    {
        $this->guard(function () use ($tag, $ok, $text) {
            $this->reply($tag, $ok, $text);
        });
    }

    private function reply($tag, $ok, $text)
    {
        $parts = explode('-', (string) $tag, 2);
        if (!$this->waiting || count($parts) < 2 || (int) $parts[0] !== $this->waiting[0]['n']) {
            return;
        }
        $step = $parts[1];
        if ($step === 'who') {
            if ($this->waiting[0]['stage'] !== 'who') {
                return;
            }
            if (!$ok) {
                $this->finish('no_channel', ['Channel' => $this->waiting[0]['channel']]);
                return;
            }
            $this->waiting[0]['cid'] = (string) $text;
            $this->await('plan');
        } elseif (!$ok && $step === 'own') {
            // The caller being moved was not re-seated. The next picture shows where they are.
            $this->waiting[0]['refused'] = true;
        } elseif (!$ok && $step[0] !== 'r') {
            // The call being put in could not be marked or sent on: its channel has gone.
            $this->waiting[0]['lost'] = true;
        }
        // A caller who only had to make room and could not be re-seated has left the queue.
    }

    /** Is the command being worked on a call on its way into the queue? */
    private function arriving()
    {
        $cmd = $this->waiting ? $this->waiting[0] : null;
        return $cmd && $cmd['do'] === 'put' && $cmd['stage'] === 'verify' && empty($cmd['moving']);
    }

    /** A caller joined a queue. */
    public function onJoin($queue, $channel)
    {
        $this->guard(function () use ($queue, $channel) {
            if ($this->arriving() && $this->waiting[0]['queue'] === (string) $queue && $this->waiting[0]['channel'] === (string) $channel
                && !$this->pbx->refresh()) {
                $this->reset();
            }
        });
    }

    /** Run every round: gives up on a command that has waited too long. */
    public function tick()
    {
        $this->guard(function () {
            $this->giveUp();
        });
    }

    private function giveUp()
    {
        if (!$this->waiting || $this->clock->now() - $this->waiting[0]['started'] < self::DEADLINE_SECONDS) {
            return;
        }
        $cmd = $this->waiting[0];
        if ($this->arriving() && empty($cmd['lost'])) {
            // Sent on its way but not in the queue yet: a join message may be playing.
            $more = ['Channel' => $cmd['channel'], 'Place' => $cmd['planned'], 'Joined' => '0'];
            $this->finish(null, $cmd['old'] ? $more + ['Old' => $cmd['old']] : $more);
            return;
        }
        if ($cmd['stage'] === 'verify' && isset($cmd['id'])) {
            // The changes were asked for but what came of them was never seen: say so in the history.
            $this->store->event($cmd['id'], 'moved', 'asked to go from place ' . $cmd['from'] . ' to place ' . $cmd['planned']
                . ($cmd['by'] !== '' ? ' by ' . $cmd['by'] : '') . '; not confirmed');
        }
        $this->finish('timeout');
    }

    /** The link to the phone system was lost: answers could not be sent, so forget what was waiting. */
    public function reset()
    {
        if ($this->waiting) {
            $this->log('commands: ' . count($this->waiting) . ' waiting dropped, the link to the phone system was lost');
        }
        $this->waiting = [];
    }

    // ---- move -------------------------------------------------------------------------------

    private static function rowOf(array $rows, $id)
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** What every answer about a call says of it. */
    private static function about(array $call, $onLine)
    {
        return ['Call' => $call['id'], 'Uniqueid' => $onLine ? $call['live_uniqueid'] : ''];
    }

    /**
     * Carry out a plan's changes, in its order: a caller on the line is re-seated by the phone
     * system and their new priority saved at once; a saved place only has its priority saved.
     *
     * @param mixed $moved the entry the command is about; its own re-seat is the one whose refusal matters
     * @return bool false, with nothing changed, when a caller would have to be re-seated and this Asterisk cannot
     */
    private function apply(array $cmd, array $changes, array $rows, array $channels, $moved = null)
    {
        foreach ($changes as $change) {
            if (self::rowOf($rows, $change['id'])['real'] && !self::canReseat($this->asterisk)) {
                return false;
            }
        }
        foreach ($changes as $i => $change) {
            $row = self::rowOf($rows, $change['id']);
            $call = $row['call'];
            if ($row['real']) {
                $channel = ($channels[$call['live_uniqueid']] ?? '') !== '' ? $channels[$call['live_uniqueid']] : $call['channel'];
                $this->pbx->reseat($cmd['queue'], $channel, $change['prio'], $cmd['n'] . ($change['id'] === $moved ? '-own' : '-r' . $i));
                $this->engine->notePriority($call['live_uniqueid'], $change['prio']);
            }
            $this->store->updateCall($call['id'], ['priority' => $change['prio']]);
        }
        return true;
    }

    /** First picture: find the call, work out the changes and make them. */
    private function planMove(array $callers)
    {
        $cmd = $this->waiting[0];
        list($present, $channels) = self::present($callers);
        $call = $cmd['call'] ? $this->store->call($cmd['call']) : $this->store->callByLive($cmd['uniqueid']);
        if (!$call || $call['queue'] !== $cmd['queue']) {
            $this->finish('no_such_call');
            return;
        }
        $entries = $this->lineEntries($cmd['queue'], $present);
        $rows = self::rowsOf($entries);
        $row = self::rowOf($rows, $call['id']);
        if (!$row) {
            // Answered, or hung up, since the command was sent.
            $this->finish('gone', self::about($call, false));
            return;
        }
        $about = self::about($call, $row['real']) + ['From' => $row['place']];
        $target = $cmd['place'];
        if ($target === 'old') {
            $old = $this->oldCall($call['number'], $cmd['queue'], $call['id']);
            if (!$old) {
                $this->finish('no_old_place', $about);
                return;
            }
            $target = $this->oldPlace($old, $entries, $call['id']);
            $about['Old'] = $old['id'];
        }
        $plan = MovePlan::plan($rows, $call['id'], $target);
        if (!$this->apply($cmd, $plan['changes'], $rows, $channels, $call['id'])) {
            $this->finish('unsupported', $about);
            return;
        }
        if (!$plan['changes']) {
            $this->finish(null, $about + ['Place' => $row['place']]);
            return;
        }
        $this->waiting[0] = ['id' => $call['id'], 'from' => $row['place'], 'planned' => $plan['place'], 'old' => $about['Old'] ?? null] + $cmd;
        $this->engine->distrust($cmd['queue']);
        $this->await('verify');
    }

    /**
     * Save everyone's place as a picture shows it. The service does this every round anyway, but
     * the phone-menu steps read places from the records, and must not find last second's.
     */
    private function savePlaces(array $rows)
    {
        foreach ($rows as $row) {
            if ($row['call']['position'] !== $row['place']) {
                $this->store->setPosition($row['id'], $row['place'], $row['call']['first_position'] === null);
            }
        }
    }

    /** Next picture: answer with the place the call really has. */
    private function checkMove(array $callers)
    {
        $cmd = $this->waiting[0];
        list($present) = self::present($callers);
        $call = $this->store->call($cmd['id']);
        $rows = $this->lineRows($cmd['queue'], $present);
        $this->savePlaces($rows);
        $row = self::rowOf($rows, $cmd['id']);
        if (!$call || !$row) {
            $this->finish('gone', $call ? self::about($call, false) : []);
            return;
        }
        $about = self::about($call, $row['real']) + ['From' => $cmd['from'], 'Place' => $row['place']];
        if ($cmd['old']) {
            $about['Old'] = $cmd['old'];
        }
        if (!empty($cmd['refused'])) {
            $this->finish('refused', $about);
            return;
        }
        if ($row['place'] !== $cmd['from']) {
            $this->store->event($call['id'], 'moved', 'from place ' . $cmd['from'] . ' to place ' . $row['place']
                . ($cmd['by'] !== '' ? ' by ' . $cmd['by'] : '') . ($cmd['old'] ? '; their old place, from call ' . $cmd['old'] : ''));
        }
        $this->finish(null, $about);
    }

    // ---- put --------------------------------------------------------------------------------

    /** The picture after the channel was found: make room, mark the call and send it into the queue. */
    private function planPut(array $callers, array $queues)
    {
        $cmd = $this->waiting[0];
        list($present, $channels) = self::present($callers);
        $waiting = array_search($cmd['channel'], $channels, true);
        if ($waiting !== false) {
            // Already waiting in this queue: this is a move.
            $this->waiting[0] = ['moving' => true, 'call' => 0, 'uniqueid' => (string) $waiting] + $cmd;
            $this->planMove($callers);
            return;
        }
        $about = ['Channel' => $cmd['channel']];
        foreach ($queues as $queue => $others) {
            foreach ((string) $queue === $cmd['queue'] ? [] : $others as $c) {
                if (($c['channel'] ?? '') === $cmd['channel']) {
                    // Taking it out of that queue would be logged there as a hang-up, and could set
                    // off that queue's lost-call text. Queue-to-queue moves are not what this is for.
                    $this->finish('in_other_queue', $about);
                    return;
                }
            }
        }
        $linked = $this->store->queueProfile($cmd['queue']);
        $number = Phone::e164($cmd['cid'], $linked ? $linked['country'] : $this->store->setting('country', 'US'));
        $entries = $this->lineEntries($cmd['queue'], $present);
        $rows = self::rowsOf($entries);
        // A saved place this caller has here is taken up when they get in, so it is what is moved.
        $saved = $this->savedPlace($number, $cmd['queue']);
        $target = $cmd['place'];
        if ($target === 'old') {
            $old = $this->oldCall($number, $cmd['queue'], $saved ? $saved['id'] : 0);
            if ($old) {
                $target = $this->oldPlace($old, $entries, $saved ? $saved['id'] : null);
                $about['Old'] = $old['id'];
            } elseif ($saved) {
                // Their place is still being kept: that is where they were.
                $target = self::rowOf($rows, $saved['id'])['place'];
            } else {
                $this->finish('no_old_place', $about);
                return;
            }
        }
        $moving = $saved ? $saved['id'] : 'new';
        $plan = MovePlan::plan($rows, $moving, $target);
        $others = array_values(array_filter($plan['changes'], function ($change) use ($moving) {
            return $change['id'] !== $moving;
        }));
        if (!$this->apply($cmd, $others, $rows, $channels)) {
            $this->finish('unsupported', $about);
            return;
        }
        if ($saved) {
            $this->store->updateCall($saved['id'], ['priority' => $plan['prio']]);
        }
        $this->pbx->setVar($cmd['channel'], 'QUEUE_PRIO', (string) $plan['prio'], $cmd['n'] . '-v1');
        $this->pbx->setVar($cmd['channel'], 'OCB_PLACED', 'put', $cmd['n'] . '-v2');
        $this->pbx->setVar($cmd['channel'], 'OCB_BY', $cmd['by'], $cmd['n'] . '-v3');
        $this->pbx->redirect($cmd['channel'], $cmd['queue'], $cmd['n'] . '-go');
        $this->waiting[0] = ['planned' => $plan['place'], 'old' => $about['Old'] ?? null,
            'saved' => $saved ? [$saved['id'], $saved['priority']] : null] + $cmd;
        $this->engine->distrust($cmd['queue']);
        $this->await('verify');
    }

    /** A later picture: answer once the call is in the queue, with the place it really has. */
    private function checkPut(array $callers)
    {
        $cmd = $this->waiting[0];
        list($present, $channels) = self::present($callers);
        $about = ['Channel' => $cmd['channel']];
        $uniqueid = array_search($cmd['channel'], $channels, true);
        if ($uniqueid === false) {
            if (!empty($cmd['lost'])) {
                // It could not be marked or sent on: the channel has gone. A saved place that was
                // moved ready for it goes back to where it was.
                $kept = $cmd['saved'] ? $this->store->call($cmd['saved'][0]) : null;
                if ($kept && in_array($kept['state'], ['lost', 'held', 'calling'], true)) {
                    $this->store->updateCall($kept['id'], ['priority' => $cmd['saved'][1]]);
                }
                $this->finish('no_channel', $about);
            }
            // Otherwise it is on its way: its joining, or the deadline, brings the answer.
            return;
        }
        $call = $this->store->callByLive((string) $uniqueid);
        $rows = $this->lineRows($cmd['queue'], $present);
        $row = $call ? self::rowOf($rows, $call['id']) : null;
        if (!$row) {
            return;
        }
        $this->savePlaces($rows);
        $about += ['Call' => $call['id'], 'Place' => $row['place'], 'Joined' => '1'];
        if ($cmd['old']) {
            $about['Old'] = $cmd['old'];
        }
        // The join step wrote who put them in; where they landed is known only now.
        $this->store->event($call['id'], 'placed', 'at place ' . $row['place']);
        $this->finish(null, $about);
    }

    // ---- line -------------------------------------------------------------------------------

    /** uniqueid => place in the queue itself, and uniqueid => channel, from a picture's callers. */
    private static function present(array $callers)
    {
        $present = [];
        $channels = [];
        foreach ($callers as $c) {
            $present[$c['uniqueid']] = (int) $c['position'];
            $channels[$c['uniqueid']] = (string) ($c['channel'] ?? '');
        }
        return [$present, $channels];
    }

    private function listLine(array $cmd, array $callers)
    {
        list($present, $channels) = self::present($callers);
        $entries = $this->lineEntries($cmd['queue'], $present);
        $rows = self::rowsOf($entries);
        foreach ($rows as $row) {
            $c = $row['call'];
            $old = null;
            if ($row['real']) {
                $state = 'waiting';
                $was = $this->oldCall($c['number'], $cmd['queue'], $c['id']);
                $old = $was ? $this->oldPlace($was, $entries, $c['id']) : null;
            } elseif (in_array($c['state'], ['waiting', 'requeued'], true)) {
                $state = 'returning';
            } else {
                $state = $c['state'] === 'held' ? 'saved' : $c['state'];
            }
            $fields = [
                'Ref' => $cmd['ref'], 'Queue' => $cmd['queue'], 'Place' => $row['place'], 'Call' => $c['id'],
                'Uniqueid' => $row['real'] ? $c['live_uniqueid'] : '',
                'Channel' => $row['real'] ? ($channels[$c['live_uniqueid']] ?? $c['channel']) : '',
                'State' => $state, 'Number' => $c['number'] !== '' ? $c['number'] : $c['cidnum'], 'Name' => $c['cidname'],
                'Joined' => $c['joined_at'], 'Priority' => $row['prio'],
                // Only worth showing when it would move them forward.
                'OldPlace' => ($old !== null && $old < $row['place']) ? $old : '',
            ];
            $this->pbx->emit('OpenCallbackEntry', array_map('strval', $fields));
        }
        $this->finish(null, ['Count' => count($rows)]);
    }
}
