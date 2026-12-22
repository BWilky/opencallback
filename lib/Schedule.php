<?php
namespace FreePBX\modules\Opencallback;

class Schedule
{
    /**
     * Is $at inside the daily window from $start up to (not including) $end, both "HH:MM"?
     * The window may run past midnight. An empty window, or one that starts when it ends, is always open.
     */
    public static function inWindow($start, $end, $at, $timezone)
    {
        $s = self::minutes($start);
        $e = self::minutes($end);
        if ($s === null || $e === null || $s === $e) {
            return true;
        }
        $d = new \DateTime('@' . (int) $at);
        $d->setTimezone(self::zone($timezone));
        $now = (int) $d->format('G') * 60 + (int) $d->format('i');
        return $s < $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e);
    }

    /** A time of day for a text, like "3:45 PM". */
    public static function clock($at, $timezone)
    {
        $d = new \DateTime('@' . (int) $at);
        $d->setTimezone(self::zone($timezone));
        return $d->format('g:i A');
    }

    public static function zone($timezone)
    {
        try {
            return new \DateTimeZone($timezone !== '' && $timezone !== null ? $timezone : date_default_timezone_get());
        } catch (\Exception $e) {
            return new \DateTimeZone('UTC');
        }
    }

    private static function minutes($hm)
    {
        if (!preg_match('/^\s*(\d{1,2}):(\d{2})/', (string) $hm, $m) || $m[1] > 23 || $m[2] > 59) {
            return null;
        }
        return (int) $m[1] * 60 + (int) $m[2];
    }
}
