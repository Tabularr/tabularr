<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Query\WaitingMediaInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Web/Query/WaitingMediaInfo.php
 *
 * 762 2 WAITING-VALUES and 3 BITRATE-WAITING-FOR-ITS-WRITER: a field whose value a rule of
 * MediaInfoDerivation works out waits while the file stamps an older version, and the Bitrate column
 * also while the file waits for the program that wrote its statistics tags. A filter rule on such a
 * field holds for a waiting file neither as asked nor negated, its count counts the files that wait,
 * and the filter's line names the fields by their column labels.
 */
final class WaitingMediaInfoTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('waiting-mediainfo');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, array{version: int, read: bool}|null}> */
    public static function fields(): iterable
    {
        yield 'a length' => ['general', 'duration', ['version' => 1, 'read' => false]];
        yield 'the bitrate figure' => ['video', 'bit_rate', ['version' => 1, 'read' => true]];
        yield 'a language reads its code' => ['audio', 'language', ['version' => 1, 'read' => false]];
        yield 'a frame count' => ['video', 'frame_count', ['version' => 1, 'read' => false]];
        yield 'the container, which no rule works out' => ['general', 'format', null];
        yield 'a track count, which a read fills in' => ['general', 'video_count', null];
        yield 'a field of no MediaInfo table' => ['file', 'file_size', null];
        yield 'a song\'s album, which its tags give' => ['music', 'album', ['version' => 5, 'read' => false]];
        yield 'a song\'s track number' => ['music', 'track_position', ['version' => 5, 'read' => false]];
    }

    /** @param array{version: int, read: bool}|null $expected */
    #[DataProvider('fields')]
    public function testAFieldWaitsForTheVersionThatLastChangedItsColumn(string $group, string $field, ?array $expected): void
    {
        self::assertSame($expected, WaitingMediaInfo::of($group, $field));
    }

    public function testAWaitingFileMatchesNeitherARuleNorItsNegation(): void
    {
        $this->file(1, 720.0, 1);
        $this->file(2, 120.0, 1);
        $this->file(3, 720.0, 0);
        $leaveOut = WaitingMediaInfo::leaveOutSql('general', 'duration');
        self::assertNotNull($leaveOut);

        self::assertSame([1], $this->ids('g.duration > 600 AND ' . $leaveOut));
        self::assertSame([2], $this->ids('NOT (g.duration > 600) AND ' . $leaveOut));
        self::assertSame([1, 2, 3], $this->ids('g.format = \'Matroska\' AND ' . (WaitingMediaInfo::leaveOutSql('general', 'format') ?? '1')), 'A rule on the container leaves no file out.');
        self::assertSame(1, $this->db->querySingle(WaitingMediaInfo::countSql(['general.duration']) ?? ''));

        $this->db->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION);
        self::assertSame([1, 3], $this->ids('g.duration > 600 AND ' . $leaveOut), 'Once no file waits, the rule reads every stored value.');
        self::assertSame(0, $this->db->querySingle(WaitingMediaInfo::countSql(['general.duration']) ?? ''));
    }

    public function testAFileThatWaitsForTheWriterOfItsTagsWaitsOnlyForTheBitrate(): void
    {
        $this->file(1, 720.0, 1);
        $this->file(2, 720.0, 1, waitsForRead: true);

        self::assertSame([1], $this->ids('1 AND ' . (WaitingMediaInfo::leaveOutSql('video', 'bit_rate') ?? '1')));
        self::assertSame([1, 2], $this->ids('1 AND ' . (WaitingMediaInfo::leaveOutSql('general', 'duration') ?? '1')));
        self::assertSame(1, $this->db->querySingle(WaitingMediaInfo::countSql(['video.bit_rate']) ?? ''));
        self::assertSame('((g.derivation_version < 1 OR g.waits_for_read = 1))', WaitingMediaInfo::anyRowWaitsSql('g', ['general.format', 'video.bit_rate']));
        self::assertNull(WaitingMediaInfo::anyRowWaitsSql('g', ['general.format']));
    }

    /**
     * The set of the general rows that meet a rule, which a Folder view's count and a deep Flat page
     * read as the rule's answer, lists no file whose value of the rule's field waits.
     */
    public function testTheSetOfARuleOnTheGeneralRowListsNoFileThatWaits(): void
    {
        $this->file(1, 720.0, 1);
        $this->file(2, 120.0, 1);
        $this->file(3, 720.0, 0);
        $set = FilterSetSourceBuilder::filterSetSourceForRule('set', ['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['600'], 'enabled' => true], false, leaveOutWaiting: true);
        self::assertNotNull($set);

        self::assertSame([1], $this->ids('mf.id IN (' . self::bound($set->keySelectSql, $set->bindings) . ')'));
        $this->db->exec('UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION);
        self::assertSame([1, 3], $this->ids('mf.id IN (' . self::bound($set->keySelectSql, $set->bindings) . ')'), 'Once no file waits, the set lists every stored value.');
    }

    /**
     * Each test of a waiting value that reads the general rows again is one the journal of changed
     * files reads as covered, so a Folder view or a Flat view order that holds it stays kept. A change
     * to the text of a test fails here rather than leave every such view counted in full again.
     */
    public function testTheJournalReadsEveryTestOfAWaitingValueAsCovered(): void
    {
        $tests = [
            WaitingMediaInfo::leaveOutSql('general', 'duration'),
            WaitingMediaInfo::leaveOutSql('video', 'bit_rate'),
            WaitingMediaInfo::waitsSql('general', 'overall_bit_rate'),
            WaitingMediaInfo::waitsSql('video', 'bit_rate'),
            WaitingMediaInfo::generalRowLeaveOutSql('_fs', 'duration'),
        ];
        foreach ($tests as $test) {
            self::assertNotNull($test);
            $left = preg_replace(WaitingMediaInfo::JOURNAL_COVERED_TESTS, '', $test);
            self::assertIsString($left);
            self::assertStringNotContainsString('mediainfo_general_tracks', $left, $test);
        }
    }

    public function testTheFiltersLineNamesTheFieldsByTheirColumnLabels(): void
    {
        self::assertSame(
            'Tabularr is working out the Duration of 1 file again, so the filter leaves it out, because the value may change.',
            WaitingMediaInfo::filterNotice(1, ['general.duration']),
        );
        self::assertSame(
            'Tabularr is working out the Duration or Bit Rate of 50,199 files again, so the filter leaves them out, because the value may change.',
            WaitingMediaInfo::filterNotice(50_199, ['general.duration', 'video.bit_rate']),
        );
    }

    private function file(int $id, float $length, int $version, bool $waitsForRead = false): void
    {
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/films/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 1, 'now')"));
        self::assertTrue($this->db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration, derivation_version, waits_for_read) VALUES ({$id}, 1, 1, 'Matroska', {$length}, {$version}, " . ($waitsForRead ? 1 : 0) . ')'));
    }

    /**
     * `$sql` with each of its bindings written in place, which a test of a set's text reads as SQLite does.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    private static function bound(string $sql, array $bindings): string
    {
        foreach ($bindings as $name => [$value]) {
            $sql = preg_replace('/' . preg_quote($name, '/') . '\\b/', is_numeric($value) ? (string) $value : "'" . str_replace("'", "''", RowCast::string($value)) . "'", $sql) ?? $sql;
        }

        return $sql;
    }

    /** @return list<int> the files whose general row passes `$condition`, by id */
    private function ids(string $condition): array
    {
        $ids = [];
        $read = $this->db->query('SELECT mf.id FROM media_files mf JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id WHERE ' . $condition . ' ORDER BY mf.id');
        self::assertNotFalse($read, $this->db->lastErrorMsg());
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0]);
        }

        return $ids;
    }
}
