<?php

namespace Qless\Tests\PubSub;

use Qless\Exceptions\InvalidArgumentException;
use Qless\Jobs\BaseJob;
use Qless\Jobs\Reservers\DefaultReserver;
use Qless\PubSub\Manager;
use Qless\Tests\QlessTestCase;
use Qless\Workers\SimpleWorker;

/**
 * Qless\Tests\PubSub\ManagerTest
 *
 * @package Qless\Tests
 */
class ManagerTest extends QlessTestCase
{

    public const QUEUE_NAME = 'pubsub-manager-test';


    public const EVENT_TYPES = [
        Manager::EVENT_CANCELED,
        Manager::EVENT_COMPLETED,
        Manager::EVENT_FAILED,
        Manager::EVENT_POPPED,
        Manager::EVENT_STALLED,
        Manager::EVENT_PUT,
        Manager::EVENT_TRACK,
        Manager::EVENT_UNTRACK
    ];

    /**
     * @var array
     */
    protected $pipes;

    /**
     * @var false|resource
     */
    protected $process;

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNotAcceptOtherEvents(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->client->events->on('foo', static function (BaseJob $job) {
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveCanceledEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_CANCELED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveCompletedEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_COMPLETED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveFailedEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_FAILED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceivePoppedEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_POPPED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveStalledEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_STALLED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceivePutEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_PUT);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveTrackEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_TRACK);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReceiveUntrackEvent(): void
    {
        $this->shouldReceivedExpectedMessageType(Manager::EVENT_UNTRACK);
    }

    protected function runBackgroundTask(string $command, array $arguments = [], ?string $errorLog = null): void
    {

        $this->process = proc_open(
            escapeshellcmd($command) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)),
            [
                ['pipe', 'r'],
                ['pipe', 'w'],
                $errorLog ? ['file', $errorLog, 'a'] : ['pipe', 'w']
            ],
            $this->pipes,
            getcwd()
        );
        stream_set_blocking($this->pipes[1], false);
        if (! $errorLog) {
            stream_set_blocking($this->pipes[2], false);
        }
    }

    protected function getBackgroundStdOut(): string
    {
        if (is_resource($this->pipes[1]) && get_resource_type($this->pipes[1]) !== 'Unknown') {
            stream_set_blocking($this->pipes[1], true);
        }

        return stream_get_contents($this->pipes[1]);
    }

    protected function stopBackgroundTask(): void
    {
        foreach ($this->pipes as $type => &$pipe) {
            if (! is_resource($pipe)) {
                continue;
            }
            fclose($pipe);
        }
        unset($pipe);

        proc_terminate($this->process);
        // Without proc_close() the process can stay a child of PHPUnit. Then pcntl_wait() in the next
        // ForkingWorker test gets its exit status, and the worker stops on the unknown PID.
        proc_close($this->process);
        $this->process = null;
        $this->pipes = null;
    }

    protected function shouldReceivedExpectedMessageType(string $type): void
    {
        $client = $this->client;

        $jobLimit = 1;
        if ($type === Manager::EVENT_STALLED) {
            $jobLimit = 2;
            $client->config->set('heartbeat', 5);
        }

        $queue = $client->queues[self::QUEUE_NAME];

        $jid = $queue->put(DummyPubSubJob::class, compact('type'));

        $this->runBackgroundTask(
            'php',
            [__DIR__ . '/../pubsubmanager-jobactions.php', $type, $jid],
            __DIR__ . '/../pubsubmanager-jobactions.log'
        );

        sleep(2);

        $client->jobs[$jid]->track();

        $expectedMessage = sprintf('%s: %s', $type, $jid);

        $worker = new SimpleWorker(
            new DefaultReserver($client->queues, [self::QUEUE_NAME]),
            $client
        );
        $worker->setMaximumNumberJobs($jobLimit);
        $worker->run();
        $client->workers->remove($worker->getName());
        $messagesReceived = explode(PHP_EOL, $this->getBackgroundStdOut());
        $this->stopBackgroundTask();

        self::assertContains($expectedMessage, $messagesReceived, 'Expected events of type ' . $type);
    }
}
