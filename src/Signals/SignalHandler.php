<?php

namespace Qless\Signals;

use Psr\Log\LoggerInterface;
use Seld\Signal\SignalHandler as BaseHandler;

/**
 * Qless\Signals\SignalHandler
 *
 * seld/signal-handler 2 holds each handler through a weak reference and stops listening when the
 * handler object dies. This class keeps every handler it creates, so the signals of a worker stay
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

    /**
     * The handlers that create() made since the last unregister(), oldest first.
     *
     * @var list<array{handler: BaseHandler, signals: list<int>, callback: LoggerInterface|callable|null}>
     */
    private static $registrations = [];

    /**
     * Register a handler for the signals.
     *
     * The callback gets the signal number and the signal name, as in seld/signal-handler 1. Handlers from
     * earlier calls stay registered. When two handlers listen to the same signal, the newer one gets it.
     *
     * @param  string[]|int[]|null                                     $signals
     * @param  LoggerInterface|callable(int, string): void|null       $loggerOrCallback
     * @return BaseHandler
     */
    public static function create(?array $signals = null, $loggerOrCallback = null): BaseHandler
    {
        if (is_callable($loggerOrCallback)) {
            $callback = $loggerOrCallback;
            $loggerOrCallback = static function (string $signalName) use ($callback): void {
                $callback(constant($signalName), $signalName);
            };
        }

        $signals = self::signalNumbers($signals ?? [SIGINT, SIGTERM]);
        $handler = BaseHandler::create($signals, $loggerOrCallback);

        self::$registrations[] = [
            'handler'  => $handler,
            'signals'  => $signals,
            'callback' => $loggerOrCallback,
        ];

        return $handler;
    }

    /**
     * Clear the signal handlers.
     *
     * Without a list, this clears every handler and resets KNOWN_SIGNALS. With a list, the other signals
     * stay handled, and the handlers that create() returned for them are replaced.
     *
     * @param  string[]|int[]|null $signals
     * @return void
     */
    public static function unregister(?array $signals = null): void
    {
        if (empty($signals)) {
            self::release(self::$registrations);
            self::$registrations = [];
            $signals = self::KNOWN_SIGNALS;
        } else {
            self::removeSignals(self::signalNumbers($signals));
        }

        foreach (self::signalNumbers($signals) as $signal) {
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

    /**
     * seld/signal-handler 2 cannot remove one signal from a handler, so every registration gets a new
     * handler for the signals it keeps. The new handlers are created before the old ones are released, so
     * a kept signal is never reset to its default action. They are created in the original order, so the
     * newest registration still gets a shared signal first.
     *
     * @param  list<int> $removed
     * @return void
     */
    private static function removeSignals(array $removed): void
    {
        $old = self::$registrations;
        $affected = array_filter(
            $old,
            static fn (array $registration): bool => array_intersect($registration['signals'], $removed) !== []
        );

        if ($affected === []) {
            return;
        }

        self::$registrations = [];
        foreach ($old as $registration) {
            $kept = array_values(array_diff($registration['signals'], $removed));
            if ($kept === []) {
                continue;
            }

            self::$registrations[] = [
                'handler'  => BaseHandler::create($kept, $registration['callback']),
                'signals'  => $kept,
                'callback' => $registration['callback'],
            ];
        }

        self::release($old);
    }

    /**
     * @param  list<array{handler: BaseHandler}> $registrations
     * @return void
     */
    private static function release(array $registrations): void
    {
        foreach ($registrations as $registration) {
            $registration['handler']->unregister();
        }
    }

    /**
     * seld/signal-handler 1 skipped the signals that the OS does not define. Version 2 throws for an
     * unknown name, so this keeps the old behaviour.
     *
     * Version 2 finds the handler by the last name that ALL_SIGNALS gives a number. A handler for
     * SIGABRT never gets signal 6, because version 2 calls it SIGIOT on Linux (SIGCLD and SIGPOLL too).
     * A number has one name, so the names become numbers here.
     *
     * @param  string[]|int[] $signals
     * @return list<int>
     */
    private static function signalNumbers(array $signals): array
    {
        $numbers = [];
        foreach ($signals as $signal) {
            if (is_int($signal)) {
                $numbers[] = $signal;
            } elseif (defined($signal)) {
                $numbers[] = constant($signal);
            }
        }

        return array_values(array_unique($numbers));
    }
}
