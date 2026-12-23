<?php
namespace FreePBX\modules\Opencallback;

/**
 * The steps the phone menus take (through the AGI script): asking for a call back, answering one,
 * going back into the queue.
 */
class Flow extends Calls
{
    /** The service is taken to be stopped when it has not reported in for this long. */
    const HEARTBEAT_SECONDS = 60;

    /**
     * After a call back is saved from the phone menu, wait this long before dialling: the caller
     * is still hearing the goodbye and has to hang up first.
     */
    public $settleSeconds = 8;

    public function serviceRunning()
    {
        return $this->clock->now() - (int) $this->store->setting('daemon_heartbeat', '0') <= self::HEARTBEAT_SECONDS;
    }

    /**
     * A caller has reached a call back destination.
     *
     * @param string $uniqueid  the caller's channel
     * @param int    $profileId the destination's profile
     * @param string $queueHint the queue they came from, if the dialplan knows
     * @param int    $joinHint  when they joined it, if the dialplan knows
     * @return array ok, reason (profile | noqueue | down | full), session, dial (their own number if usable), queue, force
     */
    public function requestInit($uniqueid, $profileId, $queueHint, $joinHint, $cidnum, $cidname = '')
    {
        $profile = $this->store->profile($profileId);
        if (!$profile) {
            return ['ok' => false, 'reason' => 'profile'];
        }
        $call = $this->store->callByLive($uniqueid) ?: $this->store->callByUniqueid($uniqueid);
        if (!$call || !in_array($call['state'], ['waiting', 'requeued', 'exited'], true)) {
            $now = $this->clock->now();
            $queue = $queueHint !== '' && $queueHint !== null ? (string) $queueHint : $profile['cbqueue'];
            $id = $this->store->insertCall([
                'queue' => $queue, 'state' => 'exited', 'uniqueid' => $uniqueid, 'live_uniqueid' => $uniqueid,
                'cidnum' => (string) $cidnum, 'cidname' => (string) $cidname,
                'number' => Phone::e164($cidnum, $profile['country']), 'dial' => Phone::digits($cidnum),
                'joined_at' => $joinHint > 0 ? (int) $joinHint : $now,
            ]);
            $this->store->event($id, 'joined', 'first seen at the call back offer');
            $call = $this->store->call($id);
        }
        $out = ['session' => $call['id'], 'queue' => $call['queue'], 'force' => (int) $profile['forcecid']];
        if ($call['queue'] === '') {
            return ['ok' => false, 'reason' => 'noqueue'] + $out;
        }
        if (!$this->serviceRunning()) {
            return ['ok' => false, 'reason' => 'down'] + $out;
        }
        if ($profile['maxcallbacks'] > 0 && $this->store->countPending($profile['id']) >= $profile['maxcallbacks']) {
            return ['ok' => false, 'reason' => 'full'] + $out;
        }
        $this->store->updateCall($call['id'], ['cbid' => $profile['id']]);
        $digits = Phone::digits($call['cidnum']);
        return ['ok' => true, 'dial' => self::mayCall($profile, $digits) ? $digits : ''] + $out;
    }

    /** The caller keyed in another number. */
    public function requestNumber($sessionId, $entered)
    {
        $call = $this->store->call($sessionId);
        $profile = $call ? $this->profileFor($call) : null;
        $digits = Phone::digits($entered);
        if (!$profile || $digits === '') {
            return ['ok' => false, 'reason' => 'pattern'];
        }
        $fits = self::mayCall($profile, $digits);
        return $fits ? ['ok' => true, 'dial' => $digits] : ['ok' => false, 'reason' => 'pattern'];
    }

