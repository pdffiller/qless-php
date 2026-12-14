<?php

namespace Qless\Tests\Jobs\Reservers;

use Qless\Exceptions\InvalidArgumentException;
use Qless\Jobs\Reservers\ShuffledRoundRobinReserver;
use Qless\Queues\Queue;

/**
 * Qless\Tests\Jobs\Reservers\ShuffledRoundRobinReserver
 *
 * @package Qless\Tests\Jobs\Reservers
 */
class ShuffledRoundRobinReserverTest extends RoundRobinReserverTest
{

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldThrowExceptionForNoQueuesAndSpec(): void
    {
        $this->expectExceptionMessageIsOrContains("A queues list or a specification to reserve queues are required.");
        $this->expectException(InvalidArgumentException::class);
        new ShuffledRoundRobinReserver($this->client->queues, []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNormalConstructObjectWithQueuesStack(): void
    {
        $queue1 = new Queue('queue-1', $this->client);
        $queue2 = new Queue('queue-2', $this->client);

        $stack = [$queue1, $queue2];

        $reserver = new ShuffledRoundRobinReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals($stack, $reserver->getQueues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGetDescription(): void
    {
        $reserver = new ShuffledRoundRobinReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals('queue-1, queue-2 (shuffled round robin)', $reserver->getDescription());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldShuffleQueuesBeforeWork(): void
    {
        $reserver = new ShuffledRoundRobinReserver(
            $this->client->queues,
            ['queue-1', 'queue-2', 'queue-3', 'queue-4', 'queue-5']
        );

        $reserver->beforework();

        self::assertMatchesRegularExpression(
            '#queue-\d, queue-\d, queue-\d, queue-\d, queue-\d \(shuffled round robin\)#',
            $reserver->getDescription()
        );

        self::assertCount(5, $reserver->getQueues());
        self::assertContainsOnlyInstancesOf(Queue::class, $reserver->getQueues());
    }
}
