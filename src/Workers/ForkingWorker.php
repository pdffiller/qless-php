<?php

namespace Qless\Workers;

use Closure;
use Psr\Log\LoggerInterface;
use Qless\Events\User\Worker as WorkerEvent;
use Qless\Exceptions\ErrorFormatter;
use Qless\Exceptions\QlessException;
use Qless\Exceptions\RuntimeException;
use Qless\Jobs\BaseJob;
use Qless\Signals\SignalHandler;
use Qless\Subscribers\SignalsAwareSubscriber;
use Qless\Subscribers\WatchdogSubscriber;
use UConverter;

/**
 * Qless\Workers\ForkingWorker
 *
 * @todo This class is still needs to be refactored.
 *
 * @package Qless\Workers
 */
final class ForkingWorker extends AbstractWorker implements ResourceLimitedWorkerInterface
{
    use JobLoopWorkerTrait;

    private const PROCESS_TYPE_MASTER = 0;
    private const PROCESS_TYPE_JOB = 1;
    private const PROCESS_TYPE_WATCHDOG = 2;

    /**
     * The master reads the socket only after the child ends. So the whole error must fit into the socket
     * buffer, which is 8 KiB on macOS. Else the write of the child waits for the master, and both wait forever.
     */
    private const MAX_ERROR_BYTES = 4096;

    private const FATAL_ERRORS =
        E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var int */
    private $processType = self::PROCESS_TYPE_MASTER;

    /**
     * Process ID of child worker processes.
     * @var ?int
     */
    private $childPID = null;

    /** @var ?int */
    private $watchdogPID = null;

    /** @var int */
    private $childProcesses = 0;

    /** @var string */
    private $who = 'master';

    /** @var resource[] */
    private $sockets = [];

    /** @var SignalsAwareSubscriber */
    private $signalsSubscriber;

    /**
     * {@inheritdoc}
     */
    public function onConstruct(): void
    {
        $this->signalsSubscriber = new SignalsAwareSubscriber($this->logger);
        $this->getEventsManager()->attach(WorkerEvent\AbstractWorkerEvent::getEntityName(), $this->signalsSubscriber);
    }

    /**
     * {@inheritdoc}
     */
    public function setLogger(LoggerInterface $logger): void
    {
        parent::setLogger($logger);

        $this->signalsSubscriber->setLogger($logger);
    }

    /**
     * {@inheritdoc}
     */
    public function perform(): void
    {
        $this->who = 'master:' . $this->name;
        $this->logContext = ['type' => $this->who, 'job.identifier' => null];

        $this->doJobLoop($this->client, $this->reserver, '{type}: ');
    }

    /**
     * {@inheritdoc}
     */
    protected function performWork(BaseJob $job): void
    {
        // fork processes
        $this->childStart();
        $this->watchdogStart($this->client->createSubscriber(['ql:log']));

        $this->title(
            sprintf(
                'Forked %d at %s',
                $this->childPID,
                (new \DateTime())->format('Y-m-d H:i:s')
            )
        );

        // Parent process, sit and wait
        while ($this->childProcesses > 0) {
            $status = null;
            $pid   = pcntl_wait($status, WUNTRACED);
            if ($pid > 0) {
                if ($pid === $this->childPID) {
                    $exited = $this->childProcessStatus($status);
                } elseif ($pid === $this->watchdogPID) {
                    $exited = $this->watchdogProcessStatus($status);
                } else {
                    if ($this->isShuttingDown()) {
                        break;
                    }
                    // unexpected?
                    $this->logger->info(sprintf("master received status for unknown PID %d; exiting\n", $pid));
                    exit(1);
                }

                if ($exited) {
                    --$this->childProcesses;
                    switch ($pid) {
                        case $this->childPID:
                            $this->childPID = null;
                            if ($this->watchdogPID) {
                                // shutdown watchdog immediately if child has exited
                                posix_kill($this->watchdogPID, SIGKILL);
                            }
                            break;

                        case $this->watchdogPID:
                            $this->watchdogPID = null;
                            break;
                    }
                }
            }
        }

        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets  = [];

        $old = error_reporting();
        error_reporting($old & ~E_NOTICE);
        try {
            $this->client->reconnect();
        } finally {
            error_reporting($old);
        }
    }


