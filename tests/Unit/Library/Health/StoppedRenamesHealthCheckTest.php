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
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\Logging\SpyLogger;

/** The Status rows for files that wait for the file name a stopped task was giving them. */
final class StoppedRenamesHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private OwedNameTradesFactory $trades;
    private OwedSidecarMovesFactory $sidecars;

    #[\Override]
    protected function setUp(): void
    {
        $this->trades = new OwedNameTradesFactory();
        $this->sidecars = new OwedSidecarMovesFactory();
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

    public function testThePageNamesSomeAndCountsTheRest(): void
    {
        $limit = SettingsRegistry::STOPPED_RENAME_HEALTH_LIMIT;
        for ($number = 0; $number < $limit + 2; $number++) {
            $this->waits($this->trades->repository->rows, $this->trade($number), 'the folder cannot be read now');
        }

        $issues = $this->issues();

        self::assertCount($limit + 1, $issues);
        self::assertSame('Tabularr could not finish the names that 2 more renames of stopped tasks left either.', $issues[$limit]->message);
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
        return (new StoppedRenamesHealthCheck($this->trades->repository, $this->sidecars->repository, new ResultHandler(new SpyLogger())))->issues();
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
