<?php
namespace FreePBX\modules\Opencallback;

/**
 * When a caller waiting on the line is told their place in line by the module.
 *
 * Asterisk's own "you are caller number ..." only counts callers on the line. With saved places
 * ahead, that number is too low, so the module can say the true one instead (see Engine::sayPlace).
 */
class SayRules
{
    /** About how long the spoken place takes, in seconds. */
    const LENGTH = 9;
    /** About how long the queue's own repeating announcement takes, in seconds. */
    const OFFER = 12;

    /**
     * Is it time to say a caller's place?
     *
     * @param int|null $saidAt     when it was last said to them (null: never)
     * @param int      $onLineAt   when they came onto the line this time
     * @param array    $rules      say_first_after, say_every (seconds)
     * @param int      $now
     * @param int      $queueEvery seconds between the queue's own repeating announcements (0: none)
     */
    public static function due($saidAt, $onLineAt, array $rules, $now, $queueEvery = 0)
    {
        $saidThisStay = $saidAt !== null && $saidAt >= $onLineAt;
        $waited = $saidThisStay ? $now - $saidAt : $now - $onLineAt;
        if ($waited < ($saidThisStay ? $rules['say_every'] : $rules['say_first_after'])) {
            return false;
        }
        return !self::clashes($now - $onLineAt, $queueEvery);
    }

    /**
     * Would speaking now run into the queue's own repeating announcement (the call back offer)?
     * The queue plays it every $queueEvery seconds, counted from when the caller joined.
     *
     * @param int $onLineFor  seconds the caller has been on the line
     */
    public static function clashes($onLineFor, $queueEvery)
    {
        $queueEvery = (int) $queueEvery;
        if ($queueEvery < self::LENGTH + self::OFFER + 5) {
            return false;   // none, or too often to fit in between: not worth waiting for
        }
        $rounds = intdiv((int) $onLineFor, $queueEvery);
        $into = $onLineFor % $queueEvery;
        if ($into >= $queueEvery - self::LENGTH) {
            return true;    // we would still be speaking when it starts
        }
        // The queue starts each round a little late; allow a second for every round so far.
        return $rounds > 0 && $into < self::OFFER + min($rounds, 15);
    }
}
