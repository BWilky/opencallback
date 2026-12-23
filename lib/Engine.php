<?php
namespace FreePBX\modules\Opencallback;

/**
 * The service's brain. It is told what happens in the queues, keeps every caller's true place in
 * line, and decides when to text and when to call back.
 *
 * It keeps almost nothing in memory: calls live in the database, so the phone-menu steps (Flow) and
 * the web pages can change them too, and a restart loses nothing.
 */
class Engine extends Calls
{
    /** A picture of a queue older than this is not trusted for starting call backs. */
    const SNAPSHOT_SECONDS = 30;
    /** A caller missing from the queue this long, with no word of them leaving, is closed. */
    const VANISH_SECONDS = 120;
    /** A call given its record as it entered (a priority or placed call) that is not in the queue this long after is closed. */
    const ARRIVE_SECONDS = 30;
    /** A call back with no outcome this long after its ring time is counted as a failed try. */
    const UNRESOLVED_SECONDS = 180;
    /** At most one help text per number in this time. */
    const HELP_GAP_SECONDS = 300;

    private $pbx;
    private $texter;
    private $logger;
    /** queue => ['order' => [uniqueid => place in the queue], 'members' => [...], 'at' => last full picture] */
    private $queues = [];
    /** call id => when it was last seen on the line */
    private $seen = [];
    /** call id => no new try at texting before this time */
    private $textRetry = [];
    /** uniqueid => true for callers known to have a live record */
    private $known = [];
    private $profileCache = [];
    /** call id => when their place was last spoken to them, until they leave the line */
    private $saying = [];
    /** queue => [seconds between the queue's own repeating announcements, when that was looked up] */
    private $queueEvery = [];

    public function __construct(Store $store, PbxInterface $pbx, Texter $texter, ClockInterface $clock, ?callable $logger = null)
    {
        parent::__construct($store, $clock);
        $this->pbx = $pbx;
        $this->texter = $texter;
        $this->logger = $logger;
    }

    private function log($message)
    {
        if ($this->logger) {
            call_user_func($this->logger, $message);
        }
    }

    /** Forget cached settings; call after they change. */
    public function reload()
    {
        $this->profileCache = [];
        $this->queueEvery = [];
    }

    public function profileFor(array $call)
    {
        $key = (int) $call['cbid'] . '|' . $call['queue'];
        if (!array_key_exists($key, $this->profileCache)) {
            $this->profileCache[$key] = parent::profileFor($call);
        }
        return $this->profileCache[$key];
    }

    // ---- what the phone system tells us -----------------------------------------------------

    public function onCallerJoin($queue, $uniqueid, $position, $cidnum, $cidname = '', $channel = '', $priority = 0)
    {
        $queue = (string) $queue;
        $this->placeInOrder($queue, $uniqueid, (int) $position);
        $this->track($queue, $uniqueid, (int) $position, $cidnum, $cidname, $channel, (int) $priority, $this->clock->now());
    }

