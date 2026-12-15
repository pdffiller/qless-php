<?php

namespace Qless\Tests\Jobs\Reservers;

use Qless\Exceptions\InvalidArgumentException;
use Qless\Jobs\BaseJob;
use Qless\Jobs\Reservers\PriorityReserver;
use Qless\Queues\Queue;
use Qless\Tests\QlessTestCase;

/**
 * Class PriorityReserverTest
 *
 * @package Qless\Tests\Jobs\Reservers
 */
class PriorityReserverTest extends QlessTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldThrowExceptionForNoQueuesAndSpec(): void
    {
        $this->expectExceptionMessageIsOrContains("A queues list or a specification to reserve queues are required.");
        $this->expectException(InvalidArgumentException::class);
        new PriorityReserver($this->client->queues, []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReserveJob(): void
    {
        $queue1 = new Queue('queue-1-', $this->client);
        $queue2 = new Queue('queue-2-', $this->client);
        $queue3 = new Queue('queue-3', $this->client);
        $queue4 = new Queue('queue-4-', $this->client);

        $_SERVER['performed'] = '';

        $class = new class {
            public function perform(BaseJob $job): void
            {
                $_SERVER['performed'].= $job->getQueue();
                $job->complete();
            }
        };

        $queue1->put(get_class($class), []);
        $queue2->put(get_class($class), []);
        $queue3->put(get_class($class), []);
        $queue4->put(get_class($class), []);

        $reserver = new PriorityReserver(
            $this->client->queues,
            ['queue-3', 'queue-2-', 'queue-1-', 'queue-4-']
        );

        $reserver->setPriorities([
            'queue-2-' => 10,
            'queue-3' => 3,
            'queue-1-' => 5,
            'queue-4-' => 4,
        ]);

        $reserver->reserve()->perform();
        $reserver->reserve()->perform();
        $reserver->reserve()->perform();
        $reserver->reserve()->perform();

        self::assertEquals('queue-2-queue-1-queue-4-queue-3', $_SERVER['performed']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNormalConstructObjectWithQueuesStack(): void
    {
        $queue1 = new Queue('queue-1', $this->client);
        $queue2 = new Queue('queue-2', $this->client);

        $stack = [$queue1, $queue2];

        $reserver = new PriorityReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals($stack, $reserver->getQueues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGetDescription(): void
    {
        $reserver = new PriorityReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals('queue-1, queue-2 (priority)', $reserver->getDescription());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldOrderByPriorityQueuesBeforeWork(): void
    {
        $reserver = new PriorityReserver(
            $this->client->queues,
            ['queue-1', 'queue-3', 'queue-2']
        );

        $reserver->setPriorities([
            'queue-1' => 1,
            'queue-3' => 10,
            'queue-2' => 5,
        ]);

        $reserver->beforework();

        self::assertMatchesRegularExpression(
            '#queue-3, queue-2, queue-1 \(priority\)#',
            $reserver->getDescription()
        );

        self::assertCount(3, $reserver->getQueues());
        self::assertContainsOnlyInstancesOf(Queue::class, $reserver->getQueues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldRangeByPriorityQueuesBeforeWork(): void
    {
        $reserver = new PriorityReserver(
            $this->client->queues,
            ['queue-1', 'queue-3', 'queue-2']
        );

        $reserver->setPriorities([
            'queue-1' => 1,
            'queue-3' => 10,
            'queue-2' => 5,
        ]);

        $reserver->setMinPriority(3);
        $reserver->setMaxPriority(8);
        $reserver->beforework();

        $queues = $reserver->getQueues();
        self::assertCount(1, $reserver->getQueues());
        self::assertEquals('queue-2', (string) $queues[0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldByMinPriorityQueuesBeforeWork(): void
    {
        $reserver = new PriorityReserver(
            $this->client->queues,
            ['queue-1', 'queue-3', 'queue-2']
        );

        $reserver->setPriorities([
            'queue-1' => 1,
            'queue-3' => 10,
            'queue-2' => 5,
        ]);

        $reserver->setMinPriority(3);
        $reserver->beforework();

        $queues = $reserver->getQueues();
        self::assertCount(2, $reserver->getQueues());
        self::assertEquals('queue-3', (string) $queues[0]);
        self::assertEquals('queue-2', (string) $queues[1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldByMaxPriorityQueuesBeforeWork(): void
    {
        $reserver = new PriorityReserver(
            $this->client->queues,
            ['queue-1', 'queue-3', 'queue-2']
        );

        $reserver->setPriorities([
            'queue-1' => 1,
            'queue-3' => 10,
            'queue-2' => 5,
        ]);

        $reserver->setMaxPriority(8);
        $reserver->beforework();

        $queues = $reserver->getQueues();
        self::assertCount(2, $reserver->getQueues());
        self::assertEquals('queue-2', (string) $queues[0]);
        self::assertEquals('queue-1', (string) $queues[1]);
    }
}
