<?php
namespace FreePBX\modules\Opencallback;

/**
 * Changes to a call that both the service and the phone-menu steps make.
 */
class Calls
{
    /** How long after a call ended its place can still be given back by hand ("their old place"). */
    const OLD_WINDOW_SECONDS = 14400;
    /** The longest name kept for whoever moved a caller. */
    const NAME_LENGTH = 40;

    protected $store;
    protected $clock;

    public function __construct(Store $store, ClockInterface $clock)
    {
        $this->store = $store;
        $this->clock = $clock;
    }

    /** The profile that governs a call: the one it asked for, else the one its queue is linked to. */
    public function profileFor(array $call)
    {
        $p = !empty($call['cbid']) ? $this->store->profile($call['cbid']) : null;
        return $p ?: $this->store->queueProfile($call['queue']);
    }

    public function timezone(?array $profile = null)
    {
        $tz = $profile && $profile['timezone'] !== '' ? $profile['timezone'] : $this->store->setting('timezone', '');
        return $tz !== '' ? $tz : date_default_timezone_get();
    }

    /** Finish a call: it no longer has a place in line. */
    public function close(array $call, $state, $reason = '', $notify = null)
    {
        $this->store->updateCall($call['id'], ['state' => $state, 'result' => $state === 'done' ? 'answered' : $state,
            'reason' => $reason, 'ended_at' => $this->clock->now(), 'armed' => 0, 'call_now' => 0, 'notify' => $notify]);
        $this->store->event($call['id'], $state, $reason);
    }

    /** Save the caller's place for a call back. */
    public function hold(array $call, array $profile, $via, array $more = [])
    {
        $fields = $more + [
            'state' => 'held', 'cbid' => $profile['id'], 'requested_at' => $this->clock->now(), 'requested_via' => $via,
            'armed' => 0, 'attempts' => 0, 'next_attempt_at' => null, 'call_now' => 0, 'notify' => 'confirm',
            'ended_at' => null, 'result' => null, 'reason' => null,
        ];
        // The place stays in the line of the queue they left; a separate call back queue only
        // decides where they wait for an agent after picking up.
        $this->store->updateCall($call['id'], $fields);
        $this->store->event($call['id'], 'requested', $via);
    }

    /** The queue a caller joins after picking up their call back. */
    public static function targetQueue(array $call, ?array $profile = null)
    {
        return ($profile && $profile['cbqueue'] !== '') ? $profile['cbqueue'] : $call['queue'];
    }

    /**
     * May this profile call this number back? With dial patterns, whatever they match. Without,
     * only full numbers of the profile's own country, and not North American pay-per-call codes.
     */
    public static function mayCall(array $profile, $number)
    {
        $digits = Phone::digits($number);
        if ($digits === '') {
            return false;
        }
        if (trim($profile['patterns']) !== '') {
            return Phone::matchesAny($digits, $profile['patterns']);
        }
        $code = Phone::callingCode($profile['country']);
        $e164 = Phone::e164($digits, $profile['country']);
        if ($e164 === '' || strpos($e164, '+' . $code) !== 0) {
            return false;
        }
        return !($code === '1' && preg_match('/^\+1(900|976)/', $e164));
    }

    /**
     * The caller hung up, or was cut off, while they had a place in line: on the phone in the
     * queue, or in the call back menu.
     *
     * @param bool $reachable whether they can be texted (ringing in again is the other way back)
     */
    public function dropped(array $call, ?array $profile = null, $reachable = false)
    {
        $now = $this->clock->now();
        if ($call['armed'] && $profile) {
            $this->hold($call, $profile, 'sms');
            return;
        }
        $savable = $profile && $profile['rescue']
            && $now - $call['joined_at'] >= $profile['rescue_min_wait']
            && $call['rescues'] < $profile['max_rescues']
            && ($profile['rescue_rejoin'] || $reachable);
        if (!$savable) {
            $this->close($call, 'abandoned', 'hung up while waiting');
            return;
        }
        $this->store->updateCall($call['id'], ['state' => 'lost', 'lost_reason' => 'hangup', 'lost_at' => $now,
            'hold_until' => $now + $profile['rescue_minutes'] * 60, 'rescues' => $call['rescues'] + 1,
            'lost_text_sent' => 0, 'ended_at' => null, 'result' => null, 'reason' => null]);
        $this->store->event($call['id'], 'lost', 'hung up while waiting; place kept for ' . $profile['rescue_minutes'] . ' min');
    }

    /** A try at calling back did not get the caller. Try again later, or give up. */
    public function attemptFailed(array $call, $reason)
    {
        $profile = $this->profileFor($call);
        $now = $this->clock->now();
        $retries = $profile ? $profile['retries'] : 0;
        if ($call['attempts'] > $retries) {
            if ($profile && $profile['rescue'] && $profile['rescue_rejoin']) {
                $this->store->updateCall($call['id'], ['state' => 'lost', 'lost_reason' => 'missed', 'lost_at' => $now,
                    'hold_until' => $now + $profile['rescue_minutes'] * 60, 'lost_text_sent' => 1, 'notify' => 'cb_failed',
                    'call_now' => 0, 'next_attempt_at' => null]);
                $this->store->event($call['id'], 'missed', $reason . '; place kept for a while');
            } else {
                $this->close($call, 'failed', $reason, 'cb_closed');
            }
            return;
        }
        $delay = $profile ? $profile['retrydelay'] : 120;
        $this->store->updateCall($call['id'], ['state' => 'held', 'next_attempt_at' => $now + $delay, 'call_now' => 0,
            'notify' => 'cb_missed']);
        $this->store->event($call['id'], 'try-failed', $reason);
    }

