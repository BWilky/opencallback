<?php
namespace FreePBX\modules\Opencallback;

interface ClockInterface
{
    /** @return int the time now, in seconds since 1970 */
    public function now();
}
