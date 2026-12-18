<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use PHPUnit\Framework\TestCase;

/** Factory products keep job bindings and progress state per run. */
final class WorkerBatchProgressListenerFactoryTest extends TestCase
{
    public function testFactoryBindsDiscoveryAndStagesToEachRun(): void
    {
        $seenAtRecord = [];
        $recorder = $this->createMock(DiscoveredFilesRecorder::class);
        $recorder->expects($this->exactly(2))->method('record')->willReturnCallback(
            static function (int $id, array $files, array &$seen) use (&$seenAtRecord): Result {
                $seenAtRecord[] = $seen;
                $seen['/movie.mkv'] = true;
                return Result::successWithInt(1);
            },
        );
        $payloads = [];
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->exactly(2))->method('publishTaskEvent')->willReturnCallback(
            static function (int $id, TaskProgressEvent $event) use (&$payloads): Result {
                $payload = $event->toArray();
                $payloads[] = [$id, $payload['task_key'], $payload['current_file']];
                return Result::success();
            },
        );
        $factory = new WorkerBatchProgressListenerFactory($recorder, $publisher, self::createStub(ResultHandler::class));
        $stages = new BatchRunStages();
        $a = $factory->create(self::createStub(TaskProgressReporter::class), 1, 'first', '/first', $stages);
        $b = $factory->create(self::createStub(TaskProgressReporter::class), 2, 'second', null);
        $a->onFilesDiscovered(['/movie.mkv'], 1, 1);
        $b->onFilesDiscovered(['/movie.mkv'], 1, 1);

        self::assertSame([[], []], $seenAtRecord);
        self::assertSame([[1, 'first', '/first'], [2, 'second', null]], $payloads);
        self::assertSame('done', $stages->snapshot()->stages[0]->state->value);
    }
}
