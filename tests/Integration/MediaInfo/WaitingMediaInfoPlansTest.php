<?php

declare(strict_types=1);

namespace Tests\Integration\MediaInfo;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Web\Query\WaitingMediaInfo;
use App\Web\Repositories\WaitingMediaInfoRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Web/Repositories/WaitingMediaInfoRepository.php
 *
 * 762 2 WAITING-VALUES: how many files wait, which a filter asks on every page, and the stamp
 * MediaInfoDerivationDuty reads its next files by are found through their own indexes on a large
 * library's statistics, so a filter costs a look at an index while files wait and nothing more once
 * none waits. `idx_mediainfo_general_tracks_derivation` holds the stamp and
 * `idx_mediainfo_general_tracks_waits_for_read` the files whose bitrate waits for the program that
 * wrote their statistics tags.
 */
final class WaitingMediaInfoPlansTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('waiting-mediainfo-plans');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        LiveLibraryStatistics::installOn($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheCountOfFilesThatWaitReadsTheIndexOfTheStampOrOfTheMark(): void
    {
        $repository = new WaitingMediaInfoRepository($this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $lengths = $this->plansOfWhatRuns(static fn(): bool => $repository->countWaiting(['general.duration'])->isSuccess());
        $bitrates = $this->plansOfWhatRuns(static fn(): bool => $repository->countWaiting(['video.bit_rate'])->isSuccess());

        self::assertStringContainsString('idx_mediainfo_general_tracks_derivation (derivation_version<?)', implode("\n", $lengths));
        self::assertStringContainsString('idx_mediainfo_general_tracks_waits_for_read', implode("\n", $bitrates));
        self::assertStringNotContainsString('SCAN _wait', implode("\n", [...$lengths, ...$bitrates]));
    }

    /** A sort by a value that may wait asks only whether any file waits, from the same two indexes. */
    public function testWhetherAnyFileWaitsReadsTheIndexOfTheStampOrOfTheMark(): void
    {
        $repository = new WaitingMediaInfoRepository($this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $plans = $this->plansOfWhatRuns(static fn(): bool => $repository->anyWaits(['general.duration', 'video.bit_rate'])->isSuccess());

        self::assertStringContainsString('idx_mediainfo_general_tracks_derivation (derivation_version<?)', implode("\n", $plans));
        self::assertStringContainsString('idx_mediainfo_general_tracks_waits_for_read', implode("\n", $plans));
        // The index of the mark holds only the files that wait, so its scan stops at the first one.
        self::assertDoesNotMatchRegularExpression('/SCAN mediainfo_general_tracks(?! USING COVERING INDEX idx_mediainfo_general_tracks_waits_for_read)/', implode("\n", $plans));
    }

    public function testAFilterAsksOnceWhetherAnyFileWaitsAndSeeksAFilesRowOnlyThen(): void
    {
        $plan = $this->explain('SELECT mf.id FROM media_files mf WHERE mf.deleted_at IS NULL AND ' . WaitingMediaInfo::leaveOutSql('general', 'duration'));

        self::assertStringContainsString('SCALAR SUBQUERY', $plan);
        self::assertStringContainsString('idx_mediainfo_general_tracks_derivation (derivation_version<?)', $plan);
        self::assertStringContainsString('idx_mediainfo_general_tracks_media_file_id (media_file_id=?)', $plan);
    }

    /**
     * The duty asks whether any file waits from the index of the stamp, and reads the next files in
     * the order of their ids, because right after an update every file waits, and the index of the
     * stamp would sort all of them for each batch.
     */
    public function testTheDutyAsksTheStampAndReadsItsNextFilesInTheOrderOfTheirIds(): void
    {
        $repository = new MediaInfoRepository($this->main, self::createStub(LoggerInterface::class), new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), new SqliteRunnerFactory(), self::createStub(ScanExclusionPolicyFactory::class));

        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, '/films/7.mkv', '7.mkv', 'mkv', 1, 1, 'now')"));
        self::assertTrue($this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, derivation_version) VALUES (7, 1, 1, 0)'));

        $plans = $this->plansOfWhatRuns(static fn(): bool => $repository->filesWaitingForDerivation(500, 1_000)->isSuccess());

        $plan = implode("\n", $plans);
        self::assertStringContainsString('USING COVERING INDEX idx_mediainfo_general_tracks_derivation (derivation_version<?)', $plan, 'whether any file waits');
        self::assertStringContainsString('USING INDEX idx_mediainfo_general_tracks_media_file_id (media_file_id>? AND media_file_id<?)', $plan, 'the files, newest first');
        self::assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    /**
     * @param callable(): bool $read
     * @return list<string> the plan of every statement `$read` ran
     */
    private function plansOfWhatRuns(callable $read): array
    {
        [$ran, $texts] = $this->db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $this->db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)?(SELECT|WITH)\b/is', $sql) === 1) {
                $plans[] = $this->explain($sql);
            }
        }
        self::assertNotSame([], $plans);

        return $plans;
    }

    private function explain(string $sql): string
    {
        $rows = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $this->db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
