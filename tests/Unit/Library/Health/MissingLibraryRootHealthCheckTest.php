<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Health\MissingLibraryRootHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Health\AssertsNotChecked;

/** The Status item for a configured library root that does not exist, read from its Missing row. */
final class MissingLibraryRootHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private const string LIBRARY = '/data/media';
    private const string ARCHIVE = '/data/archive';
    private const string WORK_FOLDER = '/downloads';

    /** The install shape the process had before the test, restored afterwards. */
    private string|false $originalShape = false;

    public function testAPathThatNamesNoFolderIsAWarningNamingItsLibrary(): void
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::successWithArray([]));
        $registry = FixedLibraryRegistry::of([new Library('films', 'Films', '', [], refusedPaths: [['path' => ' /']])]);

        $issues = new MissingLibraryRootHealthCheck($probes, $registry, new ResultHandler(self::createStub(LoggerInterface::class)))->issues();

        self::assertSame([MissingLibraryRootHealthCheck::BLANK_KEY], array_map(static fn($issue): string => $issue->key, $issues));
        self::assertSame(
            'Library path cannot be empty for library: films. Scans skip it, and what Tabularr indexed stays as it was. Correct the path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.',
            $issues[0]->message,
        );
    }

    public function testAMissingRootIsAWarningNamingItAndTheFix(): void
    {
        $issues = $this->check([$this->record(self::LIBRARY, WriteProbeStatus::Missing)])->issues();

        self::assertCount(1, $issues);
        self::assertSame('library.missing_roots', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertFalse($issues[0]->dismissable, 'It is true until the folder appears.');
        self::assertSame('A library folder does not exist', $issues[0]->title);
        self::assertSame(
            '/data/media does not exist, so scans skip it and what Tabularr indexed from it stays as it was.'
            . ' Mount the share or correct the path in ' . NameMark::of(SettingsPath::Libraries->value) . '. This clears within a minute of'
            . ' the folder appearing.',
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    /** A read-only root that is not there is as missing as any other. */
    public function testSeveralMissingRootsReadOnlyIncludedAreOneItem(): void
    {
        $issues = $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::Missing),
            $this->record(self::ARCHIVE, WriteProbeStatus::Missing),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 library folders do not exist', $issues[0]->title);
        self::assertStringStartsWith('/data/media, /data/archive do not exist, so scans skip them', $issues[0]->message);
    }

    /** A long list names three folders and counts the rest, as every message that lists paths does. */
    public function testALongListNamesThreeAndCountsTheRest(): void
    {
        $paths = ['/data/a', '/data/b', '/data/c', '/data/d', '/data/e'];
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::successWithArray(array_combine($paths, array_map(fn(string $path): DirectoryWriteProbeRecord => $this->record($path, WriteProbeStatus::Missing), $paths))));
        $registry = FixedLibraryRegistry::of([new Library('library', 'Library', '', array_map(static fn(string $path): LibraryPath => new LibraryPath($path, 'movie', 1, null, false), $paths))]);

        $issues = (new MissingLibraryRootHealthCheck($probes, $registry, new ResultHandler(self::createStub(LoggerInterface::class))))->issues();

        self::assertStringStartsWith('/data/a, /data/b, /data/c, and 2 more do not exist, so scans skip them', $issues[0]->message);
    }

    /** Other verdicts, other kinds and paths no library owns raise nothing, so the item goes once the row does. */
    public function testOnlyAMissingRowForAConfiguredLibraryRootCounts(): void
    {
        self::assertSame([], $this->check([])->issues());
        self::assertSame([], $this->check([
            $this->record(self::LIBRARY, WriteProbeStatus::NotWritable),
            $this->record(self::ARCHIVE, WriteProbeStatus::Unknown),
            $this->record(self::WORK_FOLDER, WriteProbeStatus::Missing),
            $this->record('/removed', WriteProbeStatus::Missing),
            $this->record('/data/media', WriteProbeStatus::Missing, WriteProbeKind::App),
        ])->issues());
    }

    /**
     * On a Windows service, a root whose drive is invisible names its library and both ways out,
     * because the drive is a letter from the user's sign-in rather than a missing folder.
     */
    public function testAServiceNamesTheLibraryOnADriveLetterItCannotSee(): void
    {
        putenv(InstallShape::ENV . '=service');

        $issues = $this->drives([$this->record('X:/Movies', WriteProbeStatus::Missing, detail: LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL)])->issues();

        self::assertCount(1, $issues);
        self::assertSame('library.service_drive_letters', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('The Windows service cannot see a library', $issues[0]->title);
        self::assertSame(
            'Movies at X:\\Movies is on a drive letter that belongs to your Windows sign-in, such as a mapped'
            . ' network drive, and the Windows service runs outside it, so scans skip it. Change each path to'
            . ' the share itself in ' . NameMark::of(SettingsPath::Libraries->value) . ', such as \\\\server\\share\\Movies, or run Setup again'
            . NameMark::fromStars(' and choose *In My Windows Account*.'),
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    /** Libraries are counted by name, and a folder that is simply gone keeps its own item. */
    public function testAServiceCountsLibrariesAndKeepsAMissingFolderApart(): void
    {
        putenv(InstallShape::ENV . '=service');

        $issues = $this->drives([
            $this->record('X:/Movies', WriteProbeStatus::Missing, detail: LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL),
            $this->record('Y:/Movies', WriteProbeStatus::Missing, detail: LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL),
            $this->record('X:/TV', WriteProbeStatus::Missing, detail: LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL),
            $this->record('C:/Media/Music', WriteProbeStatus::Missing, detail: 'The folder does not exist.'),
        ])->issues();

        self::assertSame(['library.missing_roots', 'library.service_drive_letters'], array_map(static fn($issue): string => $issue->key, $issues));
        self::assertStringStartsWith('C:\\Media\\Music does not exist', $issues[0]->message);
        self::assertSame('The Windows service cannot see 2 libraries', $issues[1]->title);
        self::assertStringStartsWith(
            'Movies at X:\\Movies, Movies at Y:\\Movies, TV Shows at X:\\TV are on drive letters that belong to your Windows sign-in',
            $issues[1]->message,
        );
        self::assertStringContainsString('so scans skip them.', $issues[1]->message);
    }

    /** Off a service, an invisible drive is a drive that is not mounted, so it stays a missing folder. */
    public function testAnInvisibleDriveOffAServiceIsAMissingFolder(): void
    {
        foreach (['desktop', null] as $shape) {
            putenv($shape === null ? InstallShape::ENV : InstallShape::ENV . '=' . $shape);

            $issues = $this->drives([$this->record('X:/Movies', WriteProbeStatus::Missing, detail: LibraryRootWriteVerifier::DRIVE_INVISIBLE_DETAIL)])->issues();

            self::assertSame(['library.missing_roots'], array_map(static fn($issue): string => $issue->key, $issues), 'shape ' . var_export($shape, true));
        }
    }

    /**
     * A folder Windows keeps the service's account out of is its own item rather than a missing
     * folder, and it names Setup as the fix.
     */
    public function testAServiceNamesSetupForALibraryFolderWindowsRefuses(): void
    {
        putenv(InstallShape::ENV . '=service');

        $issues = $this->drives([
            $this->record('C:/Media/Music', WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL),
            $this->record('X:/TV', WriteProbeStatus::Missing, detail: 'The folder does not exist.'),
        ])->issues();

        self::assertSame(['library.missing_roots', 'library.refused_roots'], array_map(static fn($issue): string => $issue->key, $issues));
        self::assertSame(HealthSeverity::Warning, $issues[1]->severity);
        self::assertSame('Windows does not let Tabularr open a library folder', $issues[1]->title);
        self::assertSame(
            'Windows refuses Tabularr at C:\\Media\\Music or a folder above it, so scans skip it and what'
            . ' Tabularr indexed from it stays as it was. The Windows service runs under its own Windows account,'
            . ' and this folder does not let that account in. Run Setup again and choose Reinstall (repair), which gives the service\'s'
            . ' account access to every local folder the settings name. This clears within a minute of'
            . ' Tabularr being let in.',
            $issues[1]->message,
        );
        self::assertSame('/settings/libraries', $issues[1]->actionUrl);
    }

    /** Off the service a refused folder points at its own permissions, because Setup grants nothing there. */
    public function testARefusedFolderOffTheServicePointsAtItsPermissions(): void
    {
        putenv(InstallShape::ENV . '=desktop');

        $issues = $this->drives([
            $this->record('C:/Media/Music', WriteProbeStatus::NotWritable, detail: DirectoryWriteProbe::REFUSED_DETAIL),
        ])->issues();

        self::assertSame(['library.refused_roots'], array_map(static fn($issue): string => $issue->key, $issues));
        self::assertStringNotContainsString('Setup', $issues[0]->message);
        self::assertStringContainsString('Security tab', $issues[0]->message);
    }

    /** A record of the write tests that did not read keeps Settings, Status from saying that no folder is missing. */
    public function testAnUnreadableRecordIsNotChecked(): void
    {
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::databaseFailure('runtime.db is locked'));

        self::assertNotChecked(new MissingLibraryRootHealthCheck($probes, $this->registry(), new ResultHandler(self::createStub(LoggerInterface::class)))->issues(), MissingLibraryRootHealthCheck::KEY);
    }

    /** @param list<DirectoryWriteProbeRecord> $records */
    private function check(array $records): MissingLibraryRootHealthCheck
    {
        $keyed = [];
        foreach ($records as $record) {
            $keyed[$record->path] = $record;
        }
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::successWithArray($keyed));

        return new MissingLibraryRootHealthCheck($probes, $this->registry(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function registry(): FixedLibraryRegistry
    {
        return FixedLibraryRegistry::of([
            new Library('library', 'Library', '', [
                new LibraryPath(self::LIBRARY, 'movie', 1, null, false, readOnly: false),
                new LibraryPath(self::ARCHIVE, 'movie', 1, null, false, readOnly: true),
            ]),
            new Library('downloads', 'Downloads', '', [
                new LibraryPath(self::WORK_FOLDER, 'unknown', 1, null, false),
            ], LibraryKind::WorkFolder),
        ]);
    }

    private function record(string $path, WriteProbeStatus $status, WriteProbeKind $kind = WriteProbeKind::Library, string $detail = ''): DirectoryWriteProbeRecord
    {
        return new DirectoryWriteProbeRecord($path, $kind, $status, $detail, '2026-10-11 10:00:00', 'background-runner');
    }

    /**
     * A check over libraries on Windows drive letters.
     *
     * @param list<DirectoryWriteProbeRecord> $records
     */
    private function drives(array $records): MissingLibraryRootHealthCheck
    {
        $keyed = [];
        foreach ($records as $record) {
            $keyed[$record->path] = $record;
        }
        $probes = self::createStub(DirectoryWriteProbeRepository::class);
        $probes->method('all')->willReturn(Result::successWithArray($keyed));
        $registry = FixedLibraryRegistry::of([
            new Library('movies', 'Movies', '', [
                new LibraryPath('X:/Movies', 'movie', 1, null, false),
                new LibraryPath('Y:/Movies', 'movie', 1, null, false),
            ]),
            new Library('tv', 'TV Shows', '', [new LibraryPath('X:/TV', 'series', 1, null, false)]),
            new Library('music', 'Music', '', [new LibraryPath('C:/Media/Music', 'music', 1, null, false)]),
        ]);

        return new MissingLibraryRootHealthCheck($probes, $registry, new ResultHandler(self::createStub(LoggerInterface::class)));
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
}
