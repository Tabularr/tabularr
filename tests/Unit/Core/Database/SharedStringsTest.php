<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * {@see SharedStrings} stores a string once per kind, never matches a string by its hash
 * alone, and sweeps only the strings no reference column of their kind holds.
 */
final class SharedStringsTest extends LibraryMutationDatabaseTest
{
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = $this->factory->createStatementRunner($this->db, $this->logger);
    }

    public function testTheSameTextOfOneKindIsStoredOnce(): void
    {
        $first = $this->intern(SharedStrings::KIND_OVERVIEW, 'A story.');
        $second = $this->intern(SharedStrings::KIND_OVERVIEW, 'A story.');
        $other = $this->intern(SharedStrings::KIND_OVERVIEW, 'Another story.');

        self::assertSame($first, $second);
        self::assertNotSame($first, $other);
        self::assertSame(2, $this->stringCount());
    }

    public function testEachKindKeepsItsOwnRow(): void
    {
        self::assertNotSame(
            $this->intern(SharedStrings::KIND_OVERVIEW, 'crf=18'),
            $this->intern(SharedStrings::KIND_ENCODER_SETTINGS, 'crf=18'),
        );
        self::assertSame(2, $this->stringCount());
    }

    public function testNullAndEmptyTextHaveNoId(): void
    {
        self::assertNull(SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, null)->getValue());
        self::assertNull(SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, '')->getValue());
        self::assertSame(0, $this->stringCount());
    }

    /** A filter asks whether an overview is empty of its reference, so the strings are never read. */
    public function testTheReferenceOfAValueExpressionIsItsColumn(): void
    {
        self::assertSame('me."summary_id"', SharedStrings::referenceOf(SharedStrings::valueSql('me."summary_id"')));
        self::assertSame('mtd.summary_id', SharedStrings::referenceOf(SharedStrings::valueSql('mtd.summary_id')));
        self::assertNull(SharedStrings::referenceOf('mtd.summary'));
        self::assertNull(SharedStrings::referenceOf(SharedStrings::valueSql('(SELECT 1)')));
    }

    /** A row that shares the hash but not the text is another string, and is never returned for it. */
    public function testAHashCollisionIsResolvedByTheText(): void
    {
        $this->exec('INSERT INTO shared_strings (id, kind, hash, value) VALUES (50, ' . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash('A story.') . ", 'A different story.')");

        $id = $this->intern(SharedStrings::KIND_OVERVIEW, 'A story.');

        self::assertNotSame(50, $id);
        self::assertSame('A story.', $this->db->querySingle('SELECT value FROM shared_strings WHERE id = ' . $id));
        self::assertSame($id, $this->intern(SharedStrings::KIND_OVERVIEW, 'A story.'));
    }

    public function testTheSweepDeletesOnlyStringsNoReferenceOfTheirKindHolds(): void
    {
        $this->exec('PRAGMA foreign_keys = OFF');
        $kept = $this->intern(SharedStrings::KIND_ENCODER_SETTINGS, 'crf=18');
        $dropped = $this->intern(SharedStrings::KIND_ENCODER_SETTINGS, 'crf=22');
        $overview = $this->intern(SharedStrings::KIND_OVERVIEW, 'A story.');
        $orphanOverview = $this->intern(SharedStrings::KIND_OVERVIEW, 'An old story.');
        $this->exec('INSERT INTO mediainfo_video_tracks (id, media_file_id, encoded_library_settings_id) VALUES (1, 1, ' . $kept . ')');
        // A reference of another kind's column holding the same id number keeps nothing.
        $this->exec("INSERT INTO mediaserver_entries (id, media_entry_id, connection_id, service, remote_id, summary_id, created_at, updated_at)
            VALUES (1, 1, 1, 'plex', 'e1', " . $overview . ", '2026-11-14', '2026-11-14'),
                   (2, 2, 1, 'plex', 'e2', " . $dropped . ", '2026-11-14', '2026-11-14')");

        $swept = SharedStrings::sweep($this->runner);

        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(2, $swept->getValue());
        self::assertSame([$kept, $overview], array_map(
            static fn(array $row): int => RowCast::int($row['id'] ?? null),
            $this->rows('SELECT id FROM shared_strings ORDER BY id'),
        ));
        self::assertNotContains($orphanOverview, [$kept, $overview]);
    }

    private function intern(int $kind, string $value): int
    {
        $result = SharedStrings::intern($this->runner, $kind, $value);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return RowCast::int($result->getValue());
    }

    private function stringCount(): int
    {
        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM shared_strings'));
    }
}
