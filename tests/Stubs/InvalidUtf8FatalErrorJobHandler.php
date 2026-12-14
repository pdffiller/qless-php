<?php

namespace Qless\Tests\Stubs;

use Qless\Jobs\BaseJob;
use Qless\Jobs\PerformAwareInterface;

class InvalidUtf8FatalErrorJobHandler implements PerformAwareInterface
{
    public function perform(BaseJob $job): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');

        eval("function f\xff() {}");
        eval("function f\xff() {}");
    }
}
