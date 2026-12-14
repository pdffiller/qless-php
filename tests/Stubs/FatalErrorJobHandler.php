<?php

namespace Qless\Tests\Stubs;

use Qless\Jobs\BaseJob;
use Qless\Jobs\PerformAwareInterface;

class FatalErrorJobHandler implements PerformAwareInterface
{
    public function perform(BaseJob $job): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        ini_set('memory_limit', (string) (memory_get_usage() + 4 * 1024 * 1024));

        str_repeat('x', 16 * 1024 * 1024);
    }
}