    /** Make sure a caller on the line has a record. Returns its id. */
    private function track($queue, $uniqueid, $position, $cidnum, $cidname, $channel, $priority, $joinedAt, $priorityKnown = false)
    {
        $now = $this->clock->now();
        $call = $this->store->callByLive($uniqueid);
        if ($call && in_array($call['state'], ['waiting', 'requeued'], true)) {
            $this->seen[$call['id']] = $now;
            $fields = [];
            if ($call['queue'] !== $queue) {
                $fields['queue'] = $queue;
            }
            // Someone who rang back in, or was called back, is on a new call: its channel is theirs now.
            $channel = mb_substr((string) $channel, 0, 100, 'UTF-8');
            if ($channel !== '' && $call['channel'] !== $channel) {
                $fields['channel'] = $channel;
            }
            if ($priorityKnown && $call['priority'] !== $priority) {
                $fields['priority'] = $priority;
            }
            if ($fields) {
                $this->store->updateCall($call['id'], $fields);
            }
            $this->known[$uniqueid] = ['id' => $call['id'], 'prio' => $priorityKnown ? $priority : $call['priority']];
            return $call['id'];
        }
        $linked = $this->store->queueProfile($queue);
        $country = $linked ? $linked['country'] : $this->store->setting('country', 'US');
        $number = Phone::e164($cidnum, $country);
        $id = $this->store->insertCall([
            'queue' => $queue, 'state' => 'waiting', 'uniqueid' => $uniqueid, 'live_uniqueid' => $uniqueid,
            'channel' => (string) $channel, 'cidnum' => (string) $cidnum, 'cidname' => (string) $cidname,
            'number' => $number, 'dial' => Phone::digits($cidnum), 'priority' => $priority,
            'joined_at' => $joinedAt, 'position' => $position, 'first_position' => $position,
        ]);
        $this->store->event($id, 'joined', 'queue ' . $queue . ', place ' . $position);
        $this->known[$uniqueid] = ['id' => $id, 'prio' => $priority];
        $this->seen[$id] = $now;
        // They rang in again without the queue hook: an older saved place for them is no use now.
        $this->closeOlderPlaces($number, $queue, $id);
        return $id;
    }

    /**
     * The record the queue's news is about: the one being followed for that call. The newest record
     * under the unique id may already belong to the call's next time in a queue (made as it
     * entered, before the news of it leaving the last one was read).
     */
    private function recordOf($uniqueid)
    {
        $call = !empty($this->known[$uniqueid]) ? $this->store->call($this->known[$uniqueid]['id']) : null;
        return $call ?: $this->store->callByLive($uniqueid);
    }

    public function onCallerLeave($queue, $uniqueid)
    {
        $this->dropFromOrder((string) $queue, $uniqueid);
        $call = $this->recordOf($uniqueid);
        unset($this->known[$uniqueid]);
        if ($call) {
            $this->hush($call['id']);
        }
        if ($call && in_array($call['state'], ['waiting', 'requeued'], true)) {
            // Usually a key press to a menu. If an agent answered, or they hung up, that news follows or came first.
            $this->close($call, 'exited', 'left the queue');
        }
    }

    public function onCallerAbandon($queue, $uniqueid)
    {
        $this->dropFromOrder((string) $queue, $uniqueid);
        $call = $this->recordOf($uniqueid);
        unset($this->known[$uniqueid]);
        if (!$call) {
            return;
        }
        $justLeft = $call['state'] === 'exited' && $this->clock->now() - (int) $call['ended_at'] <= 5;
        if (!in_array($call['state'], ['waiting', 'requeued'], true) && !$justLeft) {
            return;
        }
        $profile = $this->profileFor($call);
        $this->dropped($call, $profile, $profile ? $this->texter->canText($profile, $call['number']) : false);
    }

    public function onAgentConnect($queue, $uniqueid, $agent = '')
    {
        $this->dropFromOrder((string) $queue, $uniqueid);
        $call = $this->recordOf($uniqueid);
        unset($this->known[$uniqueid]);
        if ($call) {
            $this->hush($call['id']);
        }
        if ($call && in_array($call['state'], ['waiting', 'requeued', 'exited'], true)) {
            $this->store->updateCall($call['id'], ['state' => 'done', 'result' => 'answered', 'reason' => null,
                'agent' => substr((string) $agent, 0, 80), 'ended_at' => $this->clock->now(), 'armed' => 0, 'notify' => null]);
            $this->store->event($call['id'], 'answered', (string) $agent);
        }
    }

    /** The phone system reports how a call back we started went. Success only means someone picked up. */
    public function onOriginateResponse($sessionId, $attempt, $success, $reason = '')
    {
        $call = $this->store->call($sessionId);
        if (!$call || $call['state'] !== 'calling' || $call['attempts'] !== (int) $attempt) {
            return;
        }
        if (!$success) {
            $this->attemptFailed($call, self::dialResult($reason));
        }
    }

