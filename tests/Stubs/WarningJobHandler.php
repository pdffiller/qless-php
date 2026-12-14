<?php

namespace Qless\Tests\Stubs;

use Qless\Jobs\BaseJob;
use Qless\Jobs\PerformAwareInterface;

class WarningJobHandler implements PerformAwareInterface
{
    public function perform(BaseJob $job): void
    {
        @trigger_error('A warning that error_get_last() keeps', E_USER_WARNING);

        $job->complete();
    }
}