    /**
     * The entries Line needs for one queue, from what is saved. Callers on the line are those the
     * service last saw in the queue.
     */
    public function lineEntries($queue, ?array $present = null)
    {
        $entries = [];
        foreach ($this->store->activeInQueue($queue) as $c) {
            $live = in_array($c['state'], ['waiting', 'requeued'], true);
            $real = $live && ($present === null ? $c['position'] !== null : isset($present[$c['live_uniqueid']]));
            $entries[] = [
                'id' => $c['id'], 'seq' => $c['id'], 'real' => $real,
                'pos' => $real ? ($present === null ? $c['position'] : $present[$c['live_uniqueid']]) : null,
                'prio' => $c['priority'], 'joined' => $c['joined_at'],
                // Someone on their way back into the queue will take an agent as surely as a ringing call back.
                'state' => ($live && !$real) ? 'calling' : $c['state'],
                'call' => $c,
            ];
        }
        return $entries;
    }

    /**
     * The true line for one queue, front to back: each row has id, prio, real (on the line now),
     * place, state and call (the saved record).
     */
    public function lineRows($queue, ?array $present = null)
    {
        return self::rowsOf($this->lineEntries($queue, $present));
    }

    /** The same rows, from entries as lineEntries() gives them. */
    public static function rowsOf(array $entries)
    {
        $byId = [];
        foreach ($entries as $e) {
            $byId[$e['id']] = $e;
        }
        $line = Line::build($entries);
        $rows = [];
        foreach ($line->order() as $id) {
            $e = $byId[$id];
            $rows[] = ['id' => $id, 'prio' => (int) $e['prio'], 'real' => (bool) $e['real'], 'place' => $line->place($id),
                'state' => $e['state'], 'call' => $e['call']];
        }
        return $rows;
    }

    /**
     * A name from outside, made safe to store, to hand to the dialplan and to send on: letters,
     * digits, spaces and _ . @ - only, at most NAME_LENGTH characters.
     */
    public static function cleanName($name)
    {
        $text = (string) $name;
        $clean = @preg_replace('/[^\p{L}\p{N} _.@-]+/u', ' ', $text);
        if ($clean === null) {
            // Not valid UTF-8: keep to plain letters.
            $clean = preg_replace('/[^A-Za-z0-9 _.@-]+/', ' ', $text);
        }
        $clean = trim(preg_replace('/ +/', ' ', $clean));
        return trim(mb_substr($clean, 0, self::NAME_LENGTH, 'UTF-8'));
    }

    /**
     * The earlier call whose place a caller would still have, had they never left the line: for
     * someone who fell out and rang back after their saved place had run out.
     *
     * Going back from the most recent finished call of this number to this queue, stop at the
     * first one an agent answered. Of the ones before that stop, it is the one that joined first:
     * someone cut off twice gets the place of their first call.
     *
     * @param int $exceptId the call they are on now
     * @return array|null the call's record
     */
    public function oldCall($number, $queue, $exceptId = 0)
    {
        $old = null;
        $since = $this->clock->now() - self::OLD_WINDOW_SECONDS;
        foreach ($this->store->endedCalls($number, $queue, $since) as $c) {
            if ($c['id'] === (int) $exceptId) {
                continue;
            }
            if ($c['state'] === 'done') {
                break;
            }
            if ($old === null || $c['joined_at'] < $old['joined_at']) {
                $old = $c;
            }
        }
        return $old;
    }

    /**
     * Where an old call would be in the line as it is now.
     *
     * @param array $entries  the line's entries, as lineEntries() gives them
     * @param mixed $exceptId the entry of the call they are on now, which is left out
     * @return int the place
     */
    public function oldPlace(array $old, array $entries, $exceptId = null)
    {
        $rest = [];
        foreach ($entries as $e) {
            if ($exceptId === null || $e['id'] !== $exceptId) {
                $rest[] = $e;
            }
        }
        $rest[] = ['id' => 'old', 'seq' => (int) $old['id'], 'real' => false, 'pos' => null, 'prio' => (int) $old['priority'],
            'joined' => (int) $old['joined_at'], 'state' => 'lost'];
        return Line::build($rest)->place('old');
    }

    protected static function entryFor(array $call)
    {
        return ['id' => $call['id'], 'seq' => $call['id'], 'real' => false, 'pos' => null, 'prio' => $call['priority'],
            'joined' => $call['joined_at'], 'state' => $call['state']];
    }

    /**
     * The saved place a caller with this number takes up when they enter this queue again: one
     * kept after a lost call (unless its profile does not give places back for ringing in), one
     * waiting for a call back, or a call back that is ringing.
     *
     * @return array|null the call's record
     */
    public function savedPlace($number, $queue)
    {
        foreach ($this->store->activeForNumber($number) as $call) {
            if ($call['queue'] !== (string) $queue || !in_array($call['state'], ['lost', 'held', 'calling'], true)) {
                continue;
            }
            $profile = $this->profileFor($call);
            if ($call['state'] === 'lost' && $profile && !$profile['rescue_rejoin']) {
                continue;
            }
            return $call;
        }
        return null;
    }

    /**
     * A caller is in this queue on a new call of their own: places still being kept for the same
     * number there are no use now.
     */
    public function closeOlderPlaces($number, $queue, $exceptId)
    {
        foreach ($this->store->activeForNumber($number) as $old) {
            if ($old['id'] !== $exceptId && $old['queue'] === (string) $queue && in_array($old['state'], ['lost', 'held'], true)) {
                $this->close($old, 'cancelled', 'called in again');
            }
        }
    }

    /** Where in the queue itself this caller should go back in. */
    public function insertPosition(array $call, $queue)
    {
        $others = array_filter($this->lineEntries($queue), function ($e) use ($call) {
            return $e['id'] !== $call['id'];
        });
        return Line::insertPosition($others, self::entryFor($call));
    }
}
