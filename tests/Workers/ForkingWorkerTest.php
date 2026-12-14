<?php

namespace Qless\Tests\Workers;

use PHPUnit\Framework\Attributes\Test;
use Qless\Jobs\Reservers\OrderedReserver;
use Qless\Queues\Queue;
use Qless\Tests\QlessTestCase;
use Qless\Tests\Stubs\CompleteThenExitJobHandler;
use Qless\Tests\Stubs\ExitAfterWarningJobHandler;
use Qless\Tests\Stubs\FatalErrorJobHandler;
use Qless\Tests\Stubs\InvalidUtf8FatalErrorJobHandler;
use Qless\Tests\Stubs\LargeFatalErrorJobHandler;
use Qless\Tests\Stubs\WarningJobHandler;
use Qless\Workers\ForkingWorker;

class ForkingWorkerTest extends QlessTestCase
{
    #[Test]
    public function shouldFailTheJobWithTheFatalErrorOfTheChild(): void
    {
        $job = $this->runOneJob(FatalErrorJobHandler::class);

        self::assertSame('failed', $job['state']);
        self::assertSame('system:fatal', $job['failure']['group']);
        self::assertStringStartsWith('E_ERROR: Allowed memory size', $job['failure']['message']);
    }

    #[Test]
    public function shouldCompleteAJobThatTriggeredAWarning(): void
    {
        $job = $this->runOneJob(WarningJobHandler::class);

        self::assertSame('complete', $job['state']);
    }

    #[Test]
    public function shouldFailTheJobWithTheStartOfALargeFatalError(): void
    {
        $job = $this->runOneJob(LargeFatalErrorJobHandler::class);

        self::assertSame('failed', $job['state']);
        self::assertSame('system:fatal', $job['failure']['group']);
        // The limit of 4096 bytes ends inside a two-byte letter, so the cut also drops this letter.
        self::assertSame(
            'E_COMPILE_ERROR: Cannot redeclare function fx' . str_repeat('я', 2025),
            $job['failure']['message']
        );
    }

    #[Test]
    public function shouldReplaceInvalidUtf8InTheFatalError(): void
    {
        $job = $this->runOneJob(InvalidUtf8FatalErrorJobHandler::class);

        self::assertSame('failed', $job['state']);
        self::assertStringStartsWith(
            "E_COMPILE_ERROR: Cannot redeclare function f\u{FFFD}()",
            $job['failure']['message']
        );
    }

    #[Test]
    public function shouldNotReportAnOlderWarningWhenTheChildExits(): void
    {
        $job = $this->runOneJob(ExitAfterWarningJobHandler::class);

        self::assertSame('failed', $job['state']);
        self::assertSame('Child process failed with status: 3', $job['failure']['message']);
    }

    #[Test]
    public function shouldKeepAJobThatTheChildCompletedBeforeItFailed(): void
    {
        $job = $this->runOneJob(CompleteThenExitJobHandler::class);

        self::assertSame('complete', $job['state']);
    }

    private function runOneJob(string $handler): array
    {
        $jid = (new Queue('test-queue', $this->client))->put($handler, []);

        $worker = new ForkingWorker(new OrderedReserver($this->client->queues, ['test-queue']), $this->client);
        $worker->setMaximumNumberJobs(1);
        $worker->run();

        return json_decode($this->client->get($jid), true);
    }
}
