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
}
