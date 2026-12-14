<?php

namespace Qless\Tests\Jobs\Reservers;

use Qless\Exceptions\InvalidArgumentException;
use Qless\Jobs\BaseJob;
use Qless\Jobs\Reservers\RoundRobinReserver;
use Qless\Queues\Queue;
use Qless\Tests\QlessTestCase;

/**
 * Qless\Tests\Jobs\Reservers\RoundRobinReserverTest
 *
 * @package Qless\Tests\Jobs\Reservers
 */
class RoundRobinReserverTest extends QlessTestCase
{

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldThrowExceptionForNoQueuesAndSpec(): void
    {
        $this->expectExceptionMessageIsOrContains("A queues list or a specification to reserve queues are required.");
        $this->expectException(InvalidArgumentException::class);
        new RoundRobinReserver($this->client->queues, []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldReserveJob(): void
    {
        $queue1 = new Queue('queue-1', $this->client);
        $queue2 = new Queue('queue-2', $this->client);
        $queue3 = new Queue('queue-3', $this->client);

        $_SERVER['performed'] = '';

        $class = new class {
            public function perform(BaseJob $job): void
            {
                $_SERVER['performed'] .= ($job->data[0]);
            }
        };

        $queue1->put(get_class($class), ['baz']);
        $queue2->put(get_class($class), ['bar-']);
        $queue3->put(get_class($class), ['foo-']);

        $reserver = new RoundRobinReserver(
            $this->client->queues,
            ['queue-3', 'queue-2', 'queue-1']
        );

        $reserver->reserve()->perform();
        $reserver->reserve()->perform();
        $reserver->reserve()->perform();

        self::assertEquals('foo-bar-baz', $_SERVER['performed']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldNormalConstructObjectWithQueuesStack(): void
    {
        $queue1 = new Queue('queue-1', $this->client);
        $queue2 = new Queue('queue-2', $this->client);

        $stack = [$queue1, $queue2];

        $reserver = new RoundRobinReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals($stack, $reserver->getQueues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGetDescription(): void
    {
        $reserver = new RoundRobinReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertEquals('queue-1, queue-2 (round robin)', $reserver->getDescription());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldGetNullOnEmptyQueue(): void
    {
        $reserver = new RoundRobinReserver($this->client->queues, ['queue-1', 'queue-2']);

        self::assertNull($reserver->reserve());
    }
}
