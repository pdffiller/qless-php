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
     * @var list<BaseHandler>
     */
    private static $handlers = [];

    /**
     * The callback gets the signal number and the name that seld/signal-handler 2 uses for this number,
     * for example SIGIOT for SIGABRT on Linux. Handlers from earlier calls stay registered. When two
     * handlers listen to the same signal, the newer one gets it.
     *
     * @param  string[]|int[]|null                                     $signals
     * @param  LoggerInterface|callable(int, string): void|null       $loggerOrCallback
     */
    public static function create(?array $signals = null, $loggerOrCallback = null): BaseHandler
    {
        if (is_callable($loggerOrCallback) && !$loggerOrCallback instanceof LoggerInterface) {
            $callback = $loggerOrCallback;
            $loggerOrCallback = static function (string $signalName) use ($callback): void {
                $callback(constant($signalName), $signalName);
            };
        }

        $handler = BaseHandler::create(self::signalNumbers($signals ?: [SIGINT, SIGTERM]), $loggerOrCallback);
        self::$handlers[] = $handler;

        return $handler;
    }

    /**
     * Without a list, this clears every handler and resets KNOWN_SIGNALS. With a list, this resets only the
     * listed signals, as in version 4 of this library, and the other signals stay handled.
     *
     * After a reset with a list, the handlers that create() returned before still hold the listed signals in
     * seld/signal-handler 2. Say create() makes a new handler for such a signal after the reset. If this new
     * handler is cleared with its own unregister(), an older handler gets the signal again.
     * unregister() without a list does not have this problem.
     *
     * @param  string[]|int[]|null $signals
     */
    public static function unregister(?array $signals = null): void
    {
        if (empty($signals)) {
            foreach (self::$handlers as $handler) {
                $handler->unregister();
            }
            self::$handlers = [];
            $signals = self::KNOWN_SIGNALS;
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
     * seld/signal-handler 1 skipped the names that PHP does not define. Version 2 throws for them, so this
     * skips them as before.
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
