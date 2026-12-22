<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Events\EventFlusher;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\TestCase;

final class TaskProgressReporterFactoryTest extends TestCase
{
    public function testCreateReturnsTaskProgressReporter(): void
    {
        $factory = new TaskProgressReporterFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            self::createStub(ResultHandler::class),
            self::createStub(EventFlusher::class),
            new RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
        );

        $reporter = $factory->create(42, 'test-task');

        $this->assertInstanceOf(TaskProgressReporter::class, $reporter);
    }

    public function testCreateWithMediaFileId(): void
    {
        $factory = new TaskProgressReporterFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            self::createStub(ResultHandler::class),
            self::createStub(EventFlusher::class),
            new RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
        );

        $reporter = $factory->create(99, 'another-task', 777);

        $this->assertInstanceOf(TaskProgressReporter::class, $reporter);
    }

    public function testCreateReturnsDistinctInstances(): void
    {
        $factory = new TaskProgressReporterFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            self::createStub(ResultHandler::class),
            self::createStub(EventFlusher::class),
            new RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
        );

        $r1 = $factory->create(1, 'task-a');
        $r2 = $factory->create(2, 'task-b');

        $this->assertNotSame($r1, $r2);
    }
    public function testFactoryPassesJobTaskAndMediaIdentityIntoPublishedProgress(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->once())->method('updateProgress')->with(99, 'running', 37, 'Working', null, null)->willReturn(\App\Core\Models\Result::success());
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishTaskEvent')
            ->with(99, $this->callback(static function (\App\Realtime\Mercure\Events\TaskProgressEvent $event): bool {
                $payload = $event->toArray();
                self::assertSame(99, $payload['task_job_id']);
                self::assertSame('task', $payload['task_key']);
                self::assertSame(777, $payload['media_file_id']);
                self::assertSame('/movie.mkv', $payload['current_file']);
                return true;
            }), true)->willReturn(\App\Core\Models\Result::success());
        $events = $this->createMock(EventFlusher::class);
        $events->expects($this->once())->method('flushDuringRun');
        $factory = new TaskProgressReporterFactory(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, self::createStub(ResultHandler::class), $events, new RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)));

        $factory->create(99, 'task', 777)->emit('running', 37, 'Working', '/movie.mkv');
    }

}