    private static function dialResult($reason)
    {
        $names = ['0' => 'could not be dialled', '1' => 'no answer', '3' => 'no answer', '5' => 'busy', '8' => 'no route or congestion'];
        return $names[(string) $reason] ?? ('not answered (' . $reason . ')');
    }

    /**
     * A full picture of one queue.
     *
     * @param array $callers uniqueid, position, wait, cidnum, cidname, channel, priority
     * @param array $members status (Asterisk device state number), paused, incall
     */
    public function syncQueue($queue, array $callers, array $members)
    {
        $queue = (string) $queue;
        $now = $this->clock->now();
        $order = [];
        $live = [];
        foreach ($callers as $c) {
            $order[$c['uniqueid']] = (int) $c['position'];
            $live[$c['uniqueid']] = ['channel' => (string) ($c['channel'] ?? ''), 'since' => $now - (int) ($c['wait'] ?? 0)];
        }
        $this->queues[$queue] = ['order' => $order, 'members' => $members, 'at' => $now, 'live' => $live];
        foreach ($callers as $c) {
            $priority = (int) ($c['priority'] ?? 0);
            if (empty($this->known[$c['uniqueid']])) {
                $this->track($queue, $c['uniqueid'], (int) $c['position'], $c['cidnum'] ?? '', $c['cidname'] ?? '',
                    $c['channel'] ?? '', $priority, $now - (int) ($c['wait'] ?? 0), true);
            } elseif ($this->known[$c['uniqueid']]['prio'] !== $priority) {
                // The news of a caller joining does not carry their queue priority; the full picture does.
                $this->store->updateCall($this->known[$c['uniqueid']]['id'], ['priority' => $priority]);
                $this->known[$c['uniqueid']]['prio'] = $priority;
            }
        }
    }

    /**
     * The service has just changed this queue itself (moved a caller). What is known of it is out
     * of date until the next full picture: no texts, spoken places or call backs till then.
     */
    public function distrust($queue)
    {
        $queue = (string) $queue;
        if (isset($this->queues[$queue])) {
            $this->queues[$queue]['at'] = 0;
        }
    }

    /**
     * The service has asked the phone system to give a waiting caller this priority and has saved
     * it. Should the phone system not have taken it, the next full picture differs from what is
     * noted here and the saved value is put right.
     */
    public function notePriority($uniqueid, $priority)
    {
        if (!empty($this->known[$uniqueid])) {
            $this->known[$uniqueid]['prio'] = (int) $priority;
        }
    }

    private function placeInOrder($queue, $uniqueid, $position)
    {
        if (!isset($this->queues[$queue])) {
            $this->queues[$queue] = ['order' => [], 'members' => [], 'at' => 0];
        }
        $order = &$this->queues[$queue]['order'];
        unset($order[$uniqueid]);
        foreach ($order as $u => $p) {
            if ($p >= $position) {
                $order[$u] = $p + 1;
            }
        }
        $order[$uniqueid] = $position;
    }

    private function dropFromOrder($queue, $uniqueid)
    {
        if (!isset($this->queues[$queue]['order'][$uniqueid])) {
            return;
        }
        $order = &$this->queues[$queue]['order'];
        $gone = $order[$uniqueid];
        unset($order[$uniqueid]);
        foreach ($order as $u => $p) {
            if ($p > $gone) {
                $order[$u] = $p - 1;
            }
        }
    }

    // ---- the regular round ------------------------------------------------------------------

    /** Run once a second or so. */
    public function tick()
    {
        $this->reload();
        $now = $this->clock->now();
        $queues = [];
        foreach ($this->store->activeCalls() as $c) {
            $queues[$c['queue']] = true;
        }
        foreach (array_keys($queues) as $queue) {
            $this->tickQueue((string) $queue, $now);
        }
        $this->flushNotifications();
        $this->processInbox();
    }