    /** The caller confirmed: save their place. */
    public function requestCommit($sessionId, $dial, $recname = '')
    {
        $call = $this->store->call($sessionId);
        $profile = $call ? $this->profileFor($call) : null;
        if (!$profile || $dial === '') {
            return ['ok' => false, 'reason' => 'profile'];
        }
        // Leave time for the goodbye (and for recording a name, where that is asked for).
        $settle = $this->settleSeconds > 0 ? $this->settleSeconds + ($profile['recordname'] ? 20 : 0) : 0;
        $this->hold($call, $profile, 'ivr', ['dial' => $dial, 'number' => Phone::e164($dial, $profile['country']),
            'recname' => $recname !== '' ? $recname : null,
            'next_attempt_at' => $settle > 0 ? $this->clock->now() + $settle : null]);
        $call = $this->store->call($sessionId);
        $line = Line::build($this->lineEntries($call['queue']));
        $place = $line->place($call['id']);
        $this->store->setPosition($call['id'], $place, true);
        return ['ok' => true, 'place' => $place];
    }

    /** The caller recorded their name, after their place was saved. */
    public function requestName($sessionId, $recname)
    {
        $call = $this->store->call($sessionId);
        if ($call && in_array($call['state'], ['held', 'calling'], true) && $recname !== '') {
            $fields = ['recname' => $recname];
            if ($call['state'] === 'held' && $call['attempts'] === 0 && $call['next_attempt_at'] && $this->settleSeconds > 0) {
                $fields['next_attempt_at'] = $this->clock->now() + $this->settleSeconds;
            }
            $this->store->updateCall($call['id'], $fields);
        }
        return ['ok' => true];
    }

    /** The caller hung up in the call back menu without saving a call back. */
    public function menuHangup($sessionId)
    {
        $call = $this->store->call($sessionId);
        if ($call && in_array($call['state'], ['exited', 'waiting', 'requeued'], true)) {
            $this->dropped($call, $this->profileFor($call), $call['number'] !== '');
        }
        return ['ok' => true];
    }

    /** The caller changed their mind (or call backs are not on offer): back into the queue, same place. */
    public function returnToQueue($sessionId, $uniqueid)
    {
        $call = $this->store->call($sessionId);
        if (!$call) {
            return ['ok' => false];
        }
        $position = $this->insertPosition($call, $call['queue']);
        $this->store->updateCall($call['id'], ['state' => 'requeued', 'live_uniqueid' => $uniqueid, 'ended_at' => null,
            'result' => null, 'reason' => null]);
        $this->store->event($call['id'], 'returned', 'went back to the queue at place ' . $position);
        // The queue only honours a position as far as priority allows, so theirs goes with them.
        return ['ok' => true, 'queue' => $call['queue'], 'position' => $position, 'prio' => (int) $call['priority']];
    }

    /** The person we called back picked up. */
    public function callbackAnswered($sessionId)
    {
        $call = $this->store->call($sessionId);
        if (!$call || $call['state'] !== 'calling') {
            return ['ok' => false];
        }
        $this->store->updateCall($call['id'], ['answered_at' => $this->clock->now()]);
        $this->store->event($call['id'], 'picked-up', '');
        return ['ok' => true, 'queue' => $call['queue'], 'recname' => (string) $call['recname'], 'cbid' => $call['cbid']];
    }

    /** They pressed the key to be connected. */
    public function callbackAccept($sessionId, $uniqueid)
    {
        $call = $this->store->call($sessionId);
        if (!$call || $call['state'] !== 'calling') {
            return ['ok' => false];
        }
        $profile = $this->profileFor($call);
        $queue = self::targetQueue($call, $profile);
        $position = $this->insertPosition($call, $queue);
        $this->store->updateCall($call['id'], ['state' => 'requeued', 'live_uniqueid' => $uniqueid, 'ended_at' => null,
            'call_now' => 0, 'next_attempt_at' => null, 'queue' => $queue]);
        $this->store->event($call['id'], 'accepted', 'joining queue ' . $queue . ' at place ' . $position);
        $name = $call['cidname'] !== '' ? $call['cidname'] : $call['dial'];
        return ['ok' => true, 'queue' => $queue, 'position' => $position, 'prio' => (int) $call['priority'],
            'cidnum' => $call['dial'], 'cidname' => trim(($profile ? $profile['cid_prefix'] : '') . $name)];
    }

    /** They said they no longer need the call. */
    public function callbackDecline($sessionId)
    {
        $call = $this->store->call($sessionId);
        if ($call && $call['state'] === 'calling') {
            $this->close($call, 'cancelled', 'declined when called back');
        }
        return ['ok' => true];
    }

