<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileClass;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A file that moved, or came back to a path whose row a scan marked missing, keeps its row only
 * when the scan can read that row. When the database does not answer the read that would find
 * the row, the scan leaves the file `Unanswered`, so the next scan asks again, rather than
 * register the file as new and leave its history on a row that no file holds.
 *
 * Each read is made to fail on its own: a table is renamed and a view of the same name takes
 * its place, whose one column overflows for the rows the read must see, which is how a damaged
 * page answers. Every other read of the scan still answers.
 */
final class UnansweredSignatureReadsTest extends ControllerDatabaseTest
{
    private const string CONTENT = 'the bytes of an episode that moved to another folder';

    public function testAMovedFileIsMovedWhenItsSourceRowIsRead(): void
    {
        $moved = $this->movedFile();

        self::assertSame(FileClass::Moved, $this->classify($moved)->class);
    }

    public function testAMovedFileWhoseSourceReadFailsIsLeftUnanswered(): void
    {
        $moved = $this->movedFile();
        $this->overflow('media_titles', 'title_path', 'id = 1');

        $classification = $this->classify($moved);

        self::assertSame([FileClass::Unanswered, null], [$classification->class, $classification->matchedLive]);
        self::assertStringContainsString('overflow', (string) $classification->reason);
    }

    public function testAReturnedFileIsRestoredWhenItsDeletedRowIsRead(): void
    {
        $returned = $this->returnedFile();

        self::assertSame(FileClass::Restored, $this->classify($returned)->class);
    }

    public function testAReturnedFileWhoseDeletedRowReadFailsIsLeftUnanswered(): void
    {
        $returned = $this->returnedFile();
        $this->overflow('media_files', 'deleted_reason', 'deleted_at IS NOT NULL');

        $classification = $this->classify($returned);

        self::assertSame(FileClass::Unanswered, $classification->class);
        // The rows of replaced files are read first, and the view the test reads through has no index.
        self::assertStringContainsString('prepare failed', (string) $classification->reason);
    }

    /**
     * The read of whether a task replaced the file with another one decides whether the row comes
     * back, so a read that fails restores nothing, where a restore would bring back a file a task
     * replaced on purpose.
     */
    public function testARestoreWhoseHistoryReadFailsRestoresNothing(): void
    {
        $returned = $this->returnedFile();
        $this->overflow('media_file_events', 'new_media_file_id', 'media_file_id = 90');

        $restore = $this->service(MediaFileLifecycleRepository::class)->tryRestoreDeletedFile($returned, (int) filesize($returned), (int) filemtime($returned), $this->edgeHashOf($returned));

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = 90 AND deleted_at IS NULL'), 'A history read that failed restored the row.');
        self::assertTrue($restore->isFailure());
    }

    public function testARestoreAnswersTheRestoredRowAndNoRowWhenNoneMatches(): void
    {
        $returned = $this->returnedFile();
        $lifecycle = $this->service(MediaFileLifecycleRepository::class);

        $none = $lifecycle->tryRestoreDeletedFile($returned, 1, 1, 'another hash');
        $restored = $lifecycle->tryRestoreDeletedFile($returned, (int) filesize($returned), (int) filemtime($returned), $this->edgeHashOf($returned));

        self::assertSame([true, null], [$none->isSuccess(), $none->getValue()]);
        self::assertSame([true, 90], [$restored->isSuccess(), $restored->getValue()]);
    }

    /** A file whose live row names a path it no longer sits at, with its bytes now at another path. */
    private function movedFile(): string
    {
        $moved = $this->libraryPath . '/Example/Season 01/episode-moved.mkv';
        mkdir(dirname($moved));
        file_put_contents($moved, self::CONTENT);
        $this->seedFile(90, 1, $this->libraryPath . '/Example/episode-before.mkv');
        $this->setSignature(90, $moved, null);

        return $moved;
    }

    /** A file back at the path of a row a scan marked missing, unchanged. */
    private function returnedFile(): string
    {
        $returned = $this->libraryPath . '/Example/episode-back.mkv';
        file_put_contents($returned, self::CONTENT);
        touch($returned, 1_700_000_000);
        clearstatcache();
        $this->seedFile(90, 1, $returned);
        $this->setSignature(90, $returned, "'2026-11-24 09:00:00'");
        $recorded = $this->service(MediaFileEventRepository::class)->record(90, 90, null, 'upload-files', MediaFileEventRepository::KIND_ADDED);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());

        return $returned;
    }

    private function setSignature(int $id, string $file, ?string $deletedAt): void
    {
        $stmt = $this->db->prepare('UPDATE media_files SET library_id = 1, file_size = :size, file_mtime = :mtime, edge_hash = :hash,
                                           deleted_at = ' . ($deletedAt ?? 'NULL') . ', deleted_reason = ' . ($deletedAt === null ? 'NULL' : "'missing'") . ' WHERE id = :id');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':size', (int) filesize($file), SQLITE3_INTEGER);
        $stmt->bindValue(':mtime', (int) filemtime($file), SQLITE3_INTEGER);
        $stmt->bindValue(':hash', $this->edgeHashOf($file), SQLITE3_BLOB);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        self::assertNotFalse($stmt->execute());
    }

    private function edgeHashOf(string $file): string
    {
        $hash = $this->service(EdgeHashProcessor::class)->calculate($file);
        self::assertTrue($hash->isSuccess(), $hash->getMessage());

        return (string) $hash->getValue();
    }

    private function classify(string $file): \App\Library\Scanner\FileClassification
    {
        return $this->service(FileChangeClassifier::class)->classify($file);
    }

    /**
     * Puts a view in the table's place whose `$column` overflows on the rows `$where` names, so
     * a read that takes that column from those rows fails and every other read answers.
     */
    private function overflow(string $table, string $column, string $where): void
    {
        $columns = [];
        $info = $this->db->query('PRAGMA table_info(' . $table . ')');
        self::assertNotFalse($info);
        while (($row = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $columns[] = $name === $column
                ? 'CASE WHEN ' . $where . ' THEN abs(-9223372036854775808) ELSE "' . $name . '" END AS "' . $name . '"'
                : '"' . $name . '"';
        }
        self::assertTrue($this->db->exec('ALTER TABLE ' . $table . ' RENAME TO unreadable_' . $table));
        self::assertTrue($this->db->exec('CREATE VIEW ' . $table . ' AS SELECT ' . implode(', ', $columns) . ' FROM unreadable_' . $table));
    }
}
