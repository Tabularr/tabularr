<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAnswer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistories;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistory;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The reader asks the subtitle manager about each New Subtitles row Bazarr reported, with the
 * episode ids the Sonarr it follows holds for the video, stores the answer by the subtitle's
 * content hash, and leaves a row whose subtitle manager did not answer to be asked again.
 */
final class SubtitleDownloadReaderTest extends LibraryMutationDatabaseTest
{
    /** @var list<SubtitleDownloadLookup> */
    private array $lookups = [];

    /** @var list<Result<SubtitleDownloadAnswer>> */
    private array $answers = [];

    private int $followsAsked = 0;

    /** How many times a subtitle manager was asked about a pass. */
    private int $passes = 0;

    /** @var list<SubtitleReadDeadline|null> the time each question to a subtitle manager was given */
    private array $deadlines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr'), (2, 'bazarr', 'Bazarr', 'bazarr')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 1, 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 1, '/tv/Show/Show - S01E02.mkv', 'Show - S01E02.mkv', 'mkv', 1, 1, '2026-01-01 00:00:00'),
                   (2, 1, '/tv/Show/Show - S01E02.en.srt', 'Show - S01E02.en.srt', 'srt', 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 'sonarr', '101', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at)
            VALUES (1, 1, 2, 'hash-a', 'bazarr', 'new', datetime('now'))");
    }

    public function testItAsksWithTheEpisodeIdsOfTheFollowedSonarrAndStoresTheDownloadByItsHash(): void
    {
        $this->answers = [Result::successWithObject(new SubtitleDownloadAnswer(SubtitleDownloadOutcome::Found, 'opensubtitlescom', 91.67, ['series', 'episode'], ['release_group']), '')];
        self::assertSame(1, $this->stored($this->reader(['series' => 'sonarr'])));
        self::assertSame([['/tv/Show/Show - S01E02.en.srt', 'series', ['101']]], array_map(static fn(SubtitleDownloadLookup $lookup): array => [$lookup->subtitlePath, $lookup->kind->value, $lookup->remoteIds], $this->lookups));
        self::assertSame(
            [['subtitle_hash' => 'hash-a', 'connection_id' => 2, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67, 'matches_json' => '["series","episode"]', 'missed_matches_json' => '["release_group"]', 'action' => 'downloaded', 'asked' => 1]],
            $this->rows('SELECT subtitle_hash, connection_id, outcome, provider, score, matches_json, missed_matches_json, action, asked FROM media_subtitle_downloads'),
        );
        $known = $this->repository()->known(['hash-a'])->getValue();
        self::assertSame([SubtitleDownloadOutcome::Found, 'opensubtitlescom', SubtitleDownloadAction::Downloaded], [$known['hash-a']->outcome, $known['hash-a']->provider, $known['hash-a']->action]);
        self::assertSame([], $this->repository()->owed(3600, 4, 0, 20)->getValue());
    }

    public function testAKindTheConnectionLeavesBlankFollowsWhatTheServicesOwnSettingsName(): void
    {
        $this->answers = [Result::successWithObject(SubtitleDownloadAnswer::otherIds(), '')];
        $this->stored($this->reader([]));

        self::assertSame([1, ['101']], [$this->followsAsked, $this->lookups[0]->remoteIds]);
        self::assertSame([['outcome' => 'other_ids', 'provider' => '', 'score' => null]], $this->rows('SELECT outcome, provider, score FROM media_subtitle_downloads'));
    }

    public function testASubtitleTheHistoryDoesNotListYetIsAskedAgainAFewTimes(): void
    {
        $this->answers = [Result::successWithObject(SubtitleDownloadAnswer::notListed(), '')];
        $repository = $this->repository();

        self::assertSame([1], $repository->owed(3600, 4, 0, 20)->getValue());
        $this->stored($this->reader(['series' => 'sonarr']));
        self::assertSame([], $repository->owed(3600, 4, 30, 20)->getValue(), 'read within the last 30 seconds');
        self::assertSame([1], $repository->owed(3600, 4, -1, 20)->getValue(), 'read before the window to read again');
        $this->stored($this->reader(['series' => 'sonarr']));
        $this->stored($this->reader(['series' => 'sonarr']));
        $this->stored($this->reader(['series' => 'sonarr']));
        self::assertSame([['asked' => 4]], $this->rows('SELECT asked FROM media_subtitle_downloads'));
        self::assertSame([], $repository->owed(3600, 4, -1, 20)->getValue(), 'four reads are all it gets');
    }

    public function testASubtitleManagerThatDoesNotAnswerStoresNothing(): void
    {
        $this->answers = [Result::dependencyFailure('Bazarr did not answer.', LogLevel::Warning)];

        self::assertSame(0, $this->stored($this->reader(['series' => 'sonarr'])));
        self::assertSame([], $this->rows('SELECT * FROM media_subtitle_downloads'));
        self::assertSame([1], $this->repository()->owed(3600, 4, 0, 20)->getValue());
    }

    /**
     * A subtitle a scan listed may be one Bazarr downloaded or someone uploaded in Bazarr without
     * a trigger, so its history is read too, and the read keeps the subtitle manager it came
     * from, which the row names.
     */
    public function testASubtitleAScanListedIsReadAndKeepsTheSubtitleManagerItCameFrom(): void
    {
        $this->exec("UPDATE media_new_subtitles SET source_kind = 'scan'");
        $this->answers = [Result::successWithObject(new SubtitleDownloadAnswer(SubtitleDownloadOutcome::Found, 'manual', 100.0, [], [], SubtitleDownloadAction::Uploaded), '')];

        self::assertSame(1, $this->stored($this->reader(['series' => 'sonarr'])));
        $known = $this->repository()->known(['hash-a'])->getValue()['hash-a'];
        self::assertSame([2, 'bazarr', true, true], [$known->connectionId, $known->connectionType, $known->heldByManager(), $known->isUpload()]);
        self::assertSame([1], array_keys($this->repository()->knownOfRows([1])->getValue()));
        self::assertSame([], $this->repository()->owed(3600, 4, 0, 20)->getValue(), 'The background read stays with what Bazarr reported.');
    }

    /** A subtitle Tabularr wrote or a person uploaded in Tabularr came from no subtitle manager, so nothing asks. */
    public function testASubtitleTabularrWroteIsNotRead(): void
    {
        $this->exec("UPDATE media_new_subtitles SET source_kind = 'task'");

        self::assertSame(0, $this->stored($this->reader(['series' => 'sonarr'])));
        self::assertSame([], $this->lookups);
    }

    public function testARowListedBeforeTheWindowIsReadWithTheRowsThatHaveNoReadYet(): void
    {
        $this->exec("UPDATE media_new_subtitles SET listed_at = datetime('now', '-2 hours')");

        self::assertSame([], $this->repository()->owed(3600, 4, 0, 20)->getValue());
        self::assertSame([1], $this->repository()->unread(20)->getValue());
    }

    /**
     * One pass asks a subtitle manager once about all of its subtitles, so the service reads its
     * whole history once, and rows that hold the same content are one subtitle whose read both
     * rows get.
     */
    public function testAPassAsksTheSubtitleManagerOnceAboutAllOfItsSubtitles(): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (3, 1, '/tv/Show/Show - S01E02.fr.srt', 'Show - S01E02.fr.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (4, 1, '/tv/Show/Show - S01E02.copy.srt', 'Show - S01E02.copy.srt', 'srt', 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at)
            VALUES (2, 1, 3, 'hash-b', 'scan', 'new', datetime('now')), (3, 1, 4, 'hash-a', 'scan', 'new', datetime('now'))");
        $this->answers = [Result::successWithObject(SubtitleDownloadAnswer::notListed(), '')];

        $read = $this->reader(['series' => 'sonarr'])->read([1, 2, 3]);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(1, $this->passes, 'one question for the whole pass');
        self::assertSame(['/tv/Show/Show - S01E02.en.srt', '/tv/Show/Show - S01E02.fr.srt'], array_map(static fn(SubtitleDownloadLookup $lookup): string => $lookup->subtitlePath, $this->lookups));
        $stored = $read->getValue();
        sort($stored);
        self::assertSame([1, 2, 3], $stored, 'Both rows of the same content have a read now.');
        self::assertSame([['subtitle_hash' => 'hash-a', 'outcome' => 'not_listed'], ['subtitle_hash' => 'hash-b', 'outcome' => 'not_listed']], $this->rows('SELECT subtitle_hash, outcome FROM media_subtitle_downloads ORDER BY subtitle_hash'));
    }

    /**
     * The rows with no stored read are the ones a pass can store a read of: subtitle files of a
     * series or a movie that a subtitle manager may have written, the waiting ones first. A row
     * of another kind, a track, and a row Tabularr wrote are never named, so no pass asks about
     * them over and over.
     */
    public function testTheRowsWithNoReadAreTheOnesAPassCanRead(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (2, '/music/Artist', 'artist', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (2, 2, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (3, 1, '/tv/Show/Show - S01E02.fr.srt', 'Show - S01E02.fr.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (4, 1, '/tv/Show/Show - S01E02.de.srt', 'Show - S01E02.de.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (5, 2, '/music/Artist/Song.lrc', 'Song.lrc', 'lrc', 1, 1, '2026-01-01 00:00:00'),
                   (6, 1, '/tv/Show/Show - S01E02.es.srt', 'Show - S01E02.es.srt', 'srt', 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at)
            VALUES (2, 1, 3, NULL, 'hash-b', 'scan', 'new', datetime('now', '-3 days'), datetime('now')),
                   (3, 1, 4, NULL, 'hash-c', 'task', 'new', datetime('now'), NULL),
                   (4, 2, 5, NULL, 'hash-d', 'scan', 'new', datetime('now'), NULL),
                   (5, 1, 1, 2, 'hash-e', 'embedded', 'new', datetime('now'), NULL),
                   (6, 1, 6, NULL, 'hash-f', 'scan', 'new', datetime('now', '-1 day'), NULL)");
        $repository = $this->repository();

        self::assertSame([1, 6, 2], $repository->unread(20)->getValue(), 'the waiting rows first, the newest listed first, then the checked one');
        self::assertSame([1, 6], $repository->unread(2)->getValue());
        self::assertSame([2, 6], $repository->unreadAmong([2, 3, 4, 5, 6])->getValue());

        $this->exec("INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, asked, read_at) VALUES ('hash-f', 2, 'not_listed', 1, datetime('now'))");
        self::assertSame([1, 2], $repository->unread(20)->getValue(), 'A subtitle stored as not listed is not read again.');
    }

    /** A page's asks are kept in the order they came, once each, until their pass ends them. */
    public function testThePagesAsksAreKeptOnceEachUntilTheirPassEndsThem(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::subtitleDownloadAskStatements() as $statement) {
            $this->exec($statement);
        }
        $repository = $this->repository();
        self::assertSame([], $repository->asked(20)->getValue());

        self::assertTrue($repository->ask([9, 4])->isSuccess());
        $this->exec("UPDATE runtime.media_subtitle_download_asks SET asked_at = '2026-12-01 00:00:00'");
        self::assertTrue($repository->ask([4, 2, 2])->isSuccess());

        self::assertSame([4, 9, 2], $repository->asked(20)->getValue(), 'A row asked for again keeps its first place.');
        self::assertSame([4, 9], $repository->asked(2)->getValue());
        self::assertTrue($repository->endAsks([4, 2])->isSuccess());
        self::assertSame([9], $repository->asked(20)->getValue());
    }

    /**
     * When no subtitle manager answered a pass, a page's ask waits until Tabularr asks again, and
     * the page reads that time, so its row says when. A page drawn again meanwhile does not bring
     * the ask forward, so it does not ask a failing Bazarr at every drawing, and the ask of a row
     * that is gone is ended.
     */
    public function testAnAskNoSubtitleManagerAnsweredWaitsUntilTabularrAsksAgain(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::subtitleDownloadAskStatements() as $statement) {
            $this->exec($statement);
        }
        $repository = $this->repository();
        self::assertTrue($repository->ask([1, 7])->isSuccess());
        $before = time();

        self::assertTrue($repository->askAgainAfter([1, 7], 300)->isSuccess());

        self::assertSame([], $repository->asked(20)->getValue(), 'The ask waits until it is due, and row 7 is gone, so its ask is ended.');
        $again = $repository->askedAgainAt([1, 7])->getValue();
        self::assertSame([1], array_keys($again));
        self::assertGreaterThanOrEqual($before + 300, DbClock::parse($again[1]));
        self::assertLessThanOrEqual(time() + 300, DbClock::parse($again[1]));
        self::assertTrue($repository->ask([1])->isSuccess());
        self::assertSame([], $repository->asked(20)->getValue(), 'A page drawn again does not bring the ask forward.');

        $this->exec("UPDATE runtime.media_subtitle_download_asks SET asked_at = '2026-12-01 00:00:00'");
        self::assertSame([1], $repository->asked(20)->getValue(), 'Once it is due, the background reads the row again.');
        self::assertSame([], $repository->askedAgainAt([1])->getValue(), 'A due ask says nothing about a later time.');
    }

    /**
     * The time of a pass no subtitle manager answered is kept beside the asks, so a restart of the
     * background runner reads how long ago it was, and a pass that stored a read forgets it.
     */
    public function testTheTimeOfAPassNoSubtitleManagerAnsweredIsKeptUntilAPassStoresARead(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::subtitleDownloadAwayStatements() as $statement) {
            $this->exec($statement);
        }
        $repository = $this->repository();
        self::assertNull($repository->secondsSinceAway()->getValue(), 'No pass failed yet.');

        self::assertTrue($repository->recordAway()->isSuccess());
        self::assertTrue($repository->recordAway()->isSuccess(), 'A second failed pass replaces the time.');
        self::assertLessThanOrEqual(1, $repository->secondsSinceAway()->getValue());

        // The time is set by the clock it is read by, because PHP's clock can be a second ahead of SQLite's.
        $this->exec("UPDATE runtime.media_subtitle_download_failures SET failed_at = datetime('now', '-120 seconds')");
        self::assertGreaterThanOrEqual(120, $repository->secondsSinceAway()->getValue());

        self::assertTrue($repository->endAway()->isSuccess());
        self::assertNull($repository->secondsSinceAway()->getValue(), 'A pass that stored a read forgets it.');
    }

    /**
     * The time a pass was given reaches the subtitle manager, which asks about no further
     * subtitle once it is up, and a second subtitle manager is not asked once it is up.
     */
    public function testThePassesTimeReachesTheSubtitleManager(): void
    {
        $this->answers = [Result::successWithObject(SubtitleDownloadAnswer::notListed(), '')];
        $clock = new SettableMonotonicClock();
        $deadline = SubtitleReadDeadline::after($clock, 20);

        self::assertTrue($this->reader(['series' => 'sonarr'])->read([1], $deadline)->isSuccess());
        self::assertSame([$deadline], $this->deadlines);
    }

    /** How many subtitles one read of the first row stored. */
    private function stored(SubtitleDownloadReader $reader): int
    {
        $read = $reader->read([1]);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return count($read->getValue());
    }

    private function repository(): SubtitleDownloadRepository
    {
        return new SubtitleDownloadRepository($this->main, $this->logger, $this->factory);
    }

    /** @param array<string, string> $follows */
    private function reader(array $follows): SubtitleDownloadReader
    {
        $sonarr = new Connection('sonarr', 'Sonarr', 'sonarr', true, '192.0.2.8', 8989, false, '', 'k', '');
        $bazarr = new Connection('bazarr', 'Bazarr', 'bazarr', true, '192.0.2.8', 6767, false, '', 'k', '', follows: $follows);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn(['sonarr' => $sonarr, 'bazarr' => $bazarr]);
        $history = new class ($this) implements SubtitleDownloadHistory {
            public function __construct(private readonly SubtitleDownloadReaderTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function downloadsOf(Connection $connection, array $lookups, ?SubtitleReadDeadline $deadline = null): Result
            {
                return $this->test->answers($lookups, $deadline);
            }
        };
        $follows = new class ($this) implements SubtitleManagerFollows {
            public function __construct(private readonly SubtitleDownloadReaderTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function followed(Connection $connection, array $mediaManagers): Result
            {
                return $this->test->follow();
            }
        };

        return new SubtitleDownloadReader(
            $this->repository(),
            new SubtitleDownloadHistories(['bazarr' => $history]),
            new SubtitleManagerFollowsRegistry(['bazarr' => $follows]),
            $registry,
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    /**
     * What the subtitle manager answers a pass: the one answer of the test for each subtitle, or
     * its failure for the whole pass.
     *
     * @param array<int, SubtitleDownloadLookup> $lookups
     * @return Result<array<int, SubtitleDownloadAnswer>>
     */
    public function answers(array $lookups, ?SubtitleReadDeadline $deadline = null): Result
    {
        $this->passes++;
        $this->deadlines[] = $deadline;
        array_push($this->lookups, ...array_values($lookups));
        if ($this->answers[0]->isFailure()) {
            return $this->answers[0];
        }

        return Result::successWithArray(array_map(fn(SubtitleDownloadLookup $lookup): SubtitleDownloadAnswer => $this->answers[0]->getValue(), $lookups));
    }

    /** @return Result<array<string, string>> */
    public function follow(): Result
    {
        $this->followsAsked++;

        return Result::successWithArray(['series' => 'sonarr']);
    }
}
