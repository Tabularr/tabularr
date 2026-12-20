<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Realtime\Mercure\Events\StagedOutputsChangedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * An output a run left partly in place counts as being installed until the run ends and waits for
 * Accept from then on, so each write that ends the run tells the open pages once, after the end is
 * stored.
 */
final class UnfinishedInstallEndTest extends ControllerDatabaseTest
{
    /** @var list<array{int, string}> The count each message told and the run's stored status then. */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            if ($event instanceof StagedOutputsChangedEvent) {
                $count = $event->toArray()['count'];
                $this->told[] = [is_int($count) ? $count : -1, Cast::toString($this->db->querySingle('SELECT status FROM jobs WHERE id = 7'))];
            }

            return Result::success();
        });
        $this->replaceService(MercurePublisher::class, $publisher);
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'status' => 'running', 'trigger_source' => 'manual']);
    }

    /** @return iterable<string, array{string}> */
    public static function ends(): iterable
    {
        yield 'another file failed and the run went on to its end' => ['completed_with_errors'];
        yield 'the worker is gone' => ['failed'];
        yield 'a person stopped it and its worker heard' => ['canceled'];
        yield 'a person stopped it and its worker was ended' => ['forced'];
    }

    #[DataProvider('ends')]
    public function testEachEndTellsThePagesOnceAfterItIsStored(string $end): void
    {
        $this->leaveRow(StagedOutputRepository::INSTALL_UNFINISHED);
        $lifecycle = $this->service(TaskJobLifecycleRepository::class);
        $write = static fn(): Result => $end === 'forced' ? $lifecycle->forceCancelFinalize(7, 'Canceled by user.') : $lifecycle->markFinished(7, $end);

        self::assertTrue($write()->isSuccess());
        // The worker's own late end loses to the first and tells nothing.
        self::assertTrue($write()->isSuccess());

        self::assertSame([[1, $end === 'forced' ? 'canceled' : $end]], $this->told);
    }

    public function testARunThatLeftNoInstallUnfinishedSendsNothing(): void
    {
        $this->leaveRow('The cut is unsure.');

        self::assertTrue($this->service(TaskJobLifecycleRepository::class)->markFinished(7, 'completed')->isSuccess());

        self::assertSame([], $this->told);
    }

    private function leaveRow(string $reason): void
    {
        $this->insert('staged_outputs', [
            'job_id' => 7, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'media_file_id' => 41, 'source_path' => '/tv/a.mkv',
            'source_size' => 100, 'source_mtime' => 1, 'outputs_json' => '[]', 'bytes' => 90, 'staged_at' => '2026-12-20 10:00:00', 'review_reason' => $reason,
        ]);
    }
}