    private function tickQueue($queue, $now)
    {
        $snap = $this->queues[$queue] ?? null;
        $fresh = $snap && $now - $snap['at'] <= self::SNAPSHOT_SECONDS;
        $entries = $this->lineEntries($queue, $snap ? $snap['order'] : []);
        $line = Line::build($entries);
        $byId = [];
        foreach ($entries as $e) {
            $byId[$e['id']] = $e;
        }
        list($free, $logged) = $this->agentsOf($queue, $now);
        $started = 0;
        $numbersAhead = [];
        foreach ($line->order() as $id) {
            $e = $byId[$id];
            $c = $e['call'];
            $place = $line->place($id);
            // One number in line twice: only the call nearer the front gets place-in-line texts.
            $c['twice'] = $c['number'] !== '' && isset($numbersAhead[$c['number']]);
            $numbersAhead[$c['number']] = true;
            if ($c['position'] !== $place) {
                $this->store->setPosition($id, $place, $c['first_position'] === null);
                $c['position'] = $place;
            }
            $p = $this->profileFor($c);
            if ($c['state'] === 'waiting' || $c['state'] === 'requeued') {
                if ($e['real']) {
                    $this->seen[$id] = $now;
                    // Only on a current picture: someone answered since must not get a text.
                    if ($p && $fresh) {
                        $this->holdTexts($c, $p, $place, $now);
                        $this->sayPlace($c, $p, $place, $snap['live'][$c['live_uniqueid']] ?? null, $now);
                    }
                } elseif ($fresh) {
                    // Never seen on the line: a record made as the call entered. If it hung up during
                    // the join message, or the queue was full, it must not hold a place for long.
                    $arriving = $c['state'] === 'waiting' && !isset($this->seen[$id]);
                    if ($now - max($this->seen[$id] ?? 0, $c['updated_at']) > ($arriving ? self::ARRIVE_SECONDS : self::VANISH_SECONDS)) {
                        if (($this->known[$c['live_uniqueid']]['id'] ?? null) === $id) {
                            unset($this->known[$c['live_uniqueid']]);
                        }
                        $this->close($c, 'exited', $arriving ? 'did not reach the queue' : 'no longer in the queue');
                    }
                }
            } elseif ($c['state'] === 'held') {
                if (!$p) {
                    $this->close($c, 'failed', 'its profile was removed');
                } elseif ($this->tickHeld($c, $p, $place, $line->rank($id) + $started, $fresh, $free, $logged, $now)) {
                    $started++;
                }
            } elseif ($c['state'] === 'calling') {
                $ring = $p ? $p['timeout'] : 60;
                if ($now - (int) $c['call_started_at'] > $ring + self::UNRESOLVED_SECONDS) {
                    $this->attemptFailed($c, 'no result from the call');
                }
            } elseif ($c['state'] === 'lost') {
                $this->tickLost($c, $p, $place, $now);
            }
        }
    }

    /** A queue's agents as last seen: [free, logged in and not paused, whether that picture is current]. */
    private function agentsOf($queue, $now)
    {
        $snap = $this->queues[$queue] ?? null;
        $free = 0;
        $logged = 0;
        foreach ($snap ? $snap['members'] : [] as $m) {
            if (!empty($m['paused'])) {
                continue;
            }
            $status = (int) $m['status'];
            if (in_array($status, [1, 2, 3, 6, 7, 8], true)) {
                $logged++;
            }
            if ($status === 1 && empty($m['incall'])) {
                $free++;
            }
        }
        return [$free, $logged, $snap && $now - $snap['at'] <= self::SNAPSHOT_SECONDS];
    }

