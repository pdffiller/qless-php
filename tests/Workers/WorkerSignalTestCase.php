<?php

namespace Qless\Tests\Workers;

use Qless\Tests\QlessTestCase;
use Qless\Tests\Stubs\SignalWorker;

/**
 * Qless\Tests\Workers\WorkerSignalTest
 *
 * @package Qless\Tests\Workers
 */
abstract class WorkerSignalTestCase extends QlessTestCase
{
    abstract protected function getWorker(): SignalWorker;

    abstract public static function signalDataProvider(): array;

    /**
     * @param int $signal
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('signalDataProvider')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldHandleSignalAction(int $signal, string $expected): void
    {
        $worker = $this->getWorker();

        $worker->run();

        self::assertNotSame(SIG_DFL, \pcntl_signal_get_handler($signal));
        \posix_kill(\posix_getpid(), $signal);

        self::assertEquals($expected, $worker->getLastSignalAction());
    }
}