    /**
     * Forks and creates a socket pair for communication between parent and child process
     *
     * @param  \Socket|null $socket
     * @return int PID if master or 0 if child
     *
     * @throws RuntimeException
     */
    private function fork(&$socket): int
    {
        $pair = [];

        $domain = stripos(PHP_OS, 'WIN') === 0 ? AF_INET : AF_UNIX;
        if (\socket_create_pair($domain, SOCK_STREAM, 0, $pair) === false) {
            $error = socket_strerror(socket_last_error($pair[0] ?? null));

            $this->logger->error('{type}: unable to create socket pair; ' . $error, $this->logContext);
            exit(0);
        }

        // Fork child worker.
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork child worker.');
        }

        if ($pid !== 0) {
            // MASTER
            $this->childProcesses++;

            $socket = $pair[0];
            socket_close($pair[1]);

            // wait up to 10ms to receive data
            socket_set_option(
                $socket,
                SOL_SOCKET,
                SO_RCVTIMEO,
                ['sec' => 0, 'usec' => 10000]
            );

            return $pid;
        }

        $socket = $pair[1];
        socket_close($pair[0]);

        register_shutdown_function($this->handleChildErrors($socket));

        return $pid;
    }

    /**
     * A shutdown function for the forked process.
     *
     * NOTE: Shutdown functions will not be executed if the process is killed with a SIGTERM or SIGKILL signal.
     *
     * @param  \Socket|null $socket
     * @return Closure
     */
    private function handleChildErrors(&$socket): Closure
    {
        // This storage is freed on error (case of allowed memory exhausted).
        $reserved = str_repeat('*', 32 * 1024);

        return function () use (&$reserved, &$socket): void {
            unset($reserved);

            // When the process ends normally, childStart() and watchdogStart() set the socket to null.
            if (!$socket instanceof \Socket) {
                return;
            }

            // A child that ends with exit() can keep an older warning here. The master must not report it.
            $error = error_get_last();
            if ($error === null || ($error['type'] & self::FATAL_ERRORS) === 0) {
                return;
            }

            $data = sprintf(
                '%s: %s in %s on line %d',
                (new ErrorFormatter())->constant($error['type']),
                $error['message'],
                $error['file'],
                $error['line']
            );
            // The message can have bytes from the code that are not valid UTF-8, and the job JSON must be valid.
            $data = UConverter::transcode($data, 'UTF-8', 'UTF-8') ?: $data;
            if (strlen($data) > self::MAX_ERROR_BYTES) {
                // A cut inside a UTF-8 character makes the job JSON invalid. So the cut also drops the last character.
                $data = preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z/', '', substr($data, 0, self::MAX_ERROR_BYTES));
            }

            $this->logger->debug('{type}: sending error to master', $this->logContext);
            // A second limit for an OS with a smaller buffer: the master then gets the start of the error.
            socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 1, 'usec' => 0]);

            do {
                $len = socket_write($socket, $data);
                if ($len === false || $len === 0) {
                    break;
                }

                $data = substr($data, $len);
            } while (is_numeric($len) && $len > 0);
        };
    }

    private function readErrorFromSocket(\Socket $socket): ?string
    {
        $error = '';
        while (!empty($res = socket_read($socket, 8192))) {
            $error .= $res;
        }

        return $error === '' ? null : $error;
    }

    /**
     * Handle process exit status.
     *
     * @param int $pid
     * @param int $childType
     * @param int $exitStatus
     *
     * @return false|string FALSE if exit status indicates success; otherwise, a string containing the error messages.
     */
    private function handleProcessExitStatus(int $pid, int $childType, int $exitStatus)
    {
        switch ($childType) {
            case self::PROCESS_TYPE_JOB:
                $childTypeName = 'Child';
                break;
            default:
                $childTypeName = 'Watchdog';
        }

        if ($exitStatus === 0) {
            $this->logger->debug("{type}: {$childTypeName} process exited successfully", $this->logContext);
            return false;
        }

        $error = $this->readErrorFromSocket($this->sockets[$pid]);
        $jobFailedMessage = $error ?: "{$childTypeName} process failed with status: {$exitStatus}";

        $this->logger->error("{type}: fatal error in {$childTypeName} process: {$jobFailedMessage}", $this->logContext);

        return $jobFailedMessage;
    }

    private function childStart(): void
    {
        $this->getEventsManager()->fire(new WorkerEvent\BeforeFork($this));

        $socket = null;
        $this->childPID = $this->fork($socket);

        if ($this->childPID !== 0) {
            $this->sockets[$this->childPID] = $socket;
            return;
        }

        if ($this->job instanceof BaseJob === false) {
            /**
             * @todo
             * Something went strange.
             * I definitely should sort out with this.
             */
            return;
        }

        $this->getEventsManager()->fire(new WorkerEvent\AfterFork($this));

        $this->processType = self::PROCESS_TYPE_JOB;

        $jid = $this->job->jid;
        $this->who = 'child:' . $this->name;
        $this->logContext = ['type' => $this->who];

        $this->title('Processing ' . $jid . ' since ' . (new \DateTime())->format('Y-m-d H:i:s'));
        $this->childPerform($this->job);

        socket_close($socket);
        $socket = null;

        exit(0);
    }

    /**
     * Process a single job.
     *
     * @param  BaseJob $job The job to be processed.
     * @return void
     */
    public function childPerform(BaseJob $job): void
    {
        $loggerContext = ['job' => $job->jid, 'type' => $this->who];

        $this->performJob($job, $loggerContext, '{type}: ');
    }

    /**
     * The child can complete the job and then end with an error, in a destructor for example.
     * Then qless rejects the fail, and the worker goes on to the next job.
     */
    private function failJob(BaseJob $job, string $message): void
    {
        try {
            $job->fail('system:fatal', $message);
        } catch (QlessException $e) {
            $this->logger->warning(
                '{type}: unable to fail job {jid}: {error}',
                $this->logContext + ['jid' => $job->jid, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * @param  int $status The status parameter supplied to a successful call to pcntl_* functions.
     * @return bool
     */
    private function childProcessStatus(int $status): bool
    {
        if ($this->childPID === null) {
            return false;
        }

        switch (true) {
            case pcntl_wifexited($status):
                $code = pcntl_wexitstatus($status);
                $res = $this->handleProcessExitStatus($this->childPID, self::PROCESS_TYPE_JOB, $code);

                if ($res !== false && $this->job instanceof BaseJob) {
                    // createSubscriber() clones the client, and the clone shares the connection. So the master
                    // connection is the one that the watchdog subscribed on, and Redis rejects other commands.
                    $this->client->reconnect();
                    $this->failJob($this->job, $res);
                }
                return true;
            case pcntl_wifsignaled($status):
                $sig = pcntl_wtermsig($status);
                if ($sig !== SIGKILL) {
                    $this->childProcessUnhandledSignal($sig);
                }
                return true;
            case pcntl_wifstopped($status):
                $sig = pcntl_wstopsig($status);
                $this->logger->info(
                    sprintf(
                        "child %d was stopped with signal %s\n",
                        $this->childPID,
                        SignalHandler::sigName($sig)
                    )
                );
                return false;
            default:
                $this->logger->error(sprintf("unexpected status for child %d; exiting\n", $this->childPID));
                exit(1);
        }
    }

    private function childProcessUnhandledSignal($sig): void
    {
        $context = $this->logContext;
        $context['signal'] = SignalHandler::sigName($sig);
        $this->logger->notice("{type}: child terminated with unhandled signal '{signal}'", $context);
    }

    private function childKill(): void
    {
        if ($this->childPID === null) {
            return;
        }

        $this->logger->info('{type}: killing child at {child}', ['child' => $this->childPID, 'type' => $this->who]);

        if (pcntl_waitpid($this->childPID, $status, WNOHANG) !== -1) {
            posix_kill($this->childPID, SIGKILL);
        }

        $this->childPID = null;
    }

    private function watchdogStart(WatchdogSubscriber $subscriber): void
    {
        $this->getEventsManager()->fire(new WorkerEvent\BeforeFork($this));

        $socket = null;
        $this->watchdogPID = $this->fork($socket);

        if ($this->watchdogPID !== 0) {
            // Mater process should get out of here
            $this->sockets[$this->watchdogPID] = $socket;
            return;
        }

        if ($this->job instanceof BaseJob === false) {
            /**
             * @todo
             * Something went strange.
             * I definitely should sort out with this.
             */
            return;
        }

        $this->getEventsManager()->fire(new WorkerEvent\AfterFork($this));

        $this->processType = self::PROCESS_TYPE_WATCHDOG;

        $this->who = 'watchdog:' . $this->name;
        $this->logContext = ['type' => $this->who];

        $this->title(
            sprintf(
                'Watching events for %s since %s',
                $this->job->jid,
                (new \DateTime())->format('Y-m-d H:i:s')
            )
        );
        $subscriber->watchdog($this->job->jid, $this->name, $this->childPID);

        socket_close($socket);
        $socket = null;
        $this->logger->info('{type}: done', $this->logContext);

        exit(0);
    }

    /**
     * @param  int $status The status parameter supplied to a successful call to pcntl_* functions.
     * @return bool
     */
    private function watchdogProcessStatus(int $status): bool
    {
        if ($this->watchdogPID === null) {
            return false;
        }

        switch (true) {
            case pcntl_wifexited($status):
                $code = pcntl_wexitstatus($status);
                $this->handleProcessExitStatus($this->watchdogPID, self::PROCESS_TYPE_WATCHDOG, $code);
                return true;
            case pcntl_wifsignaled($status):
                $sig = pcntl_wtermsig($status);
                if ($sig !== SIGKILL) {
                    $this->logger->warning(
                        sprintf(
                            "watchdog %d terminated with unhandled signal %s\n",
                            $this->watchdogPID,
                            SignalHandler::sigName($sig)
                        )
                    );
                }
                return true;
            case pcntl_wifstopped($status):
                $sig = pcntl_wstopsig($status);
                $this->logger->warning(
                    sprintf(
                        "watchdog %d was stopped with signal %s\n",
                        $this->watchdogPID,
                        SignalHandler::sigName($sig)
                    )
                );
                return false;
            default:
                $this->logger->error(sprintf("unexpected status for watchdog %d; exiting\n", $this->childPID));
                exit(1);
        }
    }

    private function watchdogKill(): void
    {
        if ($this->watchdogPID) {
            $this->logger->info(
                '{type}: Killing watchdog at {child}',
                ['child' => $this->watchdogPID, 'type' => $this->who]
            );

            if (pcntl_waitpid($this->watchdogPID, $status, WNOHANG) !== -1) {
                posix_kill($this->watchdogPID, SIGKILL);
            }
            $this->watchdogPID = null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function shutdown(): void
    {
        if ($this->childPID) {
            $message = '{type}: QUIT received; shutting down after child completes work';
        } else {
            $message = '{type}: QUIT received; shutting down';
        }

        $this->logger->notice($message, ['type' => $this->name]);
        $this->doShutdown();
    }

    /**
     * {@inheritdoc}
     */
    public function killChildren(): void
    {
        if (!$this->childPID && !$this->watchdogPID) {
            return;
        }

        $this->childKill();
        $this->watchdogKill();
    }
}