    /** @return bool true when a call back was started */
    private function tickHeld(array $c, array $p, $place, $rank, $fresh, $free, $logged, $now)
    {
        if ($p['max_hold_minutes'] > 0 && $c['requested_at'] && $now - $c['requested_at'] >= $p['max_hold_minutes'] * 60) {
            $this->close($c, 'expired', 'not reached within ' . $p['max_hold_minutes'] . ' min', 'expired');
            return false;
        }
        $target = self::targetQueue($c, $p);
        if ($target !== $c['queue']) {
            // The place is in the queue they left; the agents who will take them are in the call back queue.
            list($free, $logged, $targetFresh) = $this->agentsOf($target, $now);
            $fresh = $fresh && $targetFresh;
        }
        if (!$fresh) {
            return false;
        }
        $due = true;
        if (!$c['call_now']) {
            if ($c['next_attempt_at'] && $now < $c['next_attempt_at']) {
                $due = false;
            } elseif ($p['cbtiming'] && !Schedule::inWindow($p['cbstarttime'], $p['cbendtime'], $now, $this->timezone($p))) {
                $due = false;
            } elseif ($p['agents'] === 'loggedin' && $logged < 1) {
                $due = false;
            } elseif ($p['agents'] === 'free' && $free < 1) {
                $due = false;
            } elseif ($rank > max($p['call_at_place'], $p['agents'] === 'none' ? 0 : $free)) {
                $due = false;
            }
        }
        if ($due) {
            return $this->startCall($c, $p, $place, $now);
        }
        if (!$c['no_texts'] && empty($c['twice']) && ($this->textRetry[$c['id']] ?? 0) <= $now
            && TextRules::saved($c, $place, $p, $now)) {
            $this->textCounted($c, $p, 'cb_moving', $place, $now);
        }
        return false;
    }

    /** @return bool true when the phone system took the call */
    private function startCall(array $c, array $p, $place, $now)
    {
        // Look again: the phone menu steps may have changed this call since the round began
        // (the caller rang back in, or cancelled).
        $c = $this->store->call($c['id']);
        if (!$c || $c['state'] !== 'held') {
            return false;
        }
        $attempt = $c['attempts'] + 1;
        $dial = $p['numprepend'] . Phone::dialString($c['dial'], $p['dial_format'], $p['country']);
        $ok = $this->pbx->originate([
            'session' => $c['id'], 'attempt' => $attempt, 'dial' => $dial, 'cid' => $p['cid'],
            'timeout' => $p['timeout'], 'context' => $p['dial_context'], 'queue' => self::targetQueue($c, $p),
        ]);
        if (!$ok) {
            // Nothing was dialled, so nothing is counted or said; the next round tries again.
            $this->log('call back ' . $c['id'] . ': the phone system did not take the call');
            return false;
        }
        $this->store->updateCall($c['id'], ['state' => 'calling', 'attempts' => $attempt, 'call_started_at' => $now,
            'answered_at' => null, 'call_now' => 0, 'next_attempt_at' => null, 'notify' => null]);
        $this->store->event($c['id'], 'calling', 'try ' . $attempt . ', dialling ' . $dial);
        if (!$c['no_texts']) {
            $this->text($c, $p, 'cb_calling', ['place' => $place]);
        }
        return true;
    }

    private function tickLost(array $c, $p, $place, $now)
    {
        if ($c['hold_until'] !== null && $now >= $c['hold_until']) {
            $this->close($c, $c['lost_reason'] === 'missed' ? 'failed' : 'abandoned', 'saved place not taken up');
            return;
        }
        if (!$c['lost_text_sent'] && $now >= $c['lost_at'] + ($p ? $p['rescue_delay'] : 0)) {
            $this->store->updateCall($c['id'], ['lost_text_sent' => 1]);
            if ($p && !$c['no_texts']) {
                $this->text($c, $p, 'lost', ['place' => $place]);
            }
        }
    }

    /** Place-in-line texts for a caller waiting on the phone. */
    private function holdTexts(array $c, array $p, $place, $now)
    {
        if (!$p['texts'] || !$p['hold_texts'] || $c['no_texts'] || !empty($c['twice']) || ($this->textRetry[$c['id']] ?? 0) > $now) {
            return;
        }
        $kind = TextRules::onHold($c, $place, $p, $now);
        // Someone who rang again a moment ago was texted on their last call: keep to the gap.
        if ($kind === 'first' && $now - $this->store->lastTextTo($c['number']) < $p['min_gap']) {
            return;
        }
        if ($kind) {
            $this->textCounted($c, $p, $kind, $place, $now);
        }
    }

