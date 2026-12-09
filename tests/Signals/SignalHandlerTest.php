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

    /**
     * @test
     */
    public function shouldKeepTheHandlerOfAnEarlierCreate(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1], function (int $signal) use (&$received) {
            $received[] = $signal;
        });
        SignalHandler::create([SIGUSR2], function () {
        });

        // Without a handler, SIGUSR1 ends the PHPUnit process.
        self::assertNotSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR1));
        \posix_kill(\posix_getpid(), SIGUSR1);
        SignalHandler::unregister();

        self::assertSame([SIGUSR1], $received);
    }

    /**
     * @test
     */
    public function shouldKeepTheOtherSignalsAfterAPartialUnregister(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1, SIGUSR2], function (int $signal) use (&$received) {
            $received[] = $signal;
        });
        SignalHandler::unregister([SIGUSR2]);

        self::assertSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR2));
        self::assertNotSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR1));

        \posix_kill(\posix_getpid(), SIGUSR1);
        SignalHandler::unregister();

        self::assertSame([SIGUSR1], $received);
        self::assertSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR1));
    }

    /**
     * SIGCHLD is ignored by default, so the process survives if the handler misses it.
     *
     * @test
     */
    public function shouldHandleASignalRegisteredByItsAliasName(): void
    {
        if (!defined('SIGCLD')) {
            self::markTestSkipped('The OS does not define SIGCLD.');
        }

        $received = [];

        SignalHandler::create(['SIGCLD'], function (int $signal) use (&$received) {
            $received[] = $signal;
        });

        \posix_kill(\posix_getpid(), SIGCHLD);
        SignalHandler::unregister(['SIGCLD']);

        self::assertSame([SIGCHLD], $received);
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
