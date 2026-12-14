<?php

namespace Qless\Tests\Stubs;

use Qless\Jobs\BaseJob;
use Qless\Jobs\PerformAwareInterface;

class CompleteThenExitJobHandler implements PerformAwareInterface
{
    public function perform(BaseJob $job): void
    {
        $job->complete();

        exit(1);
    }
}
