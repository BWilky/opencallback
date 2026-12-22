<?php
namespace FreePBX\modules\Opencallback;

class SystemClock implements ClockInterface
{
    public function now()
    {
        return time();
    }
}
