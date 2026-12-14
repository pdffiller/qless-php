<?php

namespace Qless\Tests\Stubs;

use Qless\Jobs\BaseJob;
use Qless\Jobs\PerformAwareInterface;

class LargeFatalErrorJobHandler implements PerformAwareInterface
{
    public function perform(BaseJob $job): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');

        $function = 'fx' . str_repeat('я', 512 * 1024);
        eval("function {$function}() {}");
        eval("function {$function}() {}");
    }
}
