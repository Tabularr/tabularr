<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Config\Config;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\ProcessOwner;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Health\AppDirectoryWritabilityHealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * Settings, Status' answer to "is anything wrong?" for a directory the app owns and cannot
 * write.
 *
 * Without this row the answer is "No problems detected" while every backup produces no file
 * and every conversion fails, because the only record of the fault is a WARNING line written
 * at boot by the panic logger, which is outside the Events page as well as the Status page.
 */
final class AppDirectoryWritabilityHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    /** The ordinary install says nothing. A status page that always speaks is ignored. */
    public function testAnInstallWithNothingWrongRaisesNothing(): void
    {
        self::assertSame([], $this->check([])->issues());
    }

    /** A directory that probed writable is not a fault, which is the common case with a row. */
    public function testAWritableDirectoryRaisesNothing(): void
    {
        $issues = $this->check(['C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::Writable)])
            ->issues();

        self::assertSame([], $issues);
    }

    /**
     * Never probed means allowed.
     *
     * A fresh install has no rows at all, and an install upgraded to this version has none
     * until it restarts. Reporting either as a fault would put a red badge on every install
     * the moment this shipped.
     */
    public function testADirectoryWithNoRecordRaisesNothing(): void
    {
        self::assertSame([], $this->check(['C:/elsewhere' => $this->record('C:/elsewhere', WriteProbeStatus::NotWritable)])->issues());
    }

    /** A probe the caller skipped is not a measurement, so it is not a fault either. */
    public function testASkippedProbeRaisesNothing(): void
    {
        $issues = $this->check(['C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::Unknown)])
            ->issues();

        self::assertSame([], $issues);
    }

    /**
     * A directory that is missing is a different fault with a different fix, and the boot
     * check already refuses over it. This row is about permissions alone.
     */
    public function testAMissingDirectoryRaisesNothingHere(): void
    {
        $issues = $this->check(['C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::Missing)])
            ->issues();

        self::assertSame([], $issues);
    }

    public function testAnUnwritableTranscodeDirectoryIsAWarningNamingThePathAndTheReason(): void
    {
        $issues = $this->check([
            'C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::NotWritable, 'Permission denied'),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('storage.app_dir.Transcode', $issues[0]->key);
        // Warning, never error: the library, the scan and everything else keep working, and
        // the row names the one feature that does not.
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('The transcode folder cannot be written', $issues[0]->title);
        self::assertStringContainsString('C:/data/transcode', $issues[0]->message);
        self::assertStringContainsString('Permission denied', $issues[0]->message);
        self::assertStringContainsString('Playback that needs converting', $issues[0]->message);
        self::assertSame('/settings/media-table', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->hasAction());
    }

    /** A directory that takes new files and refuses their delete says so and asks for the delete permission. */
    public function testADirectoryThatRefusesDeletesSaysTabularrCanAddFilesButNotDeleteThem(): void
    {
        $original = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=desktop');
        try {
            $issues = $this->check([
                'C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::NotWritable, DirectoryWriteProbe::UNDELETABLE_DETAIL),
            ])->issues();
        } finally {
            putenv(is_string($original) ? InstallShape::ENV . '=' . $original : InstallShape::ENV);
        }

        self::assertCount(1, $issues);
        self::assertSame('Tabularr cannot delete files in the transcode folder', $issues[0]->title);
        self::assertStringStartsWith(
            'Tabularr can add files to C:/data/transcode but not delete them. The segments of playback that has'
            . ' ended are never removed, so the folder keeps growing until the disk is full. Give the account'
            . ' Tabularr runs as permission to delete files there, or point the setting at a folder',
            $issues[0]->message,
        );
        self::assertStringNotContainsString('tried to write a test file', $issues[0]->message);
    }

    /**
     * Each folder that takes new files and refuses their delete says what the refusal stops in
     * that folder, and never the sentence for a folder that takes no files at all. A backup
     * folder that refuses deletes still takes new backups, so "Backups cannot be created" beside
     * "Tabularr can add files" says two things that cannot both be true.
     */
    public function testEachFolderThatRefusesDeletesSaysWhatTheRefusalStopsThere(): void
    {
        $paths = [
            'Db'        => 'C:/data/databases',
            'Runtime'   => 'C:/data/runtime',
            'Log'       => 'C:/data/logs',
            'DbBackup'  => 'C:/data/backups',
            'Temp'      => 'C:/data/temp',
            'Transcode' => 'C:/data/transcode',
        ];
        $records = [];
        foreach ($paths as $path) {
            $records[$path] = $this->record($path, WriteProbeStatus::NotWritable, DirectoryWriteProbe::UNDELETABLE_DETAIL);
        }
        $original = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=desktop');
        try {
            $refusedDelete = $this->check($records)->issues();
            $refusedWrite = $this->check(array_map(
                fn(DirectoryWriteProbeRecord $record): DirectoryWriteProbeRecord => $this->record($record->path, WriteProbeStatus::NotWritable, 'Permission denied'),
                $records,
            ))->issues();
        } finally {
            putenv(is_string($original) ? InstallShape::ENV . '=' . $original : InstallShape::ENV);
        }

        self::assertCount(count($paths), $refusedDelete);
        $byKey = [];
        foreach ($refusedDelete as $issue) {
            $byKey[$issue->key] = $issue;
        }
        $writeEffects = [];
        foreach ($refusedWrite as $issue) {
            $writeEffects[$issue->key] = $issue->message;
        }
        foreach (array_keys($paths) as $label) {
            $issue = $byKey['storage.app_dir.' . $label] ?? null;
            self::assertNotNull($issue, $label);
            self::assertStringStartsWith('Tabularr cannot delete files in the ', $issue->title, $label);
            self::assertStringContainsString('Give the account Tabularr runs as permission to delete files there', $issue->message, $label);
            // The sentence after the refusal is the folder's own and differs from the one for a refused write.
            $effect = explode('. ', $issue->message)[1] ?? '';
            self::assertNotSame('', $effect, $label);
            self::assertStringNotContainsString($effect, $writeEffects['storage.app_dir.' . $label], $label);
        }
        $backup = $byKey['storage.app_dir.DbBackup']->message;
        self::assertStringNotContainsString('Backups cannot be created', $backup);
        self::assertStringContainsString('Backups older than the number you chose to keep are never removed', $backup);
    }

    /** On the Windows service a backup folder that refuses deletes names the delete and the backups never removed. */
    public function testOnTheWindowsServiceABackupFolderThatRefusesDeletesNamesTheOldBackups(): void
    {
        $original = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=service');
        try {
            $issues = $this->check([
                'C:/data/backups' => $this->record('C:/data/backups', WriteProbeStatus::NotWritable, DirectoryWriteProbe::UNDELETABLE_DETAIL),
            ])->issues();
        } finally {
            putenv(is_string($original) ? InstallShape::ENV . '=' . $original : InstallShape::ENV);
        }

        self::assertCount(1, $issues);
        self::assertStringNotContainsString('Backups cannot be created', $issues[0]->message);
        self::assertStringContainsString('never removed', $issues[0]->message);
        self::assertStringEndsWith('Run Setup again and choose Reinstall (repair) to let the Windows service delete files there, or point the setting at a folder the service can write.', $issues[0]->message);
    }

    /** On the Windows service a local folder names Setup, which grants the service's account and restarts it. */
    public function testOnTheWindowsServiceALocalFolderNamesSetup(): void
    {
        $original = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=service');
        try {
            $issues = $this->check([
                'C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::NotWritable, DirectoryWriteProbe::REFUSED_DETAIL),
            ])->issues();
        } finally {
            putenv(is_string($original) ? InstallShape::ENV . '=' . $original : InstallShape::ENV);
        }

        self::assertCount(1, $issues);
        self::assertStringContainsString(
            'could not: Windows does not let Tabularr open this folder or a folder above it.',
            $issues[0]->message,
        );
        self::assertStringContainsString('Run Setup again', $issues[0]->message);
        self::assertStringNotContainsString('Restart Tabularr', $issues[0]->message, 'Setup restarts the service itself.');
    }

    /**
     * The two directories that carry the state every part of the app reads are an Error, and
     * the rest are a Warning. That line is about the installation rather than about how
     * annoyed the user should be, which is what HealthSeverity states.
     */
    public function testTheDatabaseAndRuntimeDirectoriesAreErrors(): void
    {
        $issues = $this->check([
            'C:/data/databases' => $this->record('C:/data/databases', WriteProbeStatus::NotWritable, 'Permission denied'),
            'C:/data/runtime'   => $this->record('C:/data/runtime', WriteProbeStatus::NotWritable, 'Permission denied'),
        ])->issues();

        self::assertCount(2, $issues);
        foreach ($issues as $issue) {
            self::assertSame(HealthSeverity::Error, $issue->severity, $issue->key . ' must be an Error.');
        }
    }

    /**
     * A runtime directory that gives the app's files to another account, as a squashed NFS
     * export does, is an Error naming the folder, both uids, what it costs, and the
     * export option that ends it.
     */
    public function testARuntimeDirectoryThatGivesItsFilesAwayNamesTheFolderAndTheCause(): void
    {
        $detail = 'a file Tabularr creates there belongs to uid 1500, and Tabularr runs as uid 987';
        $issues = $this->check([
            'C:/data/runtime' => $this->record('C:/data/runtime', WriteProbeStatus::NotOwned, $detail),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('storage.app_dir.Runtime', $issues[0]->key);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
        self::assertSame('The data folder gives its files to another account', $issues[0]->title);
        self::assertStringStartsWith('Tabularr wrote a test file into C:/data/runtime, and ' . $detail . '.', $issues[0]->message);
        self::assertStringContainsString('. Sign-in sessions end whenever Tabularr restarts. ', $issues[0]->message);
        self::assertStringEndsWith('Export the NFS share with anonuid and anongid set to ' . (ProcessOwner::effectiveUid() === null ? 'the account Tabularr runs as' : 'uid ' . ProcessOwner::effectiveUid()) . ', or move the data root to a local folder, then restart Tabularr.', $issues[0]->message);
    }

    /**
     * One row per directory rather than one naming them all.
     *
     * The severity, the fix and the page the fix is on differ per directory, so a single row
     * would have to link to one of them and leave the others unactionable.
     */
    public function testEachUnwritableDirectoryGetsItsOwnRowAndItsOwnPage(): void
    {
        $issues = $this->check([
            'C:/data/backups'   => $this->record('C:/data/backups', WriteProbeStatus::NotWritable, 'Permission denied'),
            'C:/data/transcode' => $this->record('C:/data/transcode', WriteProbeStatus::NotWritable, 'Permission denied'),
        ])->issues();

        self::assertCount(2, $issues);
        $urls = array_map(static fn(HealthIssue $issue): string => $issue->actionUrl, $issues);
        self::assertContains('/settings/backups', $urls);
        self::assertContains('/settings/media-table', $urls);
    }

    /**
     * A probe recorded against a library root says nothing about a directory the app owns,
     * even where the two happen to be the same path on an install that keeps its media
     * inside the data root.
     */
    public function testALibraryProbeDoesNotRaiseAnAppDirectoryRow(): void
    {
        $issues = $this->check([
            'C:/data/transcode' => $this->record(
                'C:/data/transcode',
                WriteProbeStatus::NotWritable,
                'Permission denied',
                WriteProbeKind::Library,
            ),
        ])->issues();

        self::assertSame([], $issues);
    }

    /** A refusal the probe recorded no reason for still says what is wrong and where to go. */
    public function testARefusalWithNoDetailStillProducesAReadableRow(): void
    {
        $issues = $this->check([
            'C:/data/backups' => $this->record('C:/data/backups', WriteProbeStatus::NotWritable),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString('could not.', $issues[0]->message);
        self::assertStringContainsString('Backups cannot be created', $issues[0]->message);
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAnUnreadableRecordSaysTheFoldersWereNotChecked(): void
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::databaseFailure('runtime.db unreadable'));

        self::assertNotChecked($this->checkWith($probes)->issues(), AppDirectoryWritabilityHealthCheck::KEY_PREFIX . 'all');
    }

    /** The message says to restart, because nothing re-probes between boots. */
    public function testTheMessageSaysTheFixNeedsARestart(): void
    {
        $issues = $this->check([
            'C:/data/backups' => $this->record('C:/data/backups', WriteProbeStatus::NotWritable, 'Permission denied'),
        ])->issues();

        self::assertSame(
            'Tabularr tried to write a test file into C:/data/backups and could not: Permission denied. Backups cannot be created, so a restore'
            . ' has only the backups already made. Check ownership and permissions on it, or point the setting at a folder this installation'
            . ' can write, then restart Tabularr.',
            $issues[0]->message,
        );
    }

    /**
     * @param array<string, DirectoryWriteProbeRecord> $records
     */
    private function check(array $records): AppDirectoryWritabilityHealthCheck
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(
            Result::successWithArray($records, 'probes', LogLevel::Debug)->withCategory('test'),
        );

        return $this->checkWith($probes);
    }

    private function checkWith(DirectoryWriteProbeRepository $probes): AppDirectoryWritabilityHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('C:/data');
        $config->method('getLogDir')->willReturn('C:/data/logs');
        $config->method('getDbDir')->willReturn('C:/data/databases');
        $config->method('getDbBackupDir')->willReturn('C:/data/backups');
        $config->method('getTrashDir')->willReturn('');
        $config->method('getTempDir')->willReturn('C:/data/temp');
        $config->method('getTranscodeDir')->willReturn('C:/data/transcode');

        return new AppDirectoryWritabilityHealthCheck(
            $probes,
            $config,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    private function record(
        string           $path,
        WriteProbeStatus $status,
        string           $detail = '',
        WriteProbeKind   $kind = WriteProbeKind::App,
    ): DirectoryWriteProbeRecord {
        return new DirectoryWriteProbeRecord(
            path    : $path,
            kind    : $kind,
            status  : $status,
            detail  : $detail,
            probedAt: '2026-09-21 09:00:00',
            probedBy: 'web',
        );
    }
}
