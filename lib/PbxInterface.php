<?php
namespace FreePBX\modules\Opencallback;

/**
 * What the engine needs from the phone system.
 */
interface PbxInterface
{
    /**
     * Start a call back. The answer arrives later through Engine::onOriginateResponse().
     *
     * @param array $call session, attempt, dial, cid, timeout, context, queue
     * @return bool false if the request could not be sent
     */
    public function originate(array $call);

    /**
     * Speak a place in line to a caller who is waiting, without taking them out of the queue.
     *
     * @param int    $callId  the call's record
     * @param string $channel the caller's channel, as the queue names it
     * @param int    $place   the place to say
     * @return bool false if the request could not be sent
     */
    public function say($callId, $channel, $place);

    /** Cut short what is being said to this call's caller: an agent answered, or they left the queue. */
    public function stopSaying($callId);
}
