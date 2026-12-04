<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\MediaInfo\Services\MediaInfoCheckProgressFactory;
use App\MediaInfo\Services\MediaInfoReadFollowUp;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\MediaInfoSyncRunner;
use App\MediaInfo\Services\SilentShareBudget;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\RowMutation\RowMutationEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;

final class MediaInfoSyncRunnerTest extends TestCase
{
    /** @var list<array{mixed, mixed, mixed}> the action, file, and job of each row update */
    private array $announced = [];

    private function rowUpdates(LoggerInterface $logger, MonotonicClock $clock): RowUpdatePublisherFactory
    {
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishRowMutation')->willReturnCallback(function (RowMutationEvent $event): Result {
            $sent = $event->toArray();
            $this->announced[] = [$sent['action'], $sent['media_file_id'], $sent['scan_job_id']];

            return Result::success();
        });

        return new RowUpdatePublisherFactory($clock, $mercure, $logger, new ResultHandler($logger));
    }

    public function testRunLogsConfiguredWorkerCountAndDelegatesToService(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects($this->once())
            ->method('getMediaInfoWorkers')
            ->willReturn(8);

        $mediainfoService = $this->createMock(MediaInfoService::class);
        $mediainfoService->expects($this->once())
            ->method('populateForLibrary')
            ->with(['C:/media/Series'])
            ->willReturn([
                'processed' => 10,
                'refreshed' => 7,
                'skipped'   => 3,
                'failed'    => 0,
                'gone'      => 0,
            ]);

        $logger = new SpyLogger();
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnOnConsecutiveCalls(100.0, 102.0);

        $task = new MediaInfoSyncRunner($clock, $config, RunOptionsFactory::with([]), $mediainfoService, $logger, new MediaInfoCheckProgressFactory($logger, $clock), $this->rowUpdates(new SpyLogger(), new SettableMonotonicClock()), $this->followUp());
        $task->run('C:/media/Series');

        self::assertSame([
            'Running MediaInfo sync scope: C:/media/Series (workers=8)',
            'MediaInfo sync complete.',
            'Elapsed=2.00s Throughput=5.00 files/s Workers=8',
        ], $logger->messagesAt(LogLevel::Debug));
        self::assertSame([
            'MediaInfo sync complete: processed 10 files, refreshed 7, skipped 3 and failed 0.',
        ], $logger->messagesAt(LogLevel::Info));
    }

    /** Open pages read the row of each file the sync read again, and of no other. */
    public function testTheRowsOfTheFilesItReadAreAnnouncedInTheNameOfItsTask(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(4);
        $service = self::createStub(MediaInfoService::class);
        $service->method('populateForLibrary')->willReturnCallback(
            static function (array $scopes, ?SilentShareBudget $shares, WorkProgressListener $progress, ?callable $onFilePopulated): array {
                foreach ([[5, 'before'], [5, 'after'], [6, 'skipped'], [7, 'failed'], [8, 'gone']] as [$id, $stage]) {
                    $onFilePopulated === null || $onFilePopulated($id, $stage);
                }
                return ['processed' => 4, 'refreshed' => 1, 'skipped' => 1, 'failed' => 1, 'gone' => 1];
            },
        );
        $logger = new SpyLogger();
        $clock = new SettableMonotonicClock();
        $before = getenv('TASK_JOB_ID');
        putenv('TASK_JOB_ID=41');
        try {
            (new MediaInfoSyncRunner($clock, $config, RunOptionsFactory::with([]), $service, $logger, new MediaInfoCheckProgressFactory($logger, $clock), $this->rowUpdates($logger, $clock), $this->followUp()))->run();
        } finally {
            putenv($before === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $before);
        }

        self::assertSame([['replace', 5, '41']], $this->announced);
    }

    /**
     * A sync that checks files for longer than the interval says how many it has checked at
     * info level, which is the line its task reads its progress from.
     */
    public function testALongSyncWritesHowManyFilesItHasChecked(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(4);
        $clock = new SettableMonotonicClock();
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('populateForLibrary')->willReturnCallback(
            static function (array $scopes, ?SilentShareBudget $shares, WorkProgressListener $progress) use ($clock): array {
                $progress->advance(5_000, 20_000);
                $clock->advance(SettingsRegistry::MEDIAINFO_PROGRESS_LOG_INTERVAL_SECONDS);
                $progress->advance(10_000, 20_000);
                return ['processed' => 20_000, 'refreshed' => 0, 'skipped' => 20_000, 'failed' => 0, 'gone' => 0];
            },
        );
        $logger = new SpyLogger();

        (new MediaInfoSyncRunner($clock, $config, RunOptionsFactory::with([]), $mediainfoService, $logger, new MediaInfoCheckProgressFactory($logger, $clock), $this->rowUpdates($logger, $clock), $this->followUp()))->run();

        self::assertSame([
            'Checked 10,000 of 20,000 files.',
            'MediaInfo sync complete: processed 20,000 files, refreshed 0, skipped 20,000 and failed 0.',
        ], $logger->messagesAt(LogLevel::Info));
    }

    /**
 * The scope has a precedence order, and every arm of it is a different run:
 * an explicit prefix wins; otherwise the configured --dir list; otherwise
 * ALL. "ALL" is the expensive one - a full-library mediainfo pass - so an arm
 * that silently collapses to it is a scan that takes hours instead of
 * minutes and still reports success.
 *
 * @param list<string> $configuredDirs
 * @param list<string> $expected
 */
    #[DataProvider('scopeResolution')]
    public function testTheScopePrecedenceIsExplicitPrefixThenConfiguredDirsThenAll(
        ?string $prefix,
        array $configuredDirs,
        array $expected,
        string $expectedLabel,
    ): void {
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(4);

        $mediainfoService = $this->createMock(MediaInfoService::class);
        $mediainfoService->expects($this->once())
            ->method('populateForLibrary')
            ->with($expected)
            ->willReturn(['processed' => 0, 'refreshed' => 0, 'skipped' => 0, 'failed' => 0, 'gone' => 0]);

        $logger = new SpyLogger();
        $runner = new MediaInfoSyncRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            RunOptionsFactory::fromCli(['dir' => $configuredDirs]),
            $mediainfoService,
            $logger,
            new MediaInfoCheckProgressFactory($logger, new SettableMonotonicClock()),
            $this->rowUpdates($logger, new SettableMonotonicClock()),
            $this->followUp(),
        );
        $runner->run($prefix);

        $debug = '';
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'MediaInfoSyncRunner' && is_string($entry['message'])) {
                $debug = $entry['message'];
            }
        }
        self::assertSame('Running MediaInfo sync scope: ' . $expectedLabel . ' (workers=4)', $debug);
    }

    /**
 * @return iterable<string, array{?string, list<string>, list<string>, string}>
 */
    public static function scopeResolution(): iterable
    {
        yield 'explicit prefix wins over configured dirs' => [
            'C:/media/Series', ['C:/media/Movies'], ['C:/media/Series'], 'C:/media/Series',
        ];
        yield 'a blank prefix is not a prefix' => [
            '   ', ['C:/media/Movies'], ['C:/media/Movies'], 'C:/media/Movies',
        ];
        yield 'configured dirs when there is no prefix' => [
            null, ['C:/media/Movies', 'C:/media/Music'], ['C:/media/Movies', 'C:/media/Music'], 'C:/media/Movies, C:/media/Music',
        ];
        yield 'blank configured dirs are dropped, and the list stays a list' => [
            null, ['', '  ', 'C:/media/Movies'], ['C:/media/Movies'], 'C:/media/Movies',
        ];
        yield 'nothing configured and no prefix is ALL' => [
            null, [], [], 'ALL',
        ];
        yield 'only blanks configured is ALL, not a scope of blanks' => [
            null, ['', '   '], [], 'ALL',
        ];
    }

    /**
     * The files the sync read are finished as a scan's MediaInfo step finishes them, so a song a
     * scan left unread is placed on its album once the sync reads it. A file it skipped, could
     * not read, or found gone is not handed on.
     */
    public function testTheFilesItReadAreFinishedAsAScanFinishesThem(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(4);
        $service = self::createStub(MediaInfoService::class);
        $service->method('populateForLibrary')->willReturnCallback(
            static function (array $scopes, ?SilentShareBudget $shares, WorkProgressListener $progress, ?callable $onFilePopulated): array {
                foreach ([[5, 'before'], [5, 'after'], [6, 'skipped'], [7, 'failed'], [8, 'gone'], [9, 'after']] as [$id, $stage]) {
                    $onFilePopulated === null || $onFilePopulated($id, $stage);
                }
                return ['processed' => 5, 'refreshed' => 2, 'skipped' => 1, 'failed' => 1, 'gone' => 1];
            },
        );
        $followUp = $this->createMock(MediaInfoReadFollowUp::class);
        $followUp->expects(self::once())->method('filesRead')->with([5, 9]);
        $logger = new SpyLogger();
        $clock = new SettableMonotonicClock();

        (new MediaInfoSyncRunner($clock, $config, RunOptionsFactory::with([]), $service, $logger, new MediaInfoCheckProgressFactory($logger, $clock), $this->rowUpdates($logger, $clock), $followUp))->run();
    }

    private function followUp(): MediaInfoReadFollowUp
    {
        return self::createStub(MediaInfoReadFollowUp::class);
    }
}