    /**
     * Tell a caller on the line their place, if their profile asks for it and it is time.
     *
     * @param array|null $live the caller as the queue last showed them: channel, since (on the line since)
     */
    private function sayPlace(array $c, array $p, $place, $live, $now)
    {
        if (!$p['say_place'] || !$live || $live['channel'] === '') {
            return;
        }
        if (!SayRules::due($c['said_at'], $live['since'], $p, $now, $this->queueEvery($c['queue'], $now))) {
            return;
        }
        if ($this->pbx->say($c['id'], $live['channel'], $place)) {
            $this->saying[$c['id']] = $now;
            $this->store->updateCall($c['id'], ['said_at' => $now]);
            $this->store->event($c['id'], 'said', 'place ' . $place);
        }
    }

    /** Stop a place that may still be playing: the caller is no longer just waiting. */
    private function hush($callId)
    {
        if (!isset($this->saying[$callId])) {
            return;
        }
        $saidAt = $this->saying[$callId];
        unset($this->saying[$callId]);
        if ($this->clock->now() - $saidAt <= SayRules::LENGTH + 3) {
            $this->pbx->stopSaying($callId);
        }
    }

    /** How often the queue repeats its own announcement, looked up once a minute. */
    private function queueEvery($queue, $now)
    {
        if (!isset($this->queueEvery[$queue]) || $now - $this->queueEvery[$queue][1] >= 60) {
            $this->queueEvery[$queue] = [$this->store->queueAnnounceEvery($queue), $now];
        }
        return $this->queueEvery[$queue][0];
    }

    /** Send a text that counts toward the call's limit and gap. */
    private function textCounted(array $c, array $p, $kind, $place, $now)
    {
        if (!$this->text($c, $p, $kind, ['place' => $place])) {
            $this->textRetry[$c['id']] = $now + 60;
            return false;
        }
        $fields = ['texts_sent' => $c['texts_sent'] + 1, 'last_text_at' => $now, 'last_text_place' => $place,
            'first_text_sent' => 1];
        if ($kind === 'comeback') {
            $fields['comeback_sent'] = 1;
        }
        $this->store->updateCall($c['id'], $fields);
        return true;
    }

    /** Send one of the profile's messages to a call's number. */
    private function text(array $c, array $p, $kind, array $values = [])
    {
        if (!$this->texter->canText($p, $c['number'])) {
            if (!$c['no_texts']) {
                $this->store->updateCall($c['id'], ['no_texts' => 1]);
            }
            return false;
        }
        $values += [
            'place' => $c['position'],
            'until' => $c['hold_until'] ? Schedule::clock($c['hold_until'], $this->timezone($p)) : '',
            'minutes' => max(1, (int) ceil($p['retrydelay'] / 60)),
        ];
        $ok = $this->texter->send($p, $c['id'], $c['number'], $kind, $values);
        if (!$ok && $this->store->numberStatus($c['number']) !== '') {
            $this->store->updateCall($c['id'], ['no_texts' => 1]);
        }
        return $ok;
    }

    /** Texts that other steps asked for by leaving a note on the call. */
    private function flushNotifications()
    {
        foreach ($this->store->callsToNotify() as $c) {
            $kind = $c['notify'];
            $this->store->updateCall($c['id'], ['notify' => null]);
            $p = $this->profileFor($c);
            if (!$p || $c['no_texts']) {
                continue;
            }
            if ($kind === 'confirm') {
                $this->textCounted($c, $p, 'cb_confirm', $c['position'], $this->clock->now());
            } elseif (isset($p['msg_' . $kind])) {
                $this->text($c, $p, $kind);
            }
        }
    }

    private function processInbox()
    {
        foreach ($this->store->inboxPending() as $m) {
            $this->store->inboxDone($m['id']);
            $this->onInboundSms($m['sender'], (string) $m['body'], $m['sid']);
        }
    }

    // ---- texts from callers -----------------------------------------------------------------

