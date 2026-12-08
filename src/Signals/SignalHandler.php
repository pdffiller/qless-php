<?php

namespace Qless\Signals;

use Psr\Log\LoggerInterface;
use Seld\Signal\SignalHandler as BaseHandler;

/**
 * Qless\Signals\SignalHandler
 *
 * seld/signal-handler 2 holds each handler through a weak reference and stops listening when the
 * handler object dies. This class keeps the handler it creates, so the signals of a worker stay
 * handled until unregister().
 *
 * @package Qless\Signals
 */
class SignalHandler
{
    const KNOWN_SIGNALS = [
        SIGTERM,
        SIGINT,
        SIGQUIT,
        SIGUSR1,
        SIGUSR2,
        SIGCONT,
    ];

    /** @var BaseHandler|null */
    private static $handler = null;

    /**
     * Register a handler for the signals.
     *
     * The callback gets the signal number and the signal name, as in seld/signal-handler 1.
     *
     * @param  string[]|int[]|null                                     $signals
     * @param  LoggerInterface|callable(int, string): void|null       $loggerOrCallback
     * @return BaseHandler
     */
    public static function create(?array $signals = null, $loggerOrCallback = null): BaseHandler
    {
        self::releaseHandler();

        if (is_callable($loggerOrCallback)) {
            $callback = $loggerOrCallback;
            $loggerOrCallback = static function (string $signalName) use ($callback): void {
                $callback(constant($signalName), $signalName);
            };
        }

        self::$handler = BaseHandler::create(self::knownSignals($signals), $loggerOrCallback);

        return self::$handler;
    }

    /**
     * Clear all previously registered signal handlers.
     *
     * @param  string[]|int[]|null $signals
     * @return void
     */
    public static function unregister(?array $signals = null): void
    {
        self::releaseHandler();

        if (empty($signals)) {
            $signals = self::KNOWN_SIGNALS;
        }

        foreach ($signals as $signal) {
            if (is_string($signal)) {
                // skip missing signals, for example OSX does not have all signals
                if (!defined($signal)) {
                    continue;
                }

                $signal = constant($signal);
            }

            pcntl_signal($signal, SIG_DFL);
        }
    }

    /**
     * Creates a human readable pcntl signal name by its code.
     *
     * @param  int $signal
     * @return string
     */
    public static function sigName(int $signal): string
    {
        $signals = [
            'SIGHUP', 'SIGINT', 'SIGQUIT', 'SIGILL', 'SIGTRAP', 'SIGABRT', 'SIGIOT', 'SIGBUS',
            'SIGFPE', 'SIGKILL', 'SIGUSR1', 'SIGSEGV', 'SIGUSR2', 'SIGPIPE', 'SIGALRM', 'SIGTERM',
            'SIGSTKFLT', 'SIGCLD', 'SIGCHLD', 'SIGCONT', 'SIGSTOP', 'SIGTSTP', 'SIGTTIN', 'SIGTTOU',
            'SIGURG', 'SIGXCPU', 'SIGXFSZ', 'SIGVTALRM', 'SIGPROF', 'SIGWINCH', 'SIGPOLL', 'SIGIO',
            'SIGPWR', 'SIGSYS', 'SIGBABY',
        ];

        foreach ($signals as $name) {
            if (defined($name) && constant($name) === $signal) {
                return $name;
            }
        }

        return 'UNKNOWN';
    }

    private static function releaseHandler(): void
    {
        if (self::$handler !== null) {
            self::$handler->unregister();
            self::$handler = null;
        }
    }

    /**
     * seld/signal-handler 1 skipped the signals that the OS does not define. Version 2 throws for an
     * unknown name, so this keeps the old behaviour.
     *
     * @param  string[]|int[]|null $signals
     * @return string[]|int[]|null
     */
    private static function knownSignals(?array $signals): ?array
    {
        if ($signals === null) {
            return null;
        }

        return array_values(array_filter(
            $signals,
            static fn ($signal): bool => is_int($signal) || defined($signal)
        ));
    }
}
