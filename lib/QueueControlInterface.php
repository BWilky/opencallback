<?php
namespace FreePBX\modules\Opencallback;

/**
 * What moving callers (Moves) needs from the phone system.
 *
 * Each request returns false when it could not be sent. The answers to requests that carry a tag
 * arrive later through Moves::onReply($tag, $ok, $text).
 */
interface QueueControlInterface
{
    /** Ask for a fresh picture of every queue. It arrives through Moves::onPicture(). */
    public function refresh();

    /**
     * Change a waiting caller's queue priority and seat them where that priority puts them, now,
     * without their leaving the queue.
     *
     * @param string $channel the caller's channel, as the queue names it
     */
    public function reseat($queue, $channel, $priority, $tag);

    /** Read a channel variable or function, such as CALLERID(num). The value is the answer's text. */
    public function getVar($channel, $name, $tag);

    public function setVar($channel, $name, $value, $tag);

    /** Send a live call to the queue's normal entry, as if it had just been routed there. */
    public function redirect($channel, $queue, $tag);

    /** Send an event to every program listening to the phone system. */
    public function emit($event, array $fields);
}
