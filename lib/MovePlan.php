<?php
namespace FreePBX\modules\Opencallback;

/**
 * Works out how to put someone at a place in a queue's line by changing queue priorities.
 *
 * Asterisk orders a queue by priority first. Changing a waiting caller's priority (with
 * "Immediate") re-seats them at the end of their new priority class without their leaving the
 * queue, and saved places are slotted into the line by priority too. So a move is a list of
 * priority changes. Priorities are kept strictly different between neighbours on purpose: callers
 * on hold and saved places settle ties differently, and strict values make the result exact for both.
 *
 * Nothing here touches the database or the phone system.
 */
final class MovePlan
{
    /** The first caller "sent to the front" gets this priority; each later one gets one less. */
    const FRONT = 100000;
    /** Anyone above this counts as sent to the front. */
    const FLOOR = 50000;
    /** The spacing used when priorities are handed out, so later moves usually find room. */
    const STEP = 10;

    /**
     * @param array      $line   the true line, front to back: each ['id' => mixed, 'prio' => int]
     * @param mixed      $id     the entry to move; an id that is not in $line is a call being put in
     * @param string|int $target 'front', or a place (1 is the very first)
     * @return array ['place' => int, 'prio' => int, 'changes' => [['id' => mixed, 'prio' => int], ...]]
     *               "changes" are requests to send, in the order to send them, and only name
     *               entries of $line. One may carry the priority the entry already has: Asterisk
     *               re-seats a caller at the end of their class even then. A call being put in is
     *               never among them; its priority is "prio".
     * @throws \InvalidArgumentException for a place below 1 or any other target
     */
    public static function plan(array $line, $id, $target)
    {
        $at = null;
        $others = [];
        foreach (array_values($line) as $i => $e) {
            if ($at === null && $e['id'] === $id) {
                $at = $i;
            } else {
                $others[] = $e;
            }
        }
        $inLine = $at !== null;
        $current = $inLine ? (int) $line[$at]['prio'] : 0;
        $done = function ($place, $prio, array $raised = [], $send = true) use ($id, $inLine) {
            if ($send && $inLine) {
                $raised[] = ['id' => $id, 'prio' => $prio];
            }
            return ['place' => $place, 'prio' => $prio, 'changes' => $raised];
        };

        if ($target === 'front') {
            if ($inLine && $current > self::FLOOR) {
                return $done($at + 1, $current, [], false);
            }
            $low = null;
            foreach ($others as $e) {
                if ($e['prio'] > self::FLOOR && ($low === null || $e['prio'] < $low)) {
                    $low = (int) $e['prio'];
                }
            }
            $prio = $low === null ? self::FRONT : max(self::FLOOR + 1, $low - 1);
            $place = 1;
            foreach ($others as $e) {
                if ($e['prio'] > $prio) {
                    $place++;
                }
            }
            return $done($place, $prio);
        }
        if (!is_int($target)) {
            throw new \InvalidArgumentException('a place is "front" or a whole number');
        }
        if ($target < 1) {
            throw new \InvalidArgumentException('the first place is 1');
        }
        $k = min($target, count($others) + 1);
        if ($inLine && $at + 1 === $k) {
            return $done($k, $current, [], false);
        }
        $ahead = array_slice($others, 0, $k - 1);
        $behind = array_slice($others, $k - 1);
        if (!$ahead && !$behind) {
            return $done($k, $current, [], false);
        }
        $lowAhead = null;
        foreach ($ahead as $e) {
            $lowAhead = $lowAhead === null ? (int) $e['prio'] : min($lowAhead, (int) $e['prio']);
        }
        $highBehind = -1;
        foreach ($behind as $e) {
            $highBehind = max($highBehind, (int) $e['prio']);
        }
        if (!$behind && !$inLine) {
            // A new call at the last place: with the lowest priority in the line it is seated at the
            // end, and as the newest it is last among saved places too. Nobody else is touched.
            // (Someone already in the line joined earlier than others, so for them only a
            // strictly lower priority holds the last place once saved places come into it.)
            return $done($k, $lowAhead);
        }
        if (!$ahead) {
            return $done($k, $highBehind + self::STEP);
        }
        if ($lowAhead - $highBehind >= 2) {
            return $done($k, $highBehind + min(self::STEP, intdiv($lowAhead - $highBehind, 2)));
        }
        // No room: the entry goes one step above those behind, and everyone ahead who is not
        // already higher is raised, each one step above the one behind them.
        $prio = $highBehind + self::STEP;
        $need = $prio;
        $raised = [];
        for ($i = count($ahead) - 1; $i >= 0; $i--) {
            if ($ahead[$i]['prio'] > $need) {
                $need = (int) $ahead[$i]['prio'];
            } else {
                $need += self::STEP;
                array_unshift($raised, ['id' => $ahead[$i]['id'], 'prio' => $need]);
            }
        }
        return $done($k, $prio, $raised);
    }
}
