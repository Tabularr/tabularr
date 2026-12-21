<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\ChangedRowsAnnouncer;
use App\Tasks\System\RebuildEpisodeMatchesSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;

/**
 * Rebuild Episode Matches against the real schema: after an update that changed the matcher, every
 * series an earlier matcher built is matched again from what Tabularr stores, its counts and its
 * episodes' details follow as after a merge, a series the current matcher built is left alone, a
 * library scan or Stop ends a run that the next one takes up where it ended, and a second run finds
 * nothing to do.
 *
 * Three series, each with three files at S01E01 to S01E03 and a TMDB order that lists the same
 * three episodes by the same titles.
 */
final class RebuildEpisodeMatchesSystemTaskTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-12 12:00:00';

    private const array NAMES = ['', 'The Amber Gate', 'Salt and Copper', 'A Quiet Harbor'];

    /** @var list<string> */
    private array $lines = [];

    /** @var \Closure(int): bool Whether a library scan runs or waits, by the look the run takes before each step. */
    private \Closure $scanning;

    private bool $cancel = false;

    /** The run's deadline, or null for one with no time limit. */
    private ?TaskDeadline $deadline = null;

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = new FixedBackgroundRoom();
        $this->scanning = static fn(int $look): bool => false;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        foreach ([1, 2, 3] as $title) {
            $this->series($title);
        }
    }

    /**
     * An earlier matcher left wrong matches and counts under a key of its own, the shape every map
     * of a database had before map keys named their matcher's version.
     */
    public function testARunMatchesEverySeriesAnEarlierMatcherBuiltAgainAndTheirDetailsFollow(): void
    {
        $this->mergeAll(new EpisodeMapBuilder($this->repository()));
        $right = $this->storedMatches();
        self::assertSame(['sure', 'sure', 'sure'], array_column($right[1], 'state'));
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = '0123456789abcdef0123456789abcdef', episodes_at_number = 0, episodes_to_review = 3");
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', joined = 0");
        $this->exec('UPDATE media_entries SET duration = NULL');

        $outcome = $this->runTask(new EpisodeMapBuilder($this->repository()));

        self::assertSame('The changes reach 9 matches.', $outcome->message);
        self::assertSame($right, $this->storedMatches(), 'Every match is the one a merge by the current matcher makes.');
        self::assertSame([[3, 0], [3, 0], [3, 0]], $this->counts());
        self::assertSame([1801.0, 1802.0, 1803.0], array_column($this->rows('SELECT duration FROM media_entries WHERE media_title_id = 2 ORDER BY id'), 'duration'), 'The provider details of each episode are back, as after a merge.');
        self::assertSame(['v' . EpisodeMapBuilder::VERSION . ':'], $this->keyMarks());
        self::assertSame(['Matching 3 series again.', 'Matching the series again.'], $this->lines);

        $this->lines = [];
        $second = $this->runTask(new EpisodeMapBuilder($this->repository()));
        self::assertSame('Every series was matched by this version of Tabularr already, so none was matched again.', $second->message);
        self::assertFalse($second->notable);
        self::assertSame([], $this->lines, 'A second run with nothing to do writes no progress line either.');
    }

    /** A test stands for an update that raises the matcher's version, which the code under test never does. */
    public function testAfterAnUpdateToALaterVersionEveryMapIsBuiltAgainOnceAndNoMatchChanges(): void
    {
        $this->mergeAll(new EpisodeMapBuilder($this->repository()));
        $before = $this->storedMatches();
        $later = new EpisodeMapBuilder($this->repository(), null, EpisodeMapBuilder::VERSION + 1);
        self::assertSame([1, 2, 3], $this->repository()->seriesMatchedBefore($later->keyMark(), 0, 10)->getValue());

        $outcome = $this->runTask($later);

        self::assertSame('', $outcome->message);
        self::assertSame($before, $this->storedMatches());
        self::assertSame(['v' . (EpisodeMapBuilder::VERSION + 1) . ':'], $this->keyMarks());
        self::assertSame([], $this->repository()->seriesMatchedBefore($later->keyMark(), 0, 10)->getValue());
        self::assertSame('Every series was matched by this version of Tabularr already, so none was matched again.', $this->runTask($later)->message);
    }

    public function testASeriesTheCurrentMatcherBuiltIsLeftAlone(): void
    {
        $this->mergeAll(new EpisodeMapBuilder($this->repository()));
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'older' WHERE media_title_id = 2");
        $this->exec("UPDATE metadataprovider_entry_matches SET updated_at = '2000-01-01 00:00:00'");

        $outcome = $this->runTask(new EpisodeMapBuilder($this->repository()));

        self::assertSame('', $outcome->message);
        self::assertSame(['Matching 1 series again.', 'Matching the series again.'], $this->lines);
        self::assertSame([], $this->rows("SELECT media_entry_id FROM metadataprovider_entry_matches WHERE updated_at <> '2000-01-01 00:00:00'"));
    }

    /** A series with no map yet, as an update that emptied the counts leaves one, is built too. */
    public function testASeriesWithNoMapYetIsBuilt(): void
    {
        $this->exec('UPDATE metadataprovider_titles SET episode_map_key = NULL');

        $outcome = $this->runTask(new EpisodeMapBuilder($this->repository()));

        self::assertSame('The changes reach 9 matches.', $outcome->message);
        self::assertSame([[3, 0], [3, 0], [3, 0]], $this->counts());
    }

    public function testALibraryScanEndsTheRunAndTheNextRunGoesOnWhereItEnded(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'older'");
        $this->scanning = static fn(int $look): bool => $look >= 2;

        $paused = $this->runTask(new EpisodeMapBuilder($this->repository()), 1);

        self::assertSame('Paused for a library scan. The next run goes on after the scan. The changes reach 3 matches.', $paused->message);
        self::assertSame([2, 3], $this->repository()->seriesMatchedBefore('v' . EpisodeMapBuilder::VERSION . ':', 0, 10)->getValue());

        $this->scanning = static fn(int $look): bool => false;
        $this->lines = [];
        $rest = $this->runTask(new EpisodeMapBuilder($this->repository()), 1);
        self::assertSame('The changes reach 6 matches.', $rest->message);
        self::assertSame(['Matching 2 series again.', 'Matching the series again.', 'Matching the series again.'], $this->lines, 'The next run starts at the first series the last one left.');
    }

    /** On a server whose memory holds one run, a run ends for another task and the next takes up the rest. */
    public function testAnotherTaskThatNeedsTheMemoryEndsTheRunAndTheNextRunGoesOnWhereItEnded(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'older'");
        $this->room->endsAfter = 1;

        $paused = $this->runTask(new EpisodeMapBuilder($this->repository()), 1);

        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room. The changes reach 3 matches.', $paused->message);
        self::assertSame([2, 3], $this->repository()->seriesMatchedBefore('v' . EpisodeMapBuilder::VERSION . ':', 0, 10)->getValue());

        $this->room->endsAfter = -1;
        self::assertSame('The changes reach 6 matches.', $this->runTask(new EpisodeMapBuilder($this->repository()), 1)->message);
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled with a line that says how many
     * series it matched and that the next run goes on, and the next run takes up the rest.
     */
    public function testATimeLimitEndsTheRunAsCanceledAndTheNextRunGoesOnWhereItEnded(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'older'");
        $clock = new SettableMonotonicClock();
        $this->deadline = new TaskDeadline($clock);
        $this->deadline->beginSystemRun(1800);
        $this->scanning = static function (int $look) use ($clock): bool {
            $clock->advance(1800);

            return false;
        };

        $stopped = $this->execute(new EpisodeMapBuilder($this->repository()), 1);

        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        $outcome = $stopped->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Rebuild Episode Matches* stopped at its time limit of 30 minutes after it matched 1 of 3 series again, and the next run goes on from there. 3 matches of 1 series changed.'), $outcome->terminalMessage());
        self::assertSame([2, 3], $this->repository()->seriesMatchedBefore('v' . EpisodeMapBuilder::VERSION . ':', 0, 10)->getValue());

        $this->deadline = null;
        $this->scanning = static fn(int $look): bool => false;
        self::assertSame('The changes reach 6 matches.', $this->runTask(new EpisodeMapBuilder($this->repository()), 1)->message);
    }

    public function testStopEndsTheRunBeforeTheNextStep(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_map_key = 'older'");
        $this->cancel = true;

        $stopped = $this->execute(new EpisodeMapBuilder($this->repository()), 1);
        SystemTaskLines::assertLeavesTheCountToTheBar($stopped);

        self::assertTrue($stopped->isNoOp());
        self::assertSame(NameMark::fromStars('*Rebuild Episode Matches* was stopped after 0 of 3 series: 0 series were matched again, and no match changed.'), end($this->lines));
        self::assertSame([1, 2, 3], $this->repository()->seriesMatchedBefore('v' . EpisodeMapBuilder::VERSION . ':', 0, 10)->getValue());
    }

    private function series(int $title): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$title}, 'Show {$title}', '/tv/Show {$title}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$title}1, {$title}, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES ({$title}, 3, 'themoviedb', '{$title}0', 'source_id', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, fetched_at, created_at, updated_at)
            VALUES ({$title}, 3, 'themoviedb', 1, 'Season 1', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1, 2, 3] as $n) {
            $id = 100 * $title + $n;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$title}1, {$title}, {$n}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, {$title}, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '/tv/Show {$title}/S01E0{$n}.mkv', 'S01E0{$n}.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at)
                VALUES ({$id}, 1, 'sonarr', '" . self::NAMES[$n] . "', '2024-01-0{$n}', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, duration, fetched_at, created_at, updated_at)
                VALUES ({$title}, 3, 'themoviedb', 1, {$n}, '{$title}{$n}', '" . self::NAMES[$n] . "', '2024-01-0{$n}', " . (1800 + $n) . ", '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    private function repository(): EpisodeMapRepository
    {
        return new EpisodeMapRepository($this->main, $this->logger, $this->factory);
    }

    private function mergeService(EpisodeMapBuilder $builder): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            episodeMap: $builder,
        );
    }

    private function mergeAll(EpisodeMapBuilder $builder): void
    {
        $merged = $this->mergeService($builder)->mergeTitles([1, 2, 3]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    private function runTask(EpisodeMapBuilder $builder, int $perStep = 10): SystemTaskOutcome
    {
        $ran = $this->execute($builder, $perStep);
        SystemTaskLines::assertLeavesTheCountToTheBar($ran);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome;
    }

    /** @return Result<mixed> */
    private function execute(EpisodeMapBuilder $builder, int $perStep): Result
    {
        $look = 0;
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(function () use (&$look): Result {
            $look++;

            return Result::successWithBool(($this->scanning)($look));
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });
        $reporter->method('isCancelRequested')->willReturnCallback(fn(): bool => $this->cancel);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $task = new RebuildEpisodeMatchesSystemTask(
            $this->repository(),
            $builder,
            $this->mergeService($builder),
            $scans,
            $this->room,
            $this->deadline ?? new TaskDeadline(new SettableMonotonicClock()),
            self::createStub(ChangedRowsAnnouncer::class),
            $mercure,
            new ResultHandler($this->logger),
            $perStep,
        );

        $checked = $task->execute(new TaskExecutionContext(7, TaskKeys::of(RebuildEpisodeMatchesSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    /** @return array<int, list<array{entry: int, state: string, provider: string}>> Each series' matches. */
    private function storedMatches(): array
    {
        $out = [];
        foreach ($this->rows('SELECT e.media_title_id, m.media_entry_id, m.state, m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries e ON e.id = m.media_entry_id ORDER BY m.media_entry_id') as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)][] = ['entry' => RowCast::int($row['media_entry_id'] ?? null), 'state' => RowCast::string($row['state'] ?? null), 'provider' => RowCast::string($row['provider_id'] ?? null)];
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int}> Each series' files at their number and to review. */
    private function counts(): array
    {
        return array_map(
            static fn(array $row): array => [RowCast::int($row['episodes_at_number'] ?? null), RowCast::int($row['episodes_to_review'] ?? null)],
            $this->rows('SELECT episodes_at_number, episodes_to_review FROM metadataprovider_titles ORDER BY media_title_id'),
        );
    }

    /** @return list<string> The distinct starts of the map keys, up to the first colon. */
    private function keyMarks(): array
    {
        return array_values(array_unique(array_map(
            static fn(array $row): string => strstr(RowCast::string($row['episode_map_key'] ?? null), ':', true) . ':',
            $this->rows('SELECT episode_map_key FROM metadataprovider_titles ORDER BY media_title_id'),
        )));
    }
}