    /** The call back ended without a key press. */
    public function callbackHangup($sessionId)
    {
        $call = $this->store->call($sessionId);
        if ($call && $call['state'] === 'calling') {
            $this->attemptFailed($call, 'picked up but no key pressed');
        }
        return ['ok' => true];
    }

    /**
     * A call is about to enter a queue. If this caller has a saved place there, take it up.
     *
     * A call may arrive "placed": through the Front of queue destination ($placed "front"), or put
     * in by a command ($placed "put", with the priority that command worked out). And any call may
     * carry a queue priority of its own.
     *
     * @param int|string $prio    the call's QUEUE_PRIO as the dialplan has it
     * @param string     $placed  front | put | ''
     * @param string     $by      a name for the record, when it was put in
     * @return array found, session (when a record exists), prio (the QUEUE_PRIO to set; '' to
     *               leave it as it is), and when found: position, welcome
     */
    public function queueJoin($queue, $uniqueid, $cidnum, $prio = 0, $placed = '', $by = '', $cidname = '', $channel = '')
    {
        $queue = (string) $queue;
        $prio = (int) $prio;
        $placed = in_array($placed, ['front', 'put'], true) ? $placed : '';
        $by = self::cleanName($by);
        $how = $placed === 'front' ? 'sent to the front' : ('put in' . ($by !== '' ? ' by ' . $by : ''));
        $linked = $this->store->queueProfile($queue);
        $country = $linked ? $linked['country'] : $this->store->setting('country', 'US');
        $number = Phone::e164($cidnum, $country);
        $call = $this->savedPlace($number, $queue);
        if ($call) {
            $profile = $this->profileFor($call);
            if ($placed !== '') {
                $call['priority'] = $placed === 'front' ? $this->frontPriority($queue, $call['id']) : $prio;
                $this->store->updateCall($call['id'], ['priority' => $call['priority']]);
            }
            $position = $this->insertPosition($call, $queue);
            $this->store->updateCall($call['id'], ['state' => 'requeued', 'live_uniqueid' => $uniqueid, 'ended_at' => null,
                'call_now' => 0, 'next_attempt_at' => null, 'notify' => null]);
            if ($placed !== '') {
                $this->store->event($call['id'], 'placed', $how . '; saved place taken up');
            } else {
                $this->store->event($call['id'], 'returned', 'called in again; back at place ' . $position);
            }
            return ['found' => true, 'position' => $position, 'session' => $call['id'], 'prio' => (int) $call['priority'],
                'welcome' => ($profile && $placed === '') ? (int) $profile['welcome_back'] : 0];
        }
        if ($placed === '' && $prio === 0) {
            return ['found' => false, 'prio' => ''];
        }
        // Not at the back of the line: give the call its record now, so the true line is right
        // before the service next gets a full picture of the queue.
        if ($placed === 'front') {
            $prio = $this->frontPriority($queue, 'new');
        }
        $id = $this->store->insertCall([
            'queue' => $queue, 'state' => 'waiting', 'uniqueid' => $uniqueid, 'live_uniqueid' => $uniqueid,
            'channel' => (string) $channel, 'cidnum' => (string) $cidnum, 'cidname' => (string) $cidname,
            'number' => $number, 'dial' => Phone::digits($cidnum), 'priority' => $prio, 'joined_at' => $this->clock->now(),
        ]);
        $this->store->event($id, 'joined', 'queue ' . $queue);
        if ($placed !== '') {
            $this->store->event($id, 'placed', $how);
        }
        // What the service does when it first sees a caller; it will find this record already there.
        $this->closeOlderPlaces($number, $queue, $id);
        return ['found' => false, 'session' => $id, 'prio' => $placed !== '' ? $prio : ''];
    }

    /** The priority that puts an entry behind the callers already sent to the front of a queue. */
    private function frontPriority($queue, $id)
    {
        return MovePlan::plan($this->lineRows($queue), $id, 'front')['prio'];
    }
}
