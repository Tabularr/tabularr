<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Statistics\LibraryAddedDates;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Library/Statistics/LibraryAddedDates.php
 *
 * A file a task rewrites keeps the date it was first added, as its title does, when no media
 * server dates it: Edit Tracks and Embed Subtitles write the file again at its own path, and a
 * conversion writes it under another extension, and each leaves a new row whose modified time is
 * the rewrite's. A file that came back after it was deleted is added again on the day it came back.
 */
final class LibraryAddedDatesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-19 10:00:00';

    /** When the first file was added, a year before the rewrite. */
    private const int FIRST_ADDED = 1_734_000_000;

    private string $root;
    private MainDatabase $main;
    private SqliteConnection $db;
    private MediaFileLifecycleRepository $lifecycle;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('file-added'));
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->root);
        $logger = new SpyLogger();
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->main,
            $logger,
            new RuntimeDatabase($logger, $this->root),
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $factory = new SqliteRunnerFactory();
        $this->lifecycle = new MediaFileLifecycleRepository($this->main, $logger, $factory, new MediaWriteTransaction($this->main, $logger, $factory), new MediaFileRepository($this->main, $logger, $factory));
        mkdir($this->root . '/Library/Show', 0777, true);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '{$this->root}/Library/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Edit Tracks writes the video again at its own path. */
    public function testAVideoEditTracksWroteKeepsTheDateItWasFirstAdded(): void
    {
        $new = $this->rewrite('Show - S01E01.mkv', 'Show - S01E01.mkv');

        self::assertSame(self::FIRST_ADDED, $this->fileAdded($new));
    }

    /** Embed Subtitles writes the video again at its own path and takes in its subtitle file. */
    public function testAVideoEmbedSubtitlesWroteKeepsTheDateItWasFirstAdded(): void
    {
        $this->addFile(2, 'Show - S01E01.en.srt', self::FIRST_ADDED + 60);
        $new = $this->rewrite('Show - S01E01.mkv', 'Show - S01E01.mkv');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = '" . DeleteReason::CONSUMED . "' WHERE id = 2");

        self::assertSame(self::FIRST_ADDED, $this->fileAdded($new));
    }

    /** A conversion writes the video under another extension and the original goes. */
    public function testAVideoAConversionWroteKeepsTheDateItWasFirstAdded(): void
    {
        $new = $this->rewrite('Show - S01E01.avi', 'Show - S01E01.mkv');

        self::assertSame(self::FIRST_ADDED, $this->fileAdded($new));
    }

    /** A file rewritten twice keeps the date of its first version. */
    public function testAVideoRewrittenTwiceKeepsTheDateOfItsFirstVersion(): void
    {
        $first = $this->rewrite('Show - S01E01.avi', 'Show - S01E01.mkv');
        touch($this->root . '/Library/Show/Show - S01E01.mkv', time() + 10);
        $replaced = $this->lifecycle->replaceProcessedFile($this->path('Show - S01E01.mkv'), $this->path('Show - S01E01.mkv'), DeleteReason::PROCESSED, self::NOW, null, $first);
        self::assertIsArray($replaced);

        self::assertSame(self::FIRST_ADDED, $this->fileAdded(Cast::toInt($replaced['new_media_file_id'] ?? 0)));
    }

    /**
     * A file deleted and then found again at the same path came back on its own day, so it is
     * added then, and the rewrite of the file that came back keeps that day.
     */
    public function testAFileThatCameBackAfterItWasDeletedIsAddedTheDayItCameBack(): void
    {
        $this->addFile(1, 'Show - S01E01.mkv', self::FIRST_ADDED);
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = '" . DeleteReason::TRASHED . "' WHERE id = 1");
        $back = self::FIRST_ADDED + 86400 * 100;
        $this->addFile(3, 'Show - S01E01.mkv', $back);
        touch($this->path('Show - S01E01.mkv'), $back + 86400 * 200);

        $replaced = $this->lifecycle->replaceProcessedFile($this->path('Show - S01E01.mkv'), $this->path('Show - S01E01.mkv'), DeleteReason::PROCESSED, self::NOW, null, 3);
        self::assertIsArray($replaced);

        self::assertSame($back, $this->fileAdded(3));
        self::assertSame($back, $this->fileAdded(Cast::toInt($replaced['new_media_file_id'] ?? 0)));
    }

    /** A media server's date for the new row still wins over the files' own. */
    public function testAMediaServersDateStillWins(): void
    {
        $new = $this->rewrite('Show - S01E01.mkv', 'Show - S01E01.mkv');
        $this->exec("INSERT INTO media_file_server_added_dates (media_file_id, added_at) VALUES ({$new}, 1700000000)");

        self::assertSame(1_700_000_000, $this->fileAdded($new));
    }

    /** The reasons a version ended with that name a version which came in its place are the ones its title's date reads. */
    public function testTheReasonsAFileFollowsAreTheOnesItsTitleFollows(): void
    {
        foreach (\App\Core\Database\Schema\CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS as $reason) {
            self::assertStringContainsString("'" . $reason . "'", LibraryAddedDates::FILE_SQL);
        }
        self::assertSame(count(\App\Core\Database\Schema\CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS) * 2, substr_count(LibraryAddedDates::FILE_SQL, "', '") + 2);
    }

    /**
     * Adds the first version of a file, then rewrites it as a task does, the new file modified now,
     * and returns the new row's ID.
     */
    private function rewrite(string $from, string $to): int
    {
        $this->addFile(1, $from, self::FIRST_ADDED);
        if ($from !== $to) {
            file_put_contents($this->path($to), 'rewritten');
        }
        touch($this->path($to), time());
        $replaced = $this->lifecycle->replaceProcessedFile($this->path($from), $this->path($to), DeleteReason::PROCESSED, self::NOW, null, 1);
        self::assertIsArray($replaced);
        $new = Cast::toInt($replaced['new_media_file_id'] ?? 0);
        self::assertGreaterThan(1, $new);
        self::assertGreaterThan(self::FIRST_ADDED + 86400 * 300, RowCast::int($this->db->querySingle('SELECT file_mtime FROM media_files WHERE id = ' . $new)), 'The new row has the rewrite\'s modified time.');

        return $new;
    }

    private function addFile(int $id, string $name, int $mtime): void
    {
        file_put_contents($this->path($name), 'bytes');
        $path = $this->path($name);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, 1, '{$path}', '{$name}', '{$extension}', 5, {$mtime}, '" . self::NOW . "')");
    }

    private function fileAdded(int $id): int
    {
        return RowCast::int($this->db->querySingle('SELECT ' . LibraryAddedDates::FILE_SQL . ' FROM media_files mf WHERE mf.id = ' . $id));
    }

    private function path(string $name): string
    {
        return $this->root . '/Library/Show/' . $name;
    }

    private function exec(string $sql): void
    {
        self::assertNotFalse($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
