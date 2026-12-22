<?php
namespace FreePBX\modules\Opencallback;

/**
 * The true line for one queue: the callers waiting on the phone, in the order the queue has them,
 * with every saved place slotted in where it would be had that caller stayed on the line.
 *
 * Each entry: id, real (on the line now), pos (place in the queue itself, for real entries),
 * prio (queue priority), joined (when the caller first joined), state, and optionally seq (a number
 * that grows with the order calls were first seen in, to settle ties).
 */
class Line
{
    private $order = [];
    private $place = [];
    private $rank = [];

    public static function build(array $entries)
    {
        $line = new self();
        list($real, $saved) = self::split($entries);
        $i = 0;
        $j = 0;
        $merged = [];
        while ($i < count($real) || $j < count($saved)) {
            if ($j >= count($saved)) {
                $merged[] = $real[$i++];
            } elseif ($i >= count($real) || self::before($saved[$j], $real[$i])) {
                $merged[] = $saved[$j++];
            } else {
                $merged[] = $real[$i++];
            }
        }
        $taking = 0;
        foreach ($merged as $n => $e) {
            $line->order[] = $e['id'];
            $line->place[$e['id']] = $n + 1;
            $line->rank[$e['id']] = $taking + 1;
            if ($e['real'] || $e['state'] === 'calling') {
                $taking++;
            }
        }
        return $line;
    }

    /**
     * Where in the queue itself a returning caller belongs: one more than the number of callers
     * on the line who are ahead of them.
     */
    public static function insertPosition(array $entries, array $returning)
    {
        list($real) = self::split($entries);
        $ahead = 0;
        foreach ($real as $r) {
            if (self::before($returning, $r)) {
                break;
            }
            $ahead++;
        }
        return $ahead + 1;
    }

    private static function split(array $entries)
    {
        $real = [];
        $saved = [];
        foreach ($entries as $e) {
            if (!empty($e['real'])) {
                $real[] = $e;
            } else {
                $saved[] = $e;
            }
        }
        usort($real, function ($a, $b) {
            return $a['pos'] <=> $b['pos'];
        });
        usort($saved, function ($a, $b) {
            return [-$a['prio'], $a['joined'], $a['seq'] ?? 0, (string) $a['id']]
                <=> [-$b['prio'], $b['joined'], $b['seq'] ?? 0, (string) $b['id']];
        });
        return [$real, $saved];
    }

    /** Would a saved place be ahead of this caller on the line? */
    private static function before(array $saved, array $real)
    {
        if ($saved['prio'] !== $real['prio']) {
            return $saved['prio'] > $real['prio'];
        }
        if ($saved['joined'] !== $real['joined']) {
            return $saved['joined'] < $real['joined'];
        }
        // Joined in the same second: "seq" (the order the calls were first seen in) decides.
        return ($saved['seq'] ?? 0) <= ($real['seq'] ?? 0);
    }

    /** @return array ids from the front of the line to the back */
    public function order()
    {
        return $this->order;
    }

    /** @return int|null the place in line, counting everyone ahead */
    public function place($id)
    {
        return $this->place[$id] ?? null;
    }

    /**
     * @return int|null the place counting only those ahead who will take an agent soon: callers on
     *                  the line and call backs that are ringing
     */
    public function rank($id)
    {
        return $this->rank[$id] ?? null;
    }

    public function size()
    {
        return count($this->order);
    }
}
