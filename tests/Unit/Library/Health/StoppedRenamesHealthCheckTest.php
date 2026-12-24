<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Health\StoppedRenamesHealthCheck;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\OwedTitleFolderMove;
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\Logging\SpyLogger;

/** The Status rows for files that wait for the file name a stopped task was giving them. */
final class StoppedRenamesHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private OwedNameTradesFactory $trades;
    private OwedSidecarMovesFactory $sidecars;
    private OwedRenameRunsFactory $runs;

    #[\Override]
    protected function setUp(): void
    {
        $this->trades = new OwedNameTradesFactory();
        $this->sidecars = new OwedSidecarMovesFactory($this->trades->db);
        $this->runs = new OwedRenameRunsFactory($this->trades->db);
    }

    public function testAVideoThatWaitsIsNamedWithItsHiddenFolderTheReasonAndWhatToDo(): void
    {
        $hidden = '/m/TV/Show/.0a1b2c3d.trading-names';
        $id = $this->trade(1);
        self::assertSame([], $this->issues(), 'the first attempt comes seconds after the run ended, so nothing is wrong yet');
        self::assertTrue($this->trades->repository->update($id, [new NameTradeAside(0, '/m/TV/Show/E01.mkv', $hidden . '/E01.mkv', '/m/TV/Show/E01.mkv')], [])->isSuccess());
        $this->waits($this->trades->repository->rows, $id, 'the folder /m/TV/Show is not there now');

        $issues = $this->issues();

        self::assertCount(1, $issues);
        self::assertSame([HealthSeverity::Warning, 'A file waits in a hidden folder for its file name', false], [$issues[0]->severity, $issues[0]->title, $issues[0]->dismissable]);
        self::assertSame(
            'A task was stopped in the middle of a rename, and E01.mkv waits in the hidden folder ' . PathNormalizer::forDisplay($hidden)
            . ', because the folder /m/TV/Show is not there now. Connect the disk or the network share, close any program that holds the file open, and check that Tabularr can write to the folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            $issues[0]->message,
        );
        self::assertTrue($this->trades->repository->rows->delete($id)->isSuccess());
        self::assertSame([], $this->issues(), 'the row goes by itself once the file has its name');
    }

    /**
     * A trade that waits with no file in its hidden folder names its files, two by their file names and the rest
     * counted, and says that the trade is not finished, because each file may end with its old or its new file name.
     */
    public function testATradeThatWaitsWithNoFileAsideNamesItsFiles(): void
    {
        $pair = $this->trade(1);
        $this->waits($this->trades->repository->rows, $pair, 'the folder cannot be read now');
        $ring = $this->trades->repository->write(array_map(static fn(int $n): NameTradeMember => new NameTradeMember('/m/TV/Show/R0' . $n . '.mkv', '/m/TV/Show/R0' . ($n % 4 + 1) . '.mkv', true), [1, 2, 3, 4]), new ProcessIdentity(0, ''), 1)->getValue();
        $this->waits($this->trades->repository->rows, $ring, 'the folder cannot be read now');

        $messages = array_map(static fn(HealthIssue $issue): string => $issue->message, $this->issues());

        self::assertContains('A task was stopped while E01.mkv and F01.mkv traded file names, and the trade is not finished yet, because the folder cannot be read now. Connect the disk or the network share, close any program that holds the file open, and check that Tabularr can write to the folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.', $messages);
        self::assertContains('A task was stopped while R01.mkv, R02.mkv, and 2 more files traded file names, and the trade is not finished yet, because the folder cannot be read now. Connect the disk or the network share, close any program that holds the file open, and check that Tabularr can write to the folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.', $messages);
    }

    public function testFilesBesideAVideoThatWaitAreCounted(): void
    {
        $id = $this->sidecars->repository->write('/m/Old.mkv', '/m/New.mkv', [new SidecarMove('/m/Old.en.srt', '/m/New.en.srt'), new SidecarMove('/m/Old.nfo', '/m/New.nfo')], new ProcessIdentity(0, ''), 1)->getValue();
        $this->waits($this->sidecars->repository->rows, $id, 'Tabularr has no permission to rename files in the folder /m.');

        self::assertStringStartsWith(
            'A task was stopped after it renamed Old.mkv to New.mkv, and 2 files beside it in ' . PathNormalizer::forDisplay('/m') . ' still have the old file name, because Tabularr has no permission to rename files in the folder /m. Connect',
            $this->issues()[0]->message,
        );
    }

    /**
     * The files beside a video wait while Sonarr may still rename the video itself, so the row says that the task
     * waited for Sonarr and tells the person to check Sonarr, not the disk.
     */
    public function testFilesBesideAVideoThatWaitForTheMediaManagerSayWhatToCheck(): void
    {
        $id = $this->sidecars->repository->write('/m/Old.mkv', '/m/New.mkv', [new SidecarMove('/m/Old.en.srt', '/m/New.en.srt')], new ProcessIdentity(0, ''), 1)->getValue();
        $this->waits($this->sidecars->repository->rows, $id, 'Lab Sonarr has not finished the rename of the files yet');

        self::assertSame(
            'A task was stopped while it waited for Lab Sonarr to rename Old.mkv to New.mkv, and 1 file beside it in ' . PathNormalizer::forDisplay('/m')
            . ' still has the old file name, because Lab Sonarr has not finished the rename of the files yet. Check that Lab Sonarr is running and that Tabularr can reach it. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            $this->issues()[0]->message,
        );
    }

    /**
     * A stopped run whose renamed files the library still lists by their old file names waits while the library
     * folder is away, and the row says so and tells the person to connect it.
     */
    public function testAStoppedRunWhoseLibraryFolderIsAwaySaysWhatToConnect(): void
    {
        $id = $this->runs->repository->write(5, new ProcessIdentity(0, ''), 1)->getValue();
        self::assertSame([], $this->issues(), 'the first attempt comes seconds after the run ended, so nothing is wrong yet');
        $this->waits($this->runs->repository->rows, $id, 'the folder /m/TV is not there now');

        $issues = $this->issues();

        self::assertCount(1, $issues);
        self::assertSame([HealthSeverity::Warning, 'The library still lists renamed files by their old file names'], [$issues[0]->severity, $issues[0]->title]);
        self::assertSame(
            'A task was stopped after it renamed files, and the library still lists them by their old file names, because the folder /m/TV is not there now. Connect the disk or the network share that holds the library folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            $issues[0]->message,
        );
    }

    /** A title folder Sonarr or Radarr moved for a stopped run waits while the library folder is away, and the row names both folder names. */
    public function testATitleFolderWhoseLibraryFolderIsAwaySaysWhatToConnect(): void
    {
        $id = $this->runs->titleFolderMoves->write('/m/TV/Show', '/m/TV/Show (2020)', new ProcessIdentity(0, ''), 1)->getValue();
        self::assertSame([], $this->issues(), 'the first attempt comes within a minute, so nothing is wrong yet');
        $this->waits($this->runs->titleFolderMoves->rows, $id, 'the folder /m/TV is not there now');

        $issues = $this->issues();

        self::assertCount(1, $issues);
        self::assertSame([HealthSeverity::Warning, 'The library still lists a title by its old folder name'], [$issues[0]->severity, $issues[0]->title]);
        self::assertSame(
            'A task was stopped while the title folder Show was renamed to Show (2020), and the library still lists it by its old folder name, because the folder /m/TV is not there now. Connect the disk or the network share that holds the library folder. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            $issues[0]->message,
        );
    }

    /** A disk is not what is missing while the database is busy or the folder is still on its way, so neither says to connect one. */
    public function testATitleFolderThatWaitsForAnotherReasonSaysNothingOfADisk(): void
    {
        $id = $this->runs->titleFolderMoves->write('/m/TV/Show', '/m/TV/Show (2020)', new ProcessIdentity(0, ''), 1)->getValue();
        $lead = 'A task was stopped while the title folder Show was renamed to Show (2020), and the library still lists it by its old folder name, because ';
        foreach ([
            OwedTitleFolderMove::WHY_DATABASE   => 'the database did not answer. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
            OwedTitleFolderMove::WHY_BOTH_THERE => 'both the old folder and the new one are there. If Sonarr or Radarr no longer moves the files of this title, run a library scan. Tabularr tries again by itself, at most 15 minutes after the last attempt.',
        ] as $why => $rest) {
            $this->waits($this->runs->titleFolderMoves->rows, $id, $why);
            self::assertSame([$lead . $rest], array_map(static fn(HealthIssue $issue): string => $issue->message, $this->issues()));
        }
    }

    public function testThePageNamesSomeAndCountsTheRest(): void
    {
        $limit = SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT;
        for ($number = 0; $number < $limit + 2; $number++) {
            $this->waits($this->trades->repository->rows, $this->trade($number), 'the folder cannot be read now');
        }

        $issues = $this->issues();

        self::assertCount($limit + 1, $issues);
        self::assertSame('Tabularr could not finish 2 more renames that stopped tasks left either.', $issues[$limit]->message);
        self::assertCount($limit + 1, array_unique(array_map(static fn(HealthIssue $issue): string => $issue->key, $issues)));
    }

    public function testAReadThatFailsSaysTheFilesWereNotChecked(): void
    {
        self::assertTrue($this->trades->db->exec('DROP TABLE scan_owed_work_items'));

        self::assertNotChecked($this->issues(), StoppedRenamesHealthCheck::KEY);
    }

    /** @return list<HealthIssue> */
    private function issues(): array
    {
        return (new StoppedRenamesHealthCheck($this->trades->repository, $this->sidecars->repository, $this->runs->repository, $this->runs->titleFolderMoves, new ResultHandler(new SpyLogger())))->issues();
    }

    private function trade(int $number): int
    {
        $members = [new NameTradeMember('/m/TV/Show/E0' . $number . '.mkv', '/m/TV/Show/F0' . $number . '.mkv', true), new NameTradeMember('/m/TV/Show/F0' . $number . '.mkv', '/m/TV/Show/E0' . $number . '.mkv', true)];

        return $this->trades->repository->write($members, new ProcessIdentity(0, ''), 1)->getValue();
    }

    private function waits(\App\Library\Rename\OwedRenameRows $rows, int $id, string $why): void
    {
        self::assertTrue($rows->waits($id, new \App\Library\Rename\OwedRenameNote(), $why, 100)->isSuccess());
    }
}