    public function onInboundSms($from, $body, $sid = '')
    {
        $number = Phone::e164($from, $this->store->setting('country', 'US'));
        if ($number === '') {
            return;
        }
        $command = Commands::parse($body);
        $call = $this->pickCall($this->store->activeForNumber($number));
        $this->store->logText($call ? $call['id'] : null, 'in', $number, $command, $body, 'received', $sid);
        if ($command === 'optout' || $command === 'optin') {
            $this->store->setNumberStatus($number, $command === 'optout' ? 'optout' : '');
            foreach ($this->store->activeForNumber($number) as $c) {
                $this->store->updateCall($c['id'], ['no_texts' => $command === 'optout' ? 1 : 0]);
            }
            return;
        }
        $p = $call ? $this->profileFor($call) : null;
        if (!$call || !$p || !$p['texts']) {
            return;
        }
        if ($call['id']) {
            $this->store->event($call['id'], 'text-in', $command);
        }
        $state = $call['state'];
        if ($command === 'unknown') {
            if ($this->clock->now() - $this->store->lastTextAt($number, 'help') >= self::HELP_GAP_SECONDS) {
                $this->text($call, $p, 'help');
            }
        } elseif ($state === 'waiting' || $state === 'requeued') {
            if ($command === 'status') {
                $this->text($call, $p, 'status');
            } elseif ($command === 'cancel') {
                if ($call['armed']) {
                    $this->store->updateCall($call['id'], ['armed' => 0]);
                    $this->text($call, $p, 'cancelled');
                }
            } elseif ($p['sms_callback'] && self::mayCall($p, $call['dial'])) {
                $this->store->updateCall($call['id'], ['armed' => 1]);
                $this->text($call, $p, 'armed');
            }
        } elseif ($state === 'lost') {
            if (($command === 'callback' || $command === 'now') && !self::mayCall($p, $call['dial'])) {
                $this->text($call, $p, 'status');
            } elseif ($command === 'callback' || $command === 'now') {
                $this->hold($call, $p, 'lost', $command === 'now' ? ['call_now' => 1, 'notify' => null] : []);
            } elseif ($command === 'cancel') {
                $this->close($call, 'cancelled', 'cancelled by text');
                $this->text($call, $p, 'cancelled');
            } else {
                $this->text($call, $p, 'status');
            }
        } elseif ($state === 'held') {
            if ($command === 'now') {
                $this->store->updateCall($call['id'], ['call_now' => 1]);
            } elseif ($command === 'cancel') {
                $this->close($call, 'cancelled', 'cancelled by text');
                $this->text($call, $p, 'cancelled');
            } else {
                $this->text($call, $p, 'status');
            }
        } elseif ($state === 'calling') {
            if ($command === 'cancel') {
                $this->close($call, 'cancelled', 'cancelled by text');
                $this->text($call, $p, 'cancelled');
            } else {
                $this->text($call, $p, 'cb_calling');
            }
        }
    }

    /** Of a number's calls, the one a reply is most likely about. */
    private function pickCall(array $calls)
    {
        $weight = ['lost' => 4, 'held' => 3, 'calling' => 3, 'requeued' => 2, 'waiting' => 1];
        $best = null;
        foreach ($calls as $c) {
            if (!$best || $weight[$c['state']] > $weight[$best['state']]) {
                $best = $c;
            }
        }
        return $best;
    }

    // ---- housekeeping -----------------------------------------------------------------------

    /** Remove old finished calls. Run now and then. */
    public function cleanUp()
    {
        $days = max(1, min(365, (int) $this->store->setting('retention_days', '30')));
        $this->store->purge($days);
        $now = $this->clock->now();
        foreach ($this->seen as $id => $at) {
            if ($now - $at > 86400) {
                unset($this->seen[$id], $this->textRetry[$id]);
            }
        }
    }

    /** How many agents a queue has free and logged in, as last seen: [free, logged in, age in seconds]. */
    public function queueFacts($queue)
    {
        $snap = $this->queues[(string) $queue] ?? null;
        return $snap ? [count($snap['order']), $this->clock->now() - $snap['at']] : [0, null];
    }
}
