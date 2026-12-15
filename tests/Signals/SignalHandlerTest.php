<?php

namespace Qless\Tests\Signals;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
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
     * The default action of this signal is to ignore it. So the process survives a signal that no handler gets.
     */
    private const IGNORED_SIGNAL = SIGWINCH;

    /**
     * @param int    $signal
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('signalDataProvider')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGetSignalName(int $signal, string $expected): void
    {
        self::assertEquals($expected, SignalHandler::sigName($signal));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldPassTheSignalNumberAndNameToTheCallback(): void
    {
        $received = [];

        SignalHandler::create(['SIGNOTEXISTING', SIGUSR2], function (int $signal, string $name) use (&$received) {
            $received[] = [$signal, $name];
        });

        self::sendToSelf(SIGUSR2);
        SignalHandler::unregister([SIGUSR2]);

        self::assertSame([[SIGUSR2, 'SIGUSR2']], $received);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldKeepTheHandlerOfAnEarlierCreate(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1], function (int $signal) use (&$received) {
            $received[] = $signal;
        });
        SignalHandler::create([SIGUSR2], function () {
        });

        self::sendToSelf(SIGUSR1);
        SignalHandler::unregister();

        self::assertSame([SIGUSR1], $received);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldKeepTheOtherSignalsAfterAPartialUnregister(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1, SIGUSR2], function (int $signal) use (&$received) {
            $received[] = $signal;
        });
        SignalHandler::unregister([SIGUSR2]);

        self::assertSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR2));
        self::assertNotSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR1));

        self::sendToSelf(SIGUSR1);
        SignalHandler::unregister();

        self::assertSame([SIGUSR1], $received);
        self::assertSame(SIG_DFL, \pcntl_signal_get_handler(SIGUSR1));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldKeepAForeignHandlerOfAKeptSignalAfterAPartialUnregister(): void
    {
        SignalHandler::create([SIGUSR1, SIGUSR2], function () {
        });
        $foreign = function () {
        };
        \pcntl_signal(SIGUSR1, $foreign);

        SignalHandler::unregister([SIGUSR2]);

        self::assertSame($foreign, \pcntl_signal_get_handler(SIGUSR1));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGiveASharedSignalToTheNewerHandlerAfterAPartialUnregister(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1, SIGUSR2], function () use (&$received) {
            $received[] = 'older';
        });
        SignalHandler::create([SIGUSR1], function () use (&$received) {
            $received[] = 'newer';
        });
        SignalHandler::unregister([SIGUSR2]);

        self::sendToSelf(SIGUSR1);

        self::assertSame(['newer'], $received);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNotCallTheCallbackOfAnUnregisteredHandler(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1], function () use (&$received) {
            $received[] = 'older';
        });
        $newer = SignalHandler::create([SIGUSR1], function () use (&$received) {
            $received[] = 'newer';
        });
        $newer->unregister();

        self::sendToSelf(SIGUSR1);

        self::assertSame(['older'], $received);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNotCreateAgainAHandlerThatTheCallerUnregistered(): void
    {
        $received = [];

        SignalHandler::create([SIGUSR1, SIGUSR2], function (int $signal) use (&$received) {
            $received[] = "older {$signal}";
        });
        $newer = SignalHandler::create([SIGUSR1, SIGUSR2], function (int $signal) use (&$received) {
            $received[] = "newer {$signal}";
        });
        $newer->unregister();

        SignalHandler::unregister([SIGUSR2]);
        self::sendToSelf(SIGUSR1);

        self::assertSame(['older ' . SIGUSR1], $received);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldRejectACallbackThatIsNotCallable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignalHandler::create([SIGUSR1], 'not a callable');
    }

    /**
     * SIGCHLD is ignored by default, so the process survives if the handler misses it.
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldHandleASignalRegisteredByItsAliasName(): void
    {
        if (!defined('SIGCLD')) {
            self::markTestSkipped('The OS does not define SIGCLD.');
        }

        $received = [];

        SignalHandler::create(['SIGCLD'], function (int $signal, string $name) use (&$received) {
            $received[] = [$signal, $name];
        });

        \posix_kill(\posix_getpid(), SIGCHLD);
        SignalHandler::unregister(['SIGCLD']);

        self::assertSame([[SIGCHLD, 'SIGCHLD']], $received);
    }

    /**
     * PHPUnit has its own SIGINT handler, and seld/signal-handler 2 installs one callable for all its signals.
     */
    #[DataProvider('defaultSignalsDataProvider')]
    #[Test]
    public function shouldHandleSigintAndSigtermByDefault(?array $signals): void
    {
        $received = [];

        SignalHandler::create($signals, function (int $signal) use (&$received) {
            $received[] = $signal;
        });

        self::assertSame(\pcntl_signal_get_handler(SIGTERM), \pcntl_signal_get_handler(SIGINT));
        self::sendToSelf(SIGTERM);

        self::assertSame([SIGTERM], $received);
    }

    public static function defaultSignalsDataProvider(): array
    {
        return [
            'no list'    => [null],
            'empty list' => [[]],
        ];
    }

    #[Test]
    public function shouldLogTheSignalWithALogger(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Received SIGUSR1');

        SignalHandler::create([SIGUSR1], $logger);

        self::sendToSelf(SIGUSR1);
    }

    #[Test]
    public function shouldClearASignalOutsideTheKnownSignals(): void
    {
        $received = [];

        // The test keeps the handler, so only unregister() can clear it.
        $handler = SignalHandler::create([self::IGNORED_SIGNAL], function (int $signal) use (&$received) {
            $received[] = $signal;
        });
        SignalHandler::unregister();

        \posix_kill(\posix_getpid(), self::IGNORED_SIGNAL);

        self::assertSame([], $received);
    }

    #[Test]
    public function shouldNotGiveASignalToAHandlerThatUnregisterCleared(): void
    {
        $received = [];

        SignalHandler::create([self::IGNORED_SIGNAL], function () use (&$received) {
            $received[] = 'older';
        });
        SignalHandler::unregister();
        $newer = SignalHandler::create([self::IGNORED_SIGNAL], function () use (&$received) {
            $received[] = 'newer';
        });
        $newer->unregister();

        \posix_kill(\posix_getpid(), self::IGNORED_SIGNAL);

        self::assertSame([], $received);
    }

    /**
     * Without a handler, the signal ends the PHPUnit process, and the report names no test.
     */
    private static function sendToSelf(int $signal): void
    {
        self::assertNotSame(SIG_DFL, \pcntl_signal_get_handler($signal));
        \posix_kill(\posix_getpid(), $signal);
    }

    public static function signalDataProvider(): array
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
