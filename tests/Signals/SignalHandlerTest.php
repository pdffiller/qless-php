<?php

namespace Qless\Tests\Signals;

use Qless\Tests\QlessTestCase;
use Qless\Signals\SignalHandler;

/**
 * Qless\Tests\Signals\SignalHandlerTest
 *
 * @package Qless\Tests\Signals
 */
class SignalHandlerTest extends QlessTestCase
{
    /**
     * @test
     * @dataProvider signalDataProvider
     *
     * @param int    $signal
     * @param string $expected
     */
    public function shouldGetSignalName(int $signal, string $expected): void
    {
        self::assertEquals($expected, SignalHandler::sigName($signal));
    }

    /**
     * @test
     */
    public function shouldPassTheSignalNumberAndNameToTheCallback(): void
    {
        $received = [];

        SignalHandler::create(['SIGNOTEXISTING', SIGUSR2], function (int $signal, string $name) use (&$received) {
            $received[] = [$signal, $name];
        });

        \posix_kill(\posix_getpid(), SIGUSR2);
        SignalHandler::unregister([SIGUSR2]);

        self::assertSame([[SIGUSR2, 'SIGUSR2']], $received);
    }

    public function signalDataProvider(): array
    {
        return [
            [300,     'UNKNOWN'],
            [SIGUSR1, 'SIGUSR1'],
            [SIGBUS,  'SIGBUS'],
            [SIGXCPU, 'SIGXCPU'],
            [1,       'SIGHUP' ],
            [-999999, 'UNKNOWN'],
        ];
    }
}
