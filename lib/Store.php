<?php
namespace FreePBX\modules\Opencallback;

/**
 * Everything kept in the database. Calls, their history, texts, profiles and settings.
 */
class Store
{
    /** A call in one of these states still has a place in line. */
    const ACTIVE = ['waiting', 'requeued', 'held', 'calling', 'lost'];

    private static $intColumns = ['id', 'cbid', 'priority', 'joined_at', 'position', 'first_position',
        'requested_at', 'armed', 'call_now', 'attempts', 'next_attempt_at', 'call_started_at', 'answered_at',
        'lost_at', 'hold_until', 'rescues', 'lost_text_sent', 'texts_sent', 'last_text_at', 'last_text_place',
        'first_text_sent', 'comeback_sent', 'no_texts', 'said_at', 'ended_at', 'created_at', 'updated_at', 'call_id', 'at',
        'delivered', 'received_at', 'processed'];

    /** The longest text each column of a call takes (as in module.xml). */
    private static $callLimits = ['queue' => 80, 'state' => 12, 'uniqueid' => 150, 'live_uniqueid' => 150, 'channel' => 100,
        'cidnum' => 40, 'cidname' => 80, 'number' => 20, 'dial' => 40, 'requested_via' => 8, 'lost_reason' => 10,
        'notify' => 12, 'recname' => 160, 'result' => 20, 'reason' => 120, 'agent' => 80];

    private $pdo;
    private $clock;

    /**
     * Cut text to what its column holds and drop bytes that are not valid UTF-8. Caller ID names
     * and channel names come from outside; a value the database refuses must never stop the service.
     */
    private static function fit(array $fields, array $limits)
    {
        foreach ($fields as $key => $value) {
            if (is_string($value) && isset($limits[$key])) {
                $fields[$key] = mb_substr(mb_scrub($value, 'UTF-8'), 0, $limits[$key], 'UTF-8');
            }
        }
        return $fields;
    }

    public function __construct(\PDO $pdo, ClockInterface $clock)
    {
        $this->pdo = $pdo;
        $this->clock = $clock;
    }

    public function pdo()
    {
        return $this->pdo;
    }

