<?php
namespace FreePBX\modules\Opencallback;

/**
 * When a place-in-line text is due. Rules: first_after and min_gap in seconds, min_places,
 * comeback_place, max_texts.
 */
class TextRules
{
    /**
     * For a caller waiting on the line.
     *
     * @return string|null first | moving | comeback
     */
    public static function onHold(array $call, $place, array $rules, $now)
    {
        if (!$call['first_text_sent']) {
            $waited = $now - $call['joined_at'];
            return ($waited >= $rules['first_after'] && $place > $rules['comeback_place']) ? 'first' : null;
        }
        if ($place <= $rules['comeback_place']) {
            return $call['comeback_sent'] ? null : 'comeback';
        }
        return self::movedEnough($call, $place, $rules, $now) ? 'moving' : null;
    }

    /**
     * For a caller whose place is saved for a call back. Their first text is the confirmation.
     *
     * @return string|null cb_moving
     */
    public static function saved(array $call, $place, array $rules, $now)
    {
        if (!$call['first_text_sent']) {
            return null;
        }
        return self::movedEnough($call, $place, $rules, $now) ? 'cb_moving' : null;
    }

    private static function movedEnough(array $call, $place, array $rules, $now)
    {
        if ($call['texts_sent'] >= $rules['max_texts'] || $call['last_text_at'] === null || $call['last_text_place'] === null) {
            return false;
        }
        return ($now - $call['last_text_at'] >= $rules['min_gap'])
            && ($call['last_text_place'] - $place >= $rules['min_places']);
    }
}
