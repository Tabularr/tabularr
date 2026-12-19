<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Health\LibraryWritabilityHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Health\AssertsNotChecked;

/**
 * The Status row for a library the app can read and cannot write.
 *
 * Most of these cases are about staying quiet. The row is worth having only because the
 * alternative is a fault that shows up one refused task at a time, and a row that fires for a
 * library the user set to read only, for storage nobody has measured, or for a path that left
 * the configuration would be noise on an install with nothing wrong.
 */
final class LibraryWritabilityHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private const string LIBRARY = '/data/media';
    private const string SECOND = '/data/music';
    private const string ARCHIVE = '/data/archive';
    private const string WORK_FOLDER = '/downloads';
    private const string WINDOWS = 'D:/Media/Movies';

    /** The install shape before the test, restored after it. */
    private string|false $originalShape = false;

    /** The advice the check is built with, or null for a host that is not a Linux package. */
    private ?FolderAccessAdvice $advice = null;

    /** The write policy the check is built with, or null for Read and Write. */
    private ?FixedWritePolicy $policy = null;

    public function testARefusedLibraryRaisesAWarningNamingThePathAndBothFixes(): void
    {
        $issues = $this->check([$this->record(self::LIBRARY, WriteProbeStatus::NotWritable)])->issues();

        self::assertCount(1, $issues);
        self::assertSame('library.not_writable', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A library cannot be written', $issues[0]->title);
        self::assertStringContainsString('/data/media', $issues[0]->message);
        self::assertStringContainsString('mark the library read only', strtolower($issues[0]->message));
        self::assertStringContainsString('ownership and permissions', $issues[0]->message);
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    /**
     * A path that takes new files and refuses their delete has a row of its own, which says
     * so and asks for the delete permission rather than for ownership.
     */
    public function testALibraryThatRefusesDeletesSaysTabularrCanAddFilesButNotDeleteThem(): void
    {
        putenv(InstallShape::ENV . '=desktop');

        $issues = $this->check([
            $this->record(self::WINDOWS, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::UNDELETABLE_DETAIL),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('library.not_deletable', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Tabularr cannot delete files in a library', $issues[0]->title);
        self::assertSame(
            'Tabularr can add files to D:\Media\Movies but not delete them, so tasks that replace, move, or'
            . ' delete files there will not run. Give the account Tabularr uses there permission to delete'
            . ' files. Mark the library read only in ' . NameMark::of(SettingsPath::Libraries->value)
            . ' if Tabularr should not write to it.',
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    /** A refused write and a refused delete in two libraries are two rows, each with its own fix. */
    public function testARefusedWriteAndARefusedDeleteAreTwoRows(): void
    {
        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable),
            $this->record(self::SECOND, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::UNDELETABLE_DETAIL),
        ])->issues();

        self::assertSame(['library.not_writable', 'library.not_deletable'], array_map(static fn($issue): string => $issue->key, $issues));
        self::assertStringContainsString('/data/media', $issues[0]->message);
        self::assertStringNotContainsString('/data/music', $issues[0]->message);
        self::assertStringContainsString('/data/music', $issues[1]->message);
    }

    /** On a Linux package a refused delete keeps the share advice, because no group fixes it. */
    public function testOnALinuxPackageARefusedDeleteGivesNoGroupCommand(): void
    {
        $this->advice = new FolderAccessAdvice(new FakeFilePermissions(), true);

        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::UNDELETABLE_DETAIL),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertStringStartsWith('Tabularr can add files to /data/media but not delete them', $issues[0]->message);
        self::assertStringNotContainsString('usermod', $issues[0]->message);
    }

    /** On the Windows service a local folder that refuses the account names Setup as the fix. */
    public function testOnTheWindowsServiceALocalFolderNamesSetup(): void
    {
        putenv(InstallShape::ENV . '=service');

        $issues = $this->check([$this->record(self::WINDOWS, WriteProbeStatus::NotWritable)])->issues();

        self::assertCount(1, $issues);
        self::assertSame(
            'Tabularr cannot write to D:\\Media\\Movies, so tasks that change files there will not run. Run Setup'
            . ' again and choose Reinstall (repair) to let the Windows service write there. Mark the library read only in '
            . NameMark::of(SettingsPath::Libraries->value) . ' if Tabularr should not write to it.',
            $issues[0]->message,
        );
    }

    /** Off the service the same folder keeps the general advice, because Setup grants nothing there. */
    public function testOffTheServiceALocalFolderKeepsTheGeneralAdvice(): void
    {
        putenv(InstallShape::ENV . '=desktop');

        $issues = $this->check([$this->record(self::WINDOWS, WriteProbeStatus::NotWritable)])->issues();

        self::assertStringNotContainsString('Setup', $issues[0]->message);
        self::assertStringContainsString('ownership and permissions', $issues[0]->message);
    }

    /** A folder Windows does not let the app open at all is the missing root check's refused item. */
    public function testAFolderWindowsRefusesIsLeftToTheRefusedRootItem(): void
    {
        putenv(InstallShape::ENV . '=service');

        self::assertSame([], $this->check([
            $this->record(self::WINDOWS, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL),
        ])->issues());
    }

    /**
     * On a `.deb` or `.rpm` the row names the folder's owner and group and gives the two
     * commands that put the service account in that group.
     */
    public function testOnALinuxPackageTheRowNamesTheOwnerAndGivesTheCommands(): void
    {
        $permissions = (new FakeFilePermissions())->name(1001, 'sonarr', 'sonarr')->name(1500, 'sonarr', 'media');
        $permissions->set(self::LIBRARY, 02775, 1001, 1500);
        $this->advice = new FolderAccessAdvice($permissions, true);

        $issues = $this->check([$this->record(self::LIBRARY, WriteProbeStatus::NotWritable)])->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString('/data/media (owned by sonarr and group media)', $issues[0]->message);
        self::assertStringContainsString(
            'Run "sudo usermod -aG media tabularr" and then "sudo systemctl restart tabularr".',
            $issues[0]->message,
        );
        self::assertStringNotContainsString('In a container', $issues[0]->message);
        self::assertStringEndsWith('Mark the library read only in ' . NameMark::of(SettingsPath::Libraries->value) . ' if Tabularr should not write to it.', $issues[0]->message);
    }

    /** Several folders in several groups are one usermod line naming every group once. */
    public function testOnALinuxPackageSeveralGroupsAreJoinedInOneCommand(): void
    {
        $permissions = (new FakeFilePermissions())->name(1500, 'media', 'media')->name(1600, 'music', 'music');
        $permissions->set(self::LIBRARY, 02775, 1500, 1500)->set(self::SECOND, 02775, 1600, 1600);
        $this->advice = new FolderAccessAdvice($permissions, true);

        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable),
            $this->record(self::SECOND, WriteProbeStatus::NotWritable),
        ])->issues();

        self::assertStringContainsString('"sudo usermod -aG media,music tabularr"', $issues[0]->message);
    }

    /**
     * A service that already holds the folder's group gains nothing from usermod, so the row
     * asks for the group's write access instead of repeating a command that changes nothing.
     */
    public function testOnALinuxPackageAlreadyInTheGroupTheRowAsksForGroupWrite(): void
    {
        $permissions = (new FakeFilePermissions(heldGroups: [1500]))->name(1500, 'media', 'media');
        $permissions->set(self::LIBRARY, 02755, 1500, 1500);
        $this->advice = new FolderAccessAdvice($permissions, true);

        $issues = $this->check([$this->record(self::LIBRARY, WriteProbeStatus::NotWritable)])->issues();

        self::assertStringNotContainsString('usermod', $issues[0]->message);
        self::assertStringContainsString('Give the group that owns it write access.', $issues[0]->message);
    }

    /** A work folder raises nothing. It is never probed, and a stray record about it is not a fault. */
    public function testAWorkFolderRecordRaisesNoRow(): void
    {
        self::assertSame([], $this->check([$this->record(self::WORK_FOLDER, WriteProbeStatus::NotWritable)])->issues());
    }

    /**
     * Outside a Linux package and the Windows service, a container included, the row asks for
     * ownership and permissions, which is where a container's group is set, and says no more.
     */
    public function testElsewhereTheMessageAsksForOwnershipAndPermissions(): void
    {
        $issues = $this->check([$this->record(self::LIBRARY, WriteProbeStatus::NotWritable)])->issues();

        self::assertSame(
            'Tabularr cannot write to /data/media, so tasks that change files there will not run. Check ownership and'
            . ' permissions there. Mark the library read only in ' . NameMark::of(SettingsPath::Libraries->value) . ' if Tabularr should not write to it.',
            $issues[0]->message,
        );
    }

    /**
     * Every wording ends with the other way out, marking the library read only, and none says when
     * the app looks again, because a person needs only the fix to act.
     */
    public function testEveryWordingEndsWithTheReadOnlyWayOut(): void
    {
        $readOnly = 'Mark the library read only in ' . NameMark::of(SettingsPath::Libraries->value) . ' if Tabularr should not write to it.';
        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable),
            $this->record(self::SECOND, WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::UNDELETABLE_DETAIL),
        ])->issues();

        self::assertCount(2, $issues);
        foreach ($issues as $issue) {
            self::assertStringEndsWith($readOnly, $issue->message, $issue->key);
            self::assertStringNotContainsString('every 10 minutes', $issue->message, $issue->key);
        }
    }

    /** Several libraries are one row, because the fix and the page are the same for all of them. */
    public function testSeveralRefusedLibrariesAreOneRowThatCountsThem(): void
    {
        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable),
            $this->record(self::SECOND, WriteProbeStatus::NotWritable),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 libraries cannot be written', $issues[0]->title);
        self::assertStringContainsString('/data/media', $issues[0]->message);
        self::assertStringContainsString('/data/music', $issues[0]->message);
    }

    /** Never probed means allowed, so a library nothing has scanned raises nothing. */
    public function testALibraryWithNoRecordRaisesNothing(): void
    {
        self::assertSame([], $this->check([])->issues());
    }

    public function testAWritableLibraryRaisesNothing(): void
    {
        self::assertSame([], $this->check([$this->record(self::LIBRARY, WriteProbeStatus::Writable)])->issues());
    }

    /**
     * A skipped probe and a missing folder are not measurements of writing.
     *
     * The first means the share did not answer and the second is the unreachable-path fault,
     * which has its own row and its own fix.
     */
    public function testASkippedOrMissingProbeRaisesNothing(): void
    {
        self::assertSame([], $this->check([$this->record(self::LIBRARY, WriteProbeStatus::Unknown)])->issues());
        self::assertSame([], $this->check([$this->record(self::LIBRARY, WriteProbeStatus::Missing)])->issues());
    }

    /** An app directory's row belongs to the other check, which has its own severity per directory. */
    public function testAnAppDirectoryRecordRaisesNothingHere(): void
    {
        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable, WriteProbeKind::App),
        ])->issues();

        self::assertSame([], $issues);
    }

    /**
     * A library the user set to read only has nothing to fix, so the row goes at once rather
     * than waiting for the scan that would drop its record.
     */
    public function testAReadOnlyLibraryRaisesNothingEvenWithARefusedRecord(): void
    {
        $issues = $this->check([$this->record(self::ARCHIVE, WriteProbeStatus::NotWritable)])->issues();

        self::assertSame([], $issues);
    }

    /**
     * A record left behind by a path the user removed is not a reason to keep warning about
     * storage the app was told to forget.
     */
    public function testARecordForAPathNoLongerConfiguredRaisesNothing(): void
    {
        $issues = $this->check([$this->record('/data/gone', WriteProbeStatus::NotWritable)])->issues();

        self::assertSame([], $issues);
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAFailedReadSaysTheLibrariesWereNotChecked(): void
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::databaseFailure('runtime.db is gone'));
        $logger = self::createStub(LoggerInterface::class);

        $check = new LibraryWritabilityHealthCheck($probes, $this->registry(), new FolderAccessAdvice(new FakeFilePermissions(), false), new ResultHandler($logger), FixedWritePolicy::readAndWrite());

        self::assertNotChecked($check->issues(), LibraryWritabilityHealthCheck::KEY);
    }

    /**
     * While Library Access is read only the app writes nothing into a library, so a refused
     * write is a choice the user made rather than a fault, and Status stays quiet about it.
     */
    public function testARefusedLibraryRaisesNothingWhileTheAppIsReadOnly(): void
    {
        $this->policy = FixedWritePolicy::globallyReadOnly();

        self::assertSame([], $this->check([$this->record(self::LIBRARY, WriteProbeStatus::NotWritable)])->issues());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalShape = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV);
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->originalShape) ? InstallShape::ENV . '=' . $this->originalShape : InstallShape::ENV);
        parent::tearDown();
    }

    /** @param list<DirectoryWriteProbeRecord> $records */
    private function check(array $records): LibraryWritabilityHealthCheck
    {
        $keyed = [];
        foreach ($records as $record) {
            $keyed[$record->path] = $record;
        }

        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::successWithArray($keyed));
        $logger = self::createStub(LoggerInterface::class);

        return new LibraryWritabilityHealthCheck(
            $probes,
            $this->registry(),
            $this->advice ?? new FolderAccessAdvice(new FakeFilePermissions(), false),
            new ResultHandler($logger),
            $this->policy ?? FixedWritePolicy::readAndWrite(),
        );
    }

    private function registry(): FixedLibraryRegistry
    {
        return FixedLibraryRegistry::of([
            new Library('library', 'Library', '', [
                new LibraryPath(self::LIBRARY, 'movie', 1, null, false, readOnly: false),
                new LibraryPath(self::SECOND, 'music', 1, null, false, readOnly: false),
                new LibraryPath(self::ARCHIVE, 'movie', 1, null, false, readOnly: true),
                new LibraryPath(self::WINDOWS, 'movie', 1, null, false, readOnly: false),
            ]),
            new Library('downloads', 'Downloads', '', [
                new LibraryPath(self::WORK_FOLDER, 'unknown', 1, null, false),
            ], LibraryKind::WorkFolder),
        ]);
    }

    private function record(
        string           $path,
        WriteProbeStatus $status,
        WriteProbeKind   $kind = WriteProbeKind::Library,
        ?string          $detail = null,
    ): DirectoryWriteProbeRecord {
        return new DirectoryWriteProbeRecord(
            path    : $path,
            kind    : $kind,
            status  : $status,
            detail  : $detail ?? ($status === WriteProbeStatus::NotWritable ? 'Permission denied' : ''),
            probedAt: '2026-09-21 10:00:00',
            probedBy: 'library-scan',
        );
    }
}