    private function run($sql, array $args = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function row($row)
    {
        if (!$row) {
            return null;
        }
        foreach (self::$intColumns as $c) {
            if (isset($row[$c])) {
                $row[$c] = (int) $row[$c];
            }
        }
        return $row;
    }

    private function rows($sql, array $args = [])
    {
        return array_map([self::class, 'row'], $this->run($sql, $args)->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function one($sql, array $args = [])
    {
        return self::row($this->run($sql, $args)->fetch(\PDO::FETCH_ASSOC));
    }

    private static function marks(array $values)
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    // ---- calls ----------------------------------------------------------------------------

    public function insertCall(array $fields)
    {
        $now = $this->clock->now();
        $fields = self::fit($fields, self::$callLimits) + ['created_at' => $now, 'updated_at' => $now];
        $cols = array_keys($fields);
        $this->run('INSERT INTO opencallback_calls (`' . implode('`,`', $cols) . '`) VALUES (' . self::marks($cols) . ')',
            array_values($fields));
        return (int) $this->pdo->lastInsertId();
    }

    public function updateCall($id, array $fields)
    {
        if (!$fields) {
            return;
        }
        $fields = self::fit($fields, self::$callLimits) + ['updated_at' => $this->clock->now()];
        $set = [];
        foreach (array_keys($fields) as $c) {
            $set[] = "`$c` = ?";
        }
        $args = array_values($fields);
        $args[] = $id;
        $this->run('UPDATE opencallback_calls SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
    }

    /** Record the place in line without marking the call as changed. */
    public function setPosition($id, $position, $first = false)
    {
        $this->run('UPDATE opencallback_calls SET position = ?' . ($first ? ', first_position = COALESCE(first_position, ?)' : '')
            . ' WHERE id = ?', $first ? [$position, $position, $id] : [$position, $id]);
    }

    public function call($id)
    {
        return $this->one('SELECT * FROM opencallback_calls WHERE id = ?', [$id]);
    }

    public function activeCalls()
    {
        return $this->rows('SELECT * FROM opencallback_calls WHERE state IN (' . self::marks(self::ACTIVE) . ') ORDER BY id',
            self::ACTIVE);
    }

    public function activeInQueue($queue)
    {
        return $this->rows('SELECT * FROM opencallback_calls WHERE queue = ? AND state IN (' . self::marks(self::ACTIVE)
            . ') ORDER BY id', array_merge([$queue], self::ACTIVE));
    }

    /** The newest call that is, or last was, in a queue under this unique id. */
    public function callByLive($uniqueid)
    {
        return $this->one('SELECT * FROM opencallback_calls WHERE live_uniqueid = ? ORDER BY id DESC LIMIT 1', [$uniqueid]);
    }

    public function callByUniqueid($uniqueid)
    {
        return $this->one('SELECT * FROM opencallback_calls WHERE uniqueid = ? ORDER BY id DESC LIMIT 1', [$uniqueid]);
    }

    public function activeForNumber($number)
    {
        if ($number === '') {
            return [];
        }
        return $this->rows('SELECT * FROM opencallback_calls WHERE number = ? AND state IN (' . self::marks(self::ACTIVE)
            . ') ORDER BY id DESC', array_merge([$number], self::ACTIVE));
    }

    /**
     * Finished calls from a number to a queue that ended at or after $since, newest first.
     * Nothing for a caller with no number.
     */
    public function endedCalls($number, $queue, $since)
    {
        if ((string) $number === '') {
            return [];
        }
        return $this->rows('SELECT * FROM opencallback_calls WHERE number = ? AND queue = ? AND state NOT IN ('
            . self::marks(self::ACTIVE) . ') AND ended_at >= ? ORDER BY ended_at DESC, id DESC',
            array_merge([(string) $number, (string) $queue], self::ACTIVE, [(int) $since]));
    }

    public function callsToNotify()
    {
        return $this->rows("SELECT * FROM opencallback_calls WHERE notify IS NOT NULL AND notify <> '' ORDER BY id");
    }

    /** How many call backs a profile has waiting or ringing. */
    public function countPending($cbid)
    {
        return (int) $this->run("SELECT COUNT(*) FROM opencallback_calls WHERE cbid = ? AND state IN ('held','calling')",
            [$cbid])->fetchColumn();
    }

    /**
     * Calls for the report. $kind: pending | success | failed | all.
     */
    public function report($kind, $limit = 500)
    {
        $saved = '(requested_at IS NOT NULL OR rescues > 0)';
        if ($kind === 'pending') {
            $where = "state IN ('held','calling','lost')";
        } elseif ($kind === 'success') {
            $where = "state = 'done' AND $saved";
        } elseif ($kind === 'failed') {
            $where = "state IN ('failed','expired','cancelled','abandoned') AND $saved";
        } else {
            $where = '1 = 1';
        }
        return $this->rows("SELECT * FROM opencallback_calls WHERE $where ORDER BY id DESC LIMIT " . (int) $limit);
    }

    public function clearReport($kind)
    {
        $saved = '(requested_at IS NOT NULL OR rescues > 0)';
        $where = $kind === 'success' ? "state = 'done' AND $saved"
            : "state IN ('failed','expired','cancelled','abandoned') AND $saved";
        $ids = $this->run("SELECT id FROM opencallback_calls WHERE $where")->fetchAll(\PDO::FETCH_COLUMN);
        $this->deleteCalls($ids);
        return count($ids);
    }

    private function deleteCalls(array $ids)
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $m = self::marks($chunk);
            $this->run("DELETE FROM opencallback_events WHERE call_id IN ($m)", $chunk);
            $this->run("DELETE FROM opencallback_texts WHERE call_id IN ($m)", $chunk);
            $this->run("DELETE FROM opencallback_calls WHERE id IN ($m)", $chunk);
        }
    }

    /** Remove finished calls older than $days, and with them their history and texts. */
    public function purge($days, $plainDays = 2)
    {
        $now = $this->clock->now();
        $active = self::marks(self::ACTIVE);
        $ids = $this->run("SELECT id FROM opencallback_calls WHERE state NOT IN ($active) AND updated_at < ?",
            array_merge(self::ACTIVE, [$now - $days * 86400]))->fetchAll(\PDO::FETCH_COLUMN);
        // Calls that only ever waited and were answered or left have nothing to report.
        $plain = $this->run("SELECT id FROM opencallback_calls WHERE state NOT IN ($active) AND updated_at < ?"
            . ' AND requested_at IS NULL AND rescues = 0 AND texts_sent = 0',
            array_merge(self::ACTIVE, [$now - $plainDays * 86400]))->fetchAll(\PDO::FETCH_COLUMN);
        $this->deleteCalls(array_values(array_unique(array_merge($ids, $plain))));
        $this->run('DELETE FROM opencallback_texts WHERE call_id IS NULL AND at < ?', [$now - $days * 86400]);
        $this->run('DELETE FROM opencallback_inbox WHERE processed = 1 AND received_at < ?', [$now - 7 * 86400]);
        $this->run("DELETE FROM opencallback_numbers WHERE status = 'landline' AND updated_at < ?", [$now - 90 * 86400]);
    }

    // ---- history --------------------------------------------------------------------------

    public function event($callId, $event, $detail = '')
    {
        $f = self::fit(['event' => (string) $event, 'detail' => (string) $detail], ['event' => 30, 'detail' => 250]);
        $this->run('INSERT INTO opencallback_events (call_id, at, event, detail) VALUES (?, ?, ?, ?)',
            [$callId, $this->clock->now(), $f['event'], $f['detail']]);
    }

    /**
     * How often a FreePBX queue repeats its own announcement (the break-out menu's), in seconds.
     * 0 when it does not, or when FreePBX's queue settings are not in this database.
     */
    public function queueAnnounceEvery($queue)
    {
        try {
            return max(0, (int) $this->run("SELECT data FROM queues_details WHERE id = ? AND keyword = 'periodic-announce-frequency'",
                [(string) $queue])->fetchColumn());
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public function eventsForCall($callId)
    {
        return $this->rows('SELECT * FROM opencallback_events WHERE call_id = ? ORDER BY id', [$callId]);
    }

    // ---- texts ----------------------------------------------------------------------------

    public function logText($callId, $direction, $number, $kind, $body, $status, $sid = '', $error = '')
    {
        $f = self::fit(['number' => (string) $number, 'kind' => (string) $kind, 'body' => (string) $body, 'status' => (string) $status,
            'sid' => (string) $sid, 'error' => (string) $error],
            ['number' => 20, 'kind' => 20, 'body' => 2000, 'status' => 20, 'sid' => 64, 'error' => 160]);
        $this->run('INSERT INTO opencallback_texts (call_id, at, direction, number, kind, body, status, sid, error)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$callId, $this->clock->now(), $direction, $f['number'], $f['kind'], $f['body'], $f['status'], $f['sid'], $f['error']]);
        return (int) $this->pdo->lastInsertId();
    }

    public function textsForCall($callId)
    {
        return $this->rows('SELECT * FROM opencallback_texts WHERE call_id = ? ORDER BY id', [$callId]);
    }

    public function recentTexts($limit = 200)
    {
        return $this->rows('SELECT * FROM opencallback_texts ORDER BY id DESC LIMIT ' . (int) $limit);
    }

    /** Sent texts whose fate is not known yet. */
    public function textsAwaitingDelivery($since)
    {
        return $this->rows("SELECT * FROM opencallback_texts WHERE direction = 'out' AND status = 'sent' AND sid <> '' AND at >= ?"
            . ' ORDER BY id', [$since]);
    }

    public function setTextStatus($id, $status)
    {
        $this->run('UPDATE opencallback_texts SET status = ? WHERE id = ?', [$status, $id]);
    }

    /** Remember that a text has reached this number. */
    public function markDelivered($number)
    {
        $r = $this->one('SELECT * FROM opencallback_numbers WHERE number = ?', [$number]);
        if ($r) {
            $this->run('UPDATE opencallback_numbers SET delivered = 1 WHERE number = ?', [$number]);
        } else {
            $this->run("INSERT INTO opencallback_numbers (number, status, delivered, updated_at) VALUES (?, '', 1, ?)",
                [$number, $this->clock->now()]);
        }
    }

    public function everDelivered($number)
    {
        $r = $this->one('SELECT * FROM opencallback_numbers WHERE number = ?', [$number]);
        return $r && $r['delivered'] === 1;
    }

    /** When any text last went out to this number, or 0. */
    public function lastTextTo($number)
    {
        return (int) $this->run("SELECT MAX(at) FROM opencallback_texts WHERE number = ? AND direction = 'out' AND status <> 'failed'",
            [$number])->fetchColumn();
    }

    /** When a text of this kind last went to this number, or 0. */
    public function lastTextAt($number, $kind)
    {
        return (int) $this->run("SELECT MAX(at) FROM opencallback_texts WHERE number = ? AND kind = ? AND direction = 'out'",
            [$number, $kind])->fetchColumn();
    }

    /** Texts since $since: how many went out (sent) and how many did not (failed). */
    public function textCounts($since)
    {
        $out = ['sent' => 0, 'failed' => 0];
        foreach ($this->run("SELECT status, COUNT(*) n FROM opencallback_texts WHERE direction = 'out' AND at >= ? GROUP BY status",
            [$since]) as $r) {
            $key = in_array($r['status'], ['sent', 'delivered'], true) ? 'sent' : 'failed';
            $out[$key] += (int) $r['n'];
        }
        return $out;
    }

    /** @return string '' | optout | landline */
    public function numberStatus($number)
    {
        $r = $this->one('SELECT * FROM opencallback_numbers WHERE number = ?', [$number]);
        if (!$r) {
            return '';
        }
        if ($r['status'] === 'landline' && $r['updated_at'] < $this->clock->now() - 90 * 86400) {
            return '';
        }
        return $r['status'];
    }

    public function setNumberStatus($number, $status)
    {
        $delivered = $this->everDelivered($number) ? 1 : 0;
        $this->run('DELETE FROM opencallback_numbers WHERE number = ?', [$number]);
        if ($status !== '' || $delivered) {
            $this->run('INSERT INTO opencallback_numbers (number, status, delivered, updated_at) VALUES (?, ?, ?, ?)',
                [$number, $status, $delivered, $this->clock->now()]);
        }
    }

    // ---- incoming texts -------------------------------------------------------------------

    /** @return bool false when this text was already stored */
    public function inboxAdd($sid, $from, $to, $body, $at)
    {
        if ($sid === '' || strlen($sid) > 64) {
            $sid = 'x' . md5($sid . '|' . $from . '|' . $body . '|' . $at);
        }
        $f = self::fit(['from' => (string) $from, 'to' => (string) $to, 'body' => (string) $body],
            ['from' => 20, 'to' => 20, 'body' => 2000]);
        list($from, $to, $body) = [$f['from'], $f['to'], $f['body']];
        if ($this->run('SELECT id FROM opencallback_inbox WHERE sid = ?', [$sid])->fetchColumn()) {
            return false;
        }
        try {
            $this->run('INSERT INTO opencallback_inbox (sid, sender, recipient, body, received_at, processed) VALUES (?, ?, ?, ?, ?, 0)',
                [$sid, $from, $to, $body, $at]);
        } catch (\PDOException $e) {
            return false;
        }
        return true;
    }

    public function inboxPending()
    {
        return $this->rows('SELECT * FROM opencallback_inbox WHERE processed = 0 ORDER BY id');
    }

    public function inboxDone($id)
    {
        $this->run('UPDATE opencallback_inbox SET processed = 1 WHERE id = ?', [$id]);
    }

    // ---- settings -------------------------------------------------------------------------

    public function setting($key, $default = '')
    {
        $v = $this->run('SELECT value FROM opencallback_settings WHERE keyword = ?', [$key])->fetchColumn();
        return ($v === false || $v === null) ? $default : $v;
    }

    public function setSetting($key, $value)
    {
        // One statement, so a reader never finds the setting missing in between.
        $this->run('INSERT INTO opencallback_settings (keyword, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$key, (string) $value]);
    }

    public function settings()
    {
        $out = [];
        foreach ($this->run('SELECT keyword, value FROM opencallback_settings') as $r) {
            $out[$r['keyword']] = $r['value'];
        }
        return $out;
    }

    // ---- profiles -------------------------------------------------------------------------

    /** @return int the profile's id */
    public function saveProfile($id, $name, array $settings)
    {
        $json = json_encode(Profile::merge($settings));
        if ($id) {
            $this->run('UPDATE opencallback_config SET name = ?, settings = ? WHERE id = ?', [$name, $json, $id]);
            return (int) $id;
        }
        $this->run('INSERT INTO opencallback_config (name, settings) VALUES (?, ?)', [$name, $json]);
        return (int) $this->pdo->lastInsertId();
    }

    private static function profileRow($r)
    {
        if (!$r) {
            return null;
        }
        $saved = json_decode((string) $r['settings'], true);
        return ['id' => (int) $r['id'], 'name' => $r['name']] + Profile::merge(is_array($saved) ? $saved : []);
    }

    public function profile($id)
    {
        if (!$id) {
            return null;
        }
        return self::profileRow($this->run('SELECT * FROM opencallback_config WHERE id = ?', [$id])->fetch(\PDO::FETCH_ASSOC));
    }

    public function profiles()
    {
        $out = [];
        foreach ($this->run('SELECT * FROM opencallback_config ORDER BY name, id')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = self::profileRow($r);
        }
        return $out;
    }

    public function deleteProfile($id)
    {
        $this->run('DELETE FROM opencallback_config WHERE id = ?', [$id]);
        $this->run('DELETE FROM opencallback_queues WHERE cbid = ?', [$id]);
    }

    public function linkQueue($queue, $cbid)
    {
        $this->run('DELETE FROM opencallback_queues WHERE queue = ?', [$queue]);
        if ($cbid) {
            $this->run('INSERT INTO opencallback_queues (queue, cbid) VALUES (?, ?)', [$queue, $cbid]);
        }
    }

    /** Link exactly these queues to the profile. */
    public function setProfileQueues($cbid, array $queues)
    {
        $this->run('DELETE FROM opencallback_queues WHERE cbid = ?', [$cbid]);
        foreach (array_unique(array_filter(array_map('strval', $queues), 'strlen')) as $q) {
            $this->linkQueue($q, $cbid);
        }
    }

    /** @return array queue => profile id */
    public function queueLinks()
    {
        $out = [];
        foreach ($this->run('SELECT queue, cbid FROM opencallback_queues ORDER BY queue') as $r) {
            $out[(string) $r['queue']] = (int) $r['cbid'];
        }
        return $out;
    }

    /**
     * The queues the module watches over, with the profile that governs each: queues linked to a
     * profile, and the queues profiles send returning callers to. These get the join step, can be
     * given commands, and have a Front of queue destination.
     *
     * @return array queue => profile id
     */
    public function watchedQueues()
    {
        $queues = $this->queueLinks();
        foreach ($this->profiles() as $p) {
            if ($p['cbqueue'] !== '' && !isset($queues[$p['cbqueue']])) {
                $queues[(string) $p['cbqueue']] = $p['id'];
            }
        }
        return $queues;
    }

    public function queueProfile($queue)
    {
        $id = $this->run('SELECT cbid FROM opencallback_queues WHERE queue = ?', [$queue])->fetchColumn();
        return $id ? $this->profile($id) : null;
    }
}
