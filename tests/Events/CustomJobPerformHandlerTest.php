<?php

namespace Qless\Tests\Events;

use Qless\Jobs\Reservers\OrderedReserver;
use Qless\Queues\Queue;
use Qless\Tests\QlessTestCase;
use Qless\Tests\Stubs\EventsDrivenJobHandler;
use Qless\Tests\Stubs\JobHandler;
use Qless\Tests\Stubs\PerformClassAwareWorker;

/**
 * Qless\Tests\Events\CustomJobPerformHandlerTest
 *
 * @package Qless\Tests\Events
 */
class CustomJobPerformHandlerTest extends QlessTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function shouldSubscribeOnEvents(): void
    {
        $jid = (new Queue('test-queue', $this->client))->put(JobHandler::class, []);

        $worker = new PerformClassAwareWorker(
            new OrderedReserver($this->client->queues, ['test-queue']),
            $this->client
        );

        $eventsDrivenJobHandler = new EventsDrivenJobHandler();
        $worker->registerJobPerformHandler($eventsDrivenJobHandler);
        $worker->run();

        $expected = [
            "{$jid}:job:beforePerform",
            "{$jid}:job:perform",
            "{$jid}:job:afterPerform"
        ];

        self::assertEquals($expected, $_SERVER['caller']['stack']);
    }
}
