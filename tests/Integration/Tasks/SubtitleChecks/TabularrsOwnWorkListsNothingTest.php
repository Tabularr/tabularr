<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\SubtitleChecks;

use App\Config\Config;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\FileRestoreService;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower;
use App\Tasks\SubtitleChecks\TaskTrackCheckFollower;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\UploadFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * New Subtitles is where a person checks the subtitles that arrive from outside Tabularr, and it is
 * never the place to check Tabularr's own work, which Staged Files and Edit Subtitles are.
 *
 * Every built-in task that writes files is read from the task classes, so a new one cannot be left
 * out, and each is run through the two followers with every kind of change a task can record, a
 * subtitle and a video each time, while every switch of the page is on. None may add a row, and a
 * row the page holds keeps its state. The three tasks that bring a person's files are the only
 * ones whose files arrive.
 */
final class TabularrsOwnWorkListsNothingTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    /** The tasks that bring files a person gives Tabularr, so a subtitle among them is one to check. */
    private const array BRING_A_PERSONS_FILES = [ImportFiles::class, UploadFiles::class, UploadSubtitles::class];

    private const string CAME = '2026-12-01 10:00:00';

    /** A number for each file's name and bytes, so no two files of the test are the same. */
    private int $files = 0;

    /** @var array<int, string> The state the page is to hold each file in after a task, by its `media_files` id. */
    private array $expected = [];

    protected function setUp(): void
    {
        $this->bootTheApp('own-work-lists-nothing');
        $this->service(Config::class)->setDatabaseSettings([
            SubtitleChecks::ENABLED_SETTING          => '1',
            SubtitleChecks::LIST_EMBEDDED_SETTING    => '1',
            SubtitleChecks::LANGUAGES_SETTING        => 'en',
            SubtitleChecks::LIST_NO_LANGUAGE_SETTING => '1',
        ]);
        $this->appDb()->exec("INSERT INTO libraries (id, name, kind) VALUES (2, 'Series', 'library')");
        $this->appDb()->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '{$this->appRoot}', 'series', '" . self::CAME . "', '" . self::CAME . "')");
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testNoTaskOfTabularrsAddsARowAndEveryRowKeepsItsState(): void
    {
        $this->appDb()->exec('BEGIN');
        $facts = $this->everyChange();
        $before = $this->rows();
        self::assertCount(3 * 16, $before, 'The page holds a subtitle and a track in each state before each kind of change.');
        $listing = [];
        $changed = [];
        foreach (self::tasksThatWriteFiles() as $class) {
            $this->appDb()->exec('SAVEPOINT one_task');
            $this->follow($class, $facts);
            foreach ($this->rows() as $file => $state) {
                // A new file of a subtitle the page held has its state, and any other has no row.
                $expected = $this->expected[$file] ?? null;
                if ($expected === null) {
                    $listing[$class] = $class;
                } elseif ($state !== $expected) {
                    $changed[] = "{$class} left a subtitle that was {$expected} {$state}.";
                }
            }
            $lost = array_diff_key($this->expected, $this->rows());
            if ($lost !== []) {
                $changed[] = $class . ' lost the row of ' . count($lost) . ' subtitles it wrote again.';
            }
            $this->appDb()->exec('ROLLBACK TO one_task');
        }
        $this->appDb()->exec('ROLLBACK');

        self::assertSame(self::BRING_A_PERSONS_FILES, array_values($listing), 'New Subtitles lists only what arrives from outside Tabularr. A task that writes or changes a subtitle, or the tracks of a video, adds no row.');
        self::assertSame([], $changed, 'What the page holds keeps its state through Tabularr\'s own work.');
    }

    /** An output Accept Staged Output installs is the work of the task that made it. */
    public function testAnAcceptedOutputAddsNoRow(): void
    {
        foreach ([true, false] as $isVideo) {
            $old = $this->file($isVideo);
            $this->follow(AcceptStagedOutput::class, [MediaMutationFact::splitIntoIndependent($old, [$this->file(true)]), MediaMutationFact::independentAdded($this->file(false))->madeFrom($old), MediaMutationFact::sidecarAdded($this->file(false))->madeFrom($old)]);
        }

        self::assertSame([], $this->rows());
    }

    /**
     * A restore puts back the version a task had rewritten, which is Tabularr's own work too, so the
     * subtitle the page holds follows to the version that is live again, with its state, and one the
     * page never held adds no row.
     */
    public function testARestoreTakesTheRowBackToTheRestoredVersion(): void
    {
        $expected = [];
        foreach ([null, 'waiting', 'checked', 'ignored'] as $state) {
            foreach ([false, true] as $isVideo) {
                $this->file(true);
                $version = $this->file($isVideo, sameItem: !$isVideo);
                $made = $this->file($isVideo, sameItem: true);
                if ($state !== null) {
                    $this->hold($version, $isVideo, $state);
                    $expected[$version] = $state;
                }
                $this->appDb()->exec("UPDATE media_files SET deleted_at = '" . self::CAME . "', deleted_reason = 'processed' WHERE id = {$version}");
                $this->follow($isVideo ? 'Remux' : 'CleanSubtitleFiles', [MediaMutationFact::contentReplaced($version, $made)]);
                $this->appDb()->exec("UPDATE media_files SET deleted_at = '" . self::CAME . "', deleted_reason = 'superseded' WHERE id = {$made}");
                $this->appDb()->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = {$version}");
                $restored = $this->service(MediaFileRepository::class)->findFileById($version)->getValue();
                self::assertInstanceOf(MediaFile::class, $restored);
                // The stored MediaInfo is of the file as it is, so nothing reads the made-up video.
                touch($restored->filePath, 1);
                $this->appDb()->exec('UPDATE mediainfo_general_tracks SET source_mtime = 1, source_size = ' . strlen($this->bytesOf($version)) . " WHERE media_file_id = {$version}");

                $this->service(FileRestoreService::class)->finishRestore($restored, $made, queueCompletion: false);
            }
        }

        self::assertSame($expected, $this->rows());
    }

    /**
     * A scan owed the listing of a video, a task made a new file of it whose MediaInfo was not read, and a
     * person restored the video. Its track arrived with it, so the page lists it from the restored video.
     */
    public function testARestoreTakesAListingOwedToTheRestoredVersion(): void
    {
        $version = $this->file(true);
        $made = $this->file(true, sameItem: true);
        $checks = $this->service(EmbeddedTrackChecks::class);
        self::assertTrue($checks->oweListing([$version])->isSuccess());
        $this->appDb()->exec("UPDATE media_files SET deleted_at = '" . self::CAME . "', deleted_reason = 'processed' WHERE id = {$version}");
        self::assertTrue($checks->owedListingFollows($version, [$made], (new EmbeddedTrackFacts())->withAdded([0]))->getValue());
        self::assertSame([], $this->rows());
        $this->appDb()->exec("UPDATE media_files SET deleted_at = '" . self::CAME . "', deleted_reason = 'superseded' WHERE id = {$made}");
        $this->appDb()->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = {$version}");
        $restored = $this->service(MediaFileRepository::class)->findFileById($version)->getValue();
        self::assertInstanceOf(MediaFile::class, $restored);
        touch($restored->filePath, 1);
        $this->appDb()->exec('UPDATE mediainfo_general_tracks SET source_mtime = 1, source_size = ' . strlen($this->bytesOf($version)) . " WHERE media_file_id = {$version}");

        $this->service(FileRestoreService::class)->finishRestore($restored, $made, queueCompletion: false);

        self::assertSame([$version => 'waiting'], $this->rows());
        self::assertSame([], $checks->takeOwedListings()->getValue());
    }

    /**
     * The facts of every kind of change on a subtitle file and on a video with one track, each on an
     * episode of its own, for one the page does not hold and for one it holds in each state. The
     * state each file is to have on the page afterwards goes to `$expected`.
     *
     * @return list<MediaMutationFact>
     */
    private function everyChange(): array
    {
        $facts = [];
        foreach (MediaMutationKind::cases() as $kind) {
            foreach ([null, 'waiting', 'checked', 'ignored'] as $state) {
                foreach ([false, true] as $isVideo) {
                    $this->file(true);
                    $old = $this->file($isVideo, sameItem: !$isVideo);
                    $gone = $kind === MediaMutationKind::Trashed || $kind === MediaMutationKind::AuxConsumed;
                    // A move keeps the bytes, and every other change writes new ones.
                    $new = $gone ? 0 : $this->file($isVideo, sameItem: true, bytes: $kind === MediaMutationKind::Moved ? $this->bytesOf($old) : null);
                    $added = $kind === MediaMutationKind::SidecarAdded || $kind === MediaMutationKind::IndependentAdded;
                    if ($state !== null) {
                        $this->hold($old, $isVideo, $state);
                        // The original of a split keeps its own row for a Restore, as a trashed file does.
                        $this->expected[$old] = $state;
                        if (!$added && !$gone) {
                            $this->expected[$new] = $state;
                        }
                    }
                    if (!$added) {
                        $this->appDb()->exec("UPDATE media_files SET deleted_at = '" . self::CAME . "', deleted_reason = 'processed' WHERE id = {$old}");
                    }
                    $moves = in_array($kind, [MediaMutationKind::ContentReplaced, MediaMutationKind::Renamed, MediaMutationKind::Moved], true);
                    if ($moves) {
                        unset($this->expected[$old]);
                    }
                    $facts[] = match ($kind) {
                        MediaMutationKind::ContentReplaced      => MediaMutationFact::contentReplaced($old, $new),
                        MediaMutationKind::Renamed              => MediaMutationFact::renamed($old, $new),
                        MediaMutationKind::Moved                => MediaMutationFact::moved($old, $new),
                        MediaMutationKind::Trashed              => MediaMutationFact::trashed($old),
                        MediaMutationKind::SidecarAdded         => MediaMutationFact::sidecarAdded($new)->madeFrom($old),
                        MediaMutationKind::IndependentAdded     => MediaMutationFact::independentAdded($new)->madeFrom($old),
                        MediaMutationKind::SplitIntoIndependent => MediaMutationFact::splitIntoIndependent($old, [$new]),
                        MediaMutationKind::AuxConsumed          => MediaMutationFact::auxConsumed($old),
                    };
                }
            }
        }

        return $facts;
    }

    /** @param list<MediaMutationFact> $facts */
    private function follow(string $class, array $facts): void
    {
        $recorded = (new EmbeddedTrackFacts())->withRetimed('uid:7')->withSidecar(new EmbeddedSidecar('/nowhere.en.srt', 'en', null, SubtitleContentHash::ofBytes('nowhere')));
        $trackFacts = [];
        foreach ($facts as $fact) {
            $trackFacts[$fact->sourceMediaFileId ?? 0] = $recorded;
        }
        $this->service(TaskSubtitleCheckFollower::class)->follow($class, $facts);
        $this->service(TaskTrackCheckFollower::class)->follow($class, $facts, $trackFacts);
    }

    /** Puts a file, or the one track of a video, on the page in this state, as one a scan found. */
    private function hold(int $file, bool $isVideo, string $state): void
    {
        $hash = $isVideo ? 'track:' . $file . ':uid:7' : SubtitleContentHash::ofBytes($this->bytesOf($file));
        $checked = $state === 'checked' ? "'" . self::CAME . "'" : 'NULL';
        $ignored = $state === 'ignored' ? "'" . self::CAME . "'" : 'NULL';
        self::assertTrue($this->appDb()->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, ignored_at, language)
            SELECT media_item_id, id, " . ($isVideo ? '2' : 'NULL') . ", '{$hash}', '" . ($isVideo ? 'embedded' : 'scan') . "', 'new', '" . self::CAME . "', {$checked}, {$ignored}, 'EN' FROM media_files WHERE id = {$file}"));
    }

    /** Writes a live file, a video with one English track or an English subtitle, on an episode of its own or on the last one. */
    private function file(bool $isVideo, bool $sameItem = false, ?string $bytes = null): int
    {
        $db = $this->appDb();
        if (!$sameItem) {
            self::assertTrue($db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES (1, 'media', '" . self::CAME . "', '" . self::CAME . "')"));
        }
        $item = RowCast::int($db->querySingle('SELECT max(id) FROM media_items'));
        $name = 'Show ' . ++$this->files . ($isVideo ? '.mkv' : '.en.srt');
        $bytes ??= "1\n00:00:01,000 --> 00:00:02,000\nLine {$this->files}\n\n";
        file_put_contents($this->appRoot . '/' . $name, $bytes);
        self::assertTrue($db->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            VALUES ({$item}, 2, '{$this->appRoot}/{$name}', '{$name}', '" . ($isVideo ? 'mkv' : 'srt') . "', " . strlen($bytes) . ", 1, x'" . bin2hex(pack('J', $this->files) . pack('J', 0)) . "', '" . self::CAME . "')"), $db->lastErrorMsg());
        $id = $db->lastInsertRowID();
        if ($isVideo) {
            self::storeTrack($db, $id);
        }

        return $id;
    }

    private function bytesOf(int $file): string
    {
        return (string) file_get_contents(RowCast::string($this->appDb()->querySingle('SELECT file_path FROM media_files WHERE id = ' . $file)));
    }

    /** Stores the MediaInfo of a video with one English subtitle track, as a batch stores it for each video it made. */
    private static function storeTrack(SqliteConnection $db, int $id): void
    {
        self::assertTrue($db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, text_count) VALUES ({$id}, 1, 10, 1)"));
        self::assertTrue($db->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, unique_id, format, title, language, language_normalized) VALUES ({$id}, 2, '7', 'UTF-8', 'English', 'en', 'en')"));
    }

    /** @return array<int, string> The state of every row of the table, shown on the page or not, by its file. */
    private function rows(): array
    {
        $found = $this->appDb()->query("SELECT media_file_id, CASE WHEN ignored_at IS NOT NULL THEN 'ignored' WHEN checked_at IS NOT NULL THEN 'checked' ELSE 'waiting' END AS state FROM media_new_subtitles ORDER BY id");
        self::assertNotFalse($found);
        $rows = [];
        while (($row = $found->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['media_file_id'] ?? null)] = RowCast::string($row['state'] ?? null);
        }

        return $rows;
    }

    /** @return list<string> Every built-in task that writes files, by its class. */
    private static function tasksThatWriteFiles(): array
    {
        $tasks = [];
        $scanner = new TaskClassScanner();
        foreach ($scanner->scan(__DIR__ . '/../../../../src/Tasks/User', 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            $effect = $attribute === null ? null : TaskRegistry::fromAttribute($class, $attribute)->effect()?->value;
            if ($effect !== null && $effect !== 'report-only' && $effect !== 'connected-apps') {
                $tasks[] = $class;
            }
        }
        sort($tasks);
        self::assertGreaterThan(50, count($tasks), 'The scan must find the tasks that write files.');

        return $tasks;
    }
}
