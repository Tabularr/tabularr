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

    /**
     * File Added as it read a file's versions at read time before the side table kept them, with no
     * media server, which the kept date must equal for every file.
     */
    private const string WALK_SQL = "COALESCE(
            (SELECT mfsad.added_at FROM media_file_server_added_dates mfsad WHERE mfsad.media_file_id = mf.id),
            (SELECT MIN(v.file_mtime) FROM media_files v
              WHERE v.media_item_id = mf.media_item_id AND v.id <= mf.id AND v.file_mtime >= 631152000
                AND (v.id = mf.id OR (v.deleted_at IS NOT NULL AND v.deleted_reason IN ('processed', 'changed', 'renamed', 'moved', 'consumed', 'joined', 'media_manager_upgraded', 'upload_replaced')))
                AND NOT EXISTS (SELECT 1 FROM media_files b WHERE b.media_item_id = mf.media_item_id AND b.id > v.id AND b.id < mf.id
                                   AND (b.deleted_at IS NULL OR IFNULL(b.deleted_reason, '') NOT IN ('processed', 'changed', 'renamed', 'moved', 'consumed', 'joined', 'media_manager_upgraded', 'upload_replaced')))),
            CASE WHEN mf.file_mtime >= 631152000 THEN mf.file_mtime END)";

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

    /** A file removed from the database takes its kept date with it, so a later file given its id reads its own. */
    public function testARemovedFileTakesItsKeptDateWithIt(): void
    {
        $new = $this->rewrite('Show - S01E01.mkv', 'Show - S01E01.mkv');
        self::assertSame(self::FIRST_ADDED, RowCast::int($this->db->querySingle('SELECT first_mtime FROM media_file_first_mtimes WHERE media_file_id = ' . $new)));

        $this->exec('DELETE FROM media_files WHERE id = ' . $new);

        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_file_first_mtimes')));
    }

    /**
     * File Added reads one row of each date table by its key and no other version of the file, so a
     * page that sorts or counts by it pays two lookups a file, as before files followed their versions.
     */
    public function testFileAddedIsOneLookupOfEachDateTable(): void
    {
        $plan = $this->db->query('EXPLAIN QUERY PLAN SELECT ' . LibraryAddedDates::FILE_SQL . ' FROM media_files mf WHERE mf.id = 1');
        self::assertNotFalse($plan);
        $steps = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $detail = RowCast::string($row['detail'] ?? '');
            if (str_starts_with($detail, 'SEARCH') || str_starts_with($detail, 'SCAN')) {
                $steps[] = $detail;
            }
        }

        self::assertSame([
            'SEARCH mf USING INTEGER PRIMARY KEY (rowid=?)',
            'SEARCH mfsad USING INTEGER PRIMARY KEY (rowid=?)',
            'SEARCH mffm USING INTEGER PRIMARY KEY (rowid=?)',
        ], $steps);
    }

    /**
     * The kept date of every file is the one the walk through its versions gives, after every kind of
     * write the triggers follow: a file added to a line, ended for a newer version or any other way,
     * found again, given another modified time, moved to another line or to none, and removed.
     */
    public function testTheKeptDateIsTheDateTheWalkThroughEachFilesVersionsGives(): void
    {
        mt_srand(808);
        $succeeded = \App\Core\Database\Schema\CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS;
        $other = [DeleteReason::TRASHED, 'missing', null];
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES
            (2, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'), (3, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $ids = [];
        $next = 10;
        for ($write = 0; $write < 600; ++$write) {
            $id = $ids === [] ? 0 : $ids[mt_rand(0, count($ids) - 1)];
            $mtime = mt_rand(0, 9) === 0 ? 0 : self::FIRST_ADDED + mt_rand(-400, 400) * 86400;
            $kind = $ids === [] ? 0 : mt_rand(0, 7);
            if ($kind <= 1) {
                $item = mt_rand(0, 6) === 0 ? 'NULL' : (string) mt_rand(1, 3);
                // A file that names an id below the last one lands between the rows of its line.
                $newId = ($kind === 1 && $next > 12 ? $this->freeIdBelow($next) : null) ?? $next++;
                $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                    VALUES ({$newId}, {$item}, '/x/{$newId}.mkv', '{$newId}.mkv', 'mkv', 5, {$mtime}, '" . self::NOW . "')");
                $ids[] = $newId;
            } elseif ($kind === 2) {
                $reason = $succeeded[mt_rand(0, count($succeeded) - 1)];
                $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = '{$reason}' WHERE id = {$id}");
            } elseif ($kind === 3) {
                $reason = $other[mt_rand(0, count($other) - 1)];
                $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = " . ($reason === null ? 'NULL' : "'{$reason}'") . " WHERE id = {$id}");
            } elseif ($kind === 4) {
                $this->exec("UPDATE media_files SET deleted_at = NULL WHERE id = {$id}");
            } elseif ($kind === 5) {
                $this->exec("UPDATE media_files SET file_mtime = {$mtime} WHERE id = {$id}");
            } elseif ($kind === 6) {
                $item = mt_rand(0, 4) === 0 ? 'NULL' : (string) mt_rand(1, 3);
                $this->exec("UPDATE media_files SET media_item_id = {$item} WHERE id = {$id}");
            } else {
                $this->exec("DELETE FROM media_files WHERE id = {$id}");
                $ids = array_values(array_diff($ids, [$id]));
            }

            $differ = $this->db->query('SELECT mf.id, ' . LibraryAddedDates::FILE_SQL . ' AS kept, ' . self::WALK_SQL . ' AS walked
                FROM media_files mf WHERE ' . LibraryAddedDates::FILE_SQL . ' IS NOT ' . self::WALK_SQL);
            self::assertNotFalse($differ);
            $row = $differ->fetchArray(SQLITE3_ASSOC);
            self::assertFalse($row, 'After write ' . $write . ', file ' . json_encode($row) . ' is dated otherwise than its versions date it.');
            self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_file_first_mtimes WHERE media_file_id NOT IN (SELECT id FROM media_files)')), 'After write ' . $write . ', a kept date names no file.');
        }
        self::assertGreaterThan(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_file_first_mtimes')), 'Some file is dated by an earlier version.');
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

    /** An id below `$next` that no row holds, so a new row lands between the rows of a line, or null when the one tried is held. */
    private function freeIdBelow(int $next): ?int
    {
        $id = mt_rand(10, $next - 1);

        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = ' . $id)) === 0 ? $id : null;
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
