<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedRenameNote;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Health\RenamedFileRecordsHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\OwedFileRecordsFactory;

/** The Status rows for renamed files whose details wait for Sonarr, Radarr, or Lidarr. */
final class RenamedFileRecordsHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private OwedFileRecordsFactory $owed;

    #[\Override]
    protected function setUp(): void
    {
        $this->owed = new OwedFileRecordsFactory();
    }

    public function testATitleWhoseFilesWaitIsNamedWithTheReasonAndWhatToDo(): void
    {
        $this->write('/tv/28 Days Haunted (2022)', ['E01', 'E02']);
        self::assertSame([], $this->issues(), 'the run that wrote them may still be at work');
        $this->wait();

        $issues = $this->issues();

        self::assertCount(1, $issues);
        self::assertSame([HealthSeverity::Warning, 'Lab Sonarr does not have the details of renamed files yet', false], [$issues[0]->severity, $issues[0]->title, $issues[0]->dismissable]);
        self::assertSame(
            'Tabularr renamed 2 files of 28 Days Haunted (2022) and has not given their quality, languages, and release group back to Lab Sonarr yet, because Lab Sonarr did not answer. Check that Lab Sonarr is running and that Tabularr can reach it. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            $issues[0]->message,
        );
    }

    public function testThePageNamesSomeTitlesAndCountsTheRest(): void
    {
        $limit = SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT;
        for ($number = 0; $number < $limit + 2; $number++) {
            $this->write('/tv/Show ' . $number, ['E01']);
        }
        $this->wait();

        $issues = $this->issues();

        self::assertCount($limit + 1, $issues);
        self::assertSame('The renamed files of 2 more titles wait for their details too.', $issues[$limit]->message);
        self::assertCount($limit + 1, array_unique(array_map(static fn(HealthIssue $issue): string => $issue->key, $issues)));
    }

    public function testAReadThatFailsSaysTheFilesWereNotChecked(): void
    {
        self::assertTrue($this->owed->db->exec('DROP TABLE scan_owed_work_items'));

        self::assertNotChecked($this->issues(), RenamedFileRecordsHealthCheck::KEY);
    }

    /** @return list<HealthIssue> */
    private function issues(): array
    {
        $records = self::createStub(KeptFileRecords::class);
        $records->method('managerOf')->willReturn('Lab Sonarr');

        return (new RenamedFileRecordsHealthCheck($this->owed->repository, $records, new ResultHandler(new SpyLogger())))->issues();
    }

    /** @param list<string> $names */
    private function write(string $title, array $names): void
    {
        self::assertTrue($this->owed->repository->write(array_map(static fn(string $name): OwedFileRecord => new OwedFileRecord(
            0,
            $title,
            $title . '/' . $name . '.mkv',
            $title . '/New ' . $name . '.mkv',
            RenamedFilePlace::Held,
            1,
            7,
            ['size' => 1, 'mtime' => 1, 'inode' => 1],
            new ManagedFileRecord(5, [1], new FileRecordDetails()),
            writer: ProcessIdentity::none(),
        ), $names))->isSuccess());
    }

    private function wait(): void
    {
        foreach ($this->owed->repository->all()->getValue() as $row) {
            self::assertTrue($this->owed->repository->rows->waits($row->id, new OwedRenameNote(), 'Lab Sonarr did not answer', 100)->isSuccess());
        }
    }
}
