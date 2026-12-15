<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Identity\TitleMergeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The reads a scan's merge step runs look for each removed file's moved copy with one seek of
 * `idx_media_files_edge_live` on its edge hash and size, on the statistics a library has after
 * its first scan, when no source has named any of its titles yet.
 *
 * Such a library holds no TheTVDB, TMDB, or MusicBrainz id, which once made the planner rate the
 * id indexes useless and read every title of a kind once per title, so a first scan of 82,000
 * titles spent 6 minutes in the read that paired moved titles. The merge step that replaced that
 * read runs on every scan, so each of its statements is planned here over a migrated database
 * analyzed as a first scan leaves it, and a plan that reads every file or every title, or builds
 * an index of its own, fails.
 */
final class TitleMergeSeekTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string NOW = '2026-12-14 10:00:00';
    private const string HOUR_AGO = '2026-12-14 09:00:00';

    /** Titles of a first scan, none of which a source has named. */
    private const int TITLES = 3000;

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testEachRemovedFilesCopyIsFoundByOneIndexSeek(): void
    {
        $this->bootTheApp('title-merge-seek');
        $removed = $this->freshLibrary();
        $emptied = RowCast::int($this->appDb()->querySingle("SELECT mi.media_title_id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mf.id = {$removed[0]}"));
        $repository = $this->service(TitleMergeRepository::class);

        $plans = [
            'the titles that emptied' => $this->plansOfWhatRuns(static fn(): bool => $repository->findEmptiedSince('2026-12-07 00:00:00')->isSuccess()),
            'the last files and their copies' => $this->plansOfWhatRuns(static fn(): bool => $repository->findLastFiles($emptied)->isSuccess()),
            'the files relabeled as moved' => $this->plansOfWhatRuns(static fn(): bool => $repository->relabelMovedCopies($removed)->isSuccess()),
            'the task states copied to the copies' => $this->plansOfWhatRuns(static fn(): bool => $repository->copyTaskStates($removed, $emptied + 1)->isSuccess()),
            'the rows a merge made' => $this->plansOfWhatRuns(static fn(): bool => $repository->identityMadeAfter($emptied + 1, ['media_items' => 0, 'media_entries' => 0, 'media_volumes' => 0])->isSuccess()),
            'the empty rows a split takes back' => $this->plansOfWhatRuns(static fn(): bool => $repository->deleteMadeIdentity($emptied + 1, ['media_items' => [1], 'media_entries' => [1], 'media_volumes' => [1]])->isSuccess()),
            'the files a split gives back' => $this->plansOfWhatRuns(static fn(): bool => $repository->moveFilesBack($removed, $emptied, $emptied + 1)->isSuccess()),
        ];

        foreach ($plans as $read => $plan) {
            self::assertStringNotContainsString('AUTOMATIC', $plan, "$read: an index built during the read means a table is read whole.");
            self::assertDoesNotMatchRegularExpression('/\bSCAN (media_files|media_items|media_titles|media_entries|media_volumes|media_entry_items|mf|mi|me|mv|t|c|ci|live|li|old|x)\b(?! USING)/', $plan, "$read reads a whole table:\n$plan");
        }
        foreach (['the last files and their copies' => 'c', 'the files relabeled as moved' => 'c', 'the task states copied to the copies' => 'live'] as $read => $alias) {
            self::assertStringContainsString("SEARCH $alias USING INDEX idx_media_files_edge_live (edge_hash=? AND file_size=?)", $plans[$read], "$read:\n{$plans[$read]}");
        }
        self::assertStringContainsString('idx_media_files_deleted_at', $plans['the titles that emptied']);
    }

    /**
     * Fills the library a first scan leaves: one series per title with one episode and one live
     * file of its own content, and no id, then a title whose two files were copied an hour ago to
     * the next title and then removed, analyzed as the scan's statistics refresh does.
     *
     * @return list<int> The removed files.
     */
    private function freshLibrary(): array
    {
        $db = $this->appDb();
        self::assertTrue($db->exec('BEGIN'));
        for ($title = 1; $title <= self::TITLES; $title++) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($title, 'T$title', '/m/T$title', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ($title, $title, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->file($title, "/m/T$title/e1.mkv", 'live-' . $title, null);
        }
        $old = self::TITLES + 1;
        $copy = self::TITLES + 2;
        $removed = [];
        foreach ([$old, $copy] as $title) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($title, 'Moved', '/m/X$title/Moved', 'series', '" . self::HOUR_AGO . "', '" . self::NOW . "')");
            foreach ([1, 2] as $part) {
                $this->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ($title, $part, '" . self::NOW . "', '" . self::NOW . "')");
                $file = $this->file((int) $db->lastInsertRowID(), "/m/X$title/Moved/e$part.mkv", 'moved-' . $part, $title === $old ? self::NOW : null);
                if ($title === $old) {
                    $removed[] = $file;
                }
            }
        }
        self::assertTrue($db->exec('COMMIT'));
        self::assertTrue($db->exec('ANALYZE main'));
        self::assertSame(0, RowCast::int($db->querySingle('SELECT COUNT(*) FROM media_titles WHERE tvdb_id IS NOT NULL OR tmdb_id IS NOT NULL OR musicbrainz_release_group_id IS NOT NULL')), 'No source has named a title yet.');

        return $removed;
    }

    private function file(int $itemId, string $path, string $content, ?string $removedAt): int
    {
        $db = $this->appDb();
        $statement = $db->prepare(
            'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :path, :name, :ext, :size, :hash, 1, :found, :removed, :reason)',
        );
        self::assertNotFalse($statement, $db->lastErrorMsg());
        $statement->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':ext', 'mkv', SQLITE3_TEXT);
        $statement->bindValue(':size', 1000 + strlen($content), SQLITE3_INTEGER);
        $statement->bindValue(':hash', md5($content, true), SQLITE3_BLOB);
        $statement->bindValue(':found', $removedAt === null ? self::HOUR_AGO : '2026-11-01 10:00:00', SQLITE3_TEXT);
        $statement->bindValue(':removed', $removedAt, $removedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':reason', $removedAt === null ? null : 'missing', $removedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg());

        return (int) $db->lastInsertRowID();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->appDb()->exec($sql), $this->appDb()->lastErrorMsg() . ' in ' . $sql);
    }

    private function plansOfWhatRuns(callable $read): string
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH|UPDATE|DELETE|INSERT)\b/i', $sql) === 1) {
                $plans[] = $sql . "\n  => " . $this->explain($db, $sql);
            }
        }

        return implode("\n", $plans);
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
