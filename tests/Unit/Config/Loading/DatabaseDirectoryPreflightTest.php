<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Core\Database\MainDatabase;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The boot-time refusal that turns a silent hang on an SMB database directory into one line.
 *
 * The measured failure: with the data root on an SMB share
 * the app provisions its whole tree, creates a 0-byte `tabularr.db`, and then never
 * serves. `health=starting` forever, `logs/` empty, nothing written anywhere. So the
 * assertions here are as much about the WORDING as the verdict: the message is the only
 * artifact that failure produces, and it has to carry the mount, the consequence and the
 * fix or it is no better than the hang.
 */
final class DatabaseDirectoryPreflightTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $mountsPath = '';

    /** The database path variable as the run had it, cleared for each test and put back. */
    private string|false $databasePathVariable = false;

    protected function setUp(): void
    {
        $this->mountsPath = $this->createTemporaryDirectory('preflight-mounts') . '/preflight-mounts';
        $this->databasePathVariable = getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
    }

    protected function tearDown(): void
    {
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE . ($this->databasePathVariable === false ? '' : '=' . $this->databasePathVariable));
    }

    /** @return array<string, array{0: string}> */
    public static function refusedTypes(): array
    {
        // The same protocol under the names the older and newer mount helpers use.
        return ['cifs' => ['cifs'], 'smb3' => ['smb3'], 'smbfs' => ['smbfs']];
    }

    #[DataProvider('refusedTypes')]
    public function testAnSmbDatabaseDirectoryIsRefused(string $type): void
    {
        $finding = $this->preflight($type)->inspect('/srv/appdata/databases');

        self::assertNotNull($finding);
        self::assertTrue($finding->refuses);
        self::assertSame($type, $finding->filesystemType);
    }

    /**
 * The three things the message has to carry, because it is the only artifact the
 * failure it prevents would ever have produced.
 */
    public function testTheRefusalNamesTheMountTheConsequenceAndTheFix(): void
    {
        $message = (string) $this->preflight('cifs')->inspect('/srv/appdata/databases')?->message;

        self::assertStringContainsString('/srv/appdata/databases', $message);
        self::assertStringContainsString('stop answering before it showed a page', $message);
        self::assertStringContainsString('db_dir', $message);
    }

    /** @return array<string, array{0: string}> */
    public static function warnedTypes(): array
    {
        return ['nfs' => ['nfs'], 'nfs3' => ['nfs3'], 'nfs4' => ['nfs4']];
    }

    /**
 * NFS boots. The hang was measured on SMB; a correctly-locked NFS export is a
 * configuration SQLite documents as workable, and condemning it on SMB's evidence
 * would be overreach. It gets a loud line instead.
 */
    #[DataProvider('warnedTypes')]
    public function testAnNfsDatabaseDirectoryWarnsButDoesNotRefuse(string $type): void
    {
        $finding = $this->preflight($type)->inspect('/mnt/nas/databases');

        self::assertNotNull($finding);
        self::assertFalse($finding->refuses);
        self::assertStringContainsString('is on a network share (' . $type . ')', $finding->message);
    }

    /** An ordinary local filesystem is not a finding, and must not become a row. */
    public function testALocalFilesystemHasNothingToSay(): void
    {
        self::assertNull($this->preflight('ext4')->inspect('/srv/appdata/databases'));
        self::assertNull($this->preflight('zfs')->inspect('/srv/appdata/databases'));
        self::assertNull($this->preflight('overlay')->inspect('/srv/appdata/databases'));
    }

    /**
 * Silence, not a refusal, when the filesystem cannot be identified at all. This
 * check exists to turn one silent hang into one clear line; a check that guessed
 * would trade that hang for a refusal to boot on a machine it could not read, which
 * is a worse failure than the one it set out to fix.
 */
    public function testAnUnreadableMountTableRefusesNothing(): void
    {
        $preflight = new DatabaseDirectoryPreflight(new FilesystemTypeReader($this->mountsPath, HostPlatform::Linux));

        self::assertNull($preflight->inspect('/srv/appdata/databases'));
    }

    /** A preflight over a mount table where /srv and /mnt/nas carry $type. */
    private function preflight(string $type): DatabaseDirectoryPreflight
    {
        file_put_contents($this->mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//nas/share /srv/appdata ' . $type . ' rw 0 0',
            '//nas/share /mnt/nas ' . $type . ' rw 0 0',
        ]) . "\n");

        return new DatabaseDirectoryPreflight(new FilesystemTypeReader($this->mountsPath, HostPlatform::Linux));
    }

    // Windows, OS_TESTING_MATRIX.md row M20

    // This gate did not exist on Windows. A `db_dir` on a UNC path produced a bare HTTP 500,
    // nothing created on the share, and no message naming a network filesystem, while the
    // identical configuration on Linux is refused at boot with a message naming the fix. A bare
    // 500 for a known corruption class is the shape this class exists to prevent.

    private function windowsPreflight(?int $driveType): DatabaseDirectoryPreflight
    {
        return new DatabaseDirectoryPreflight(new FilesystemTypeReader(
            $this->mountsPath,
            HostPlatform::Windows,
            static fn(string $driveRoot): ?int => $driveType,
        ));
    }

    public function testAUncDatabaseDirectoryIsRefusedOnWindows(): void
    {
        // null drive type: no FFI. The UNC prefix alone has to carry the refusal.
        $finding = $this->windowsPreflight(null)->inspect('\\\\192.0.2.10\\m20data\\windb');

        self::assertNotNull($finding, 'A UNC database directory was allowed through on Windows.');
        self::assertTrue($finding->refuses);
    }

    public function testAMappedNetworkDriveIsRefusedOnWindows(): void
    {
        // 4 = DRIVE_REMOTE, what GetDriveTypeW answers for a mapped drive.
        $finding = $this->windowsPreflight(4)->inspect('Z:/windb2');

        self::assertNotNull($finding, 'A mapped network drive was allowed through on Windows.');
        self::assertTrue($finding->refuses);
    }

    /**
 * Windows prints what Linux prints. One method builds it, so the two platforms
 * cannot drift into describing the same corruption class two different ways.
 */
    public function testWindowsPrintsTheSameRefusalLinuxPrints(): void
    {
        $windows = (string) $this->windowsPreflight(4)->inspect('Z:/windb2')?->message;
        $linux = (string) $this->preflight('cifs')->inspect('/srv/appdata/databases')?->message;

        foreach (['Windows file share', 'db_dir under global_config', 'TABULARR_DATA_DIR', 'a disk in this computer'] as $needle) {
            self::assertStringContainsString($needle, $windows, 'Windows refusal is missing: ' . $needle);
            self::assertStringContainsString($needle, $linux, 'Linux refusal is missing: ' . $needle);
        }

        self::assertSame(
            str_replace('Z:\\windb2', 'DIR', str_replace('smb', 'TYPE', $windows)),
            str_replace('/srv/appdata/databases', 'DIR', str_replace('cifs', 'TYPE', $linux)),
            'The two platforms print different refusals for the same corruption class.',
        );
    }

    /**
 * The case that was still a bare HTTP 500 after the UNC half was fixed: a network drive
 * the signed-in user mapped, which the service (LocalSystem) does not have at all.
 * Measured on a lab guest. `Z:` resolved to `smb` for the user and to
 * DRIVE_NO_ROOT_DIR for the service, so nothing refused and the app started on a
 * database directory that could not exist.
 */
    public function testADriveTheServiceCannotSeeIsRefusedWithItsOwnMessage(): void
    {
        // 1 = DRIVE_NO_ROOT_DIR.
        $finding = $this->windowsPreflight(1)->inspect('Z:/windb2');

        self::assertNotNull($finding, 'A drive the process does not have was allowed through.');
        self::assertTrue($finding->refuses);

        // Its own message, because its fix is not the SMB one: the drive is not merely the
        // wrong kind of storage, it does not exist for this account.
        self::assertStringContainsString('drive letter', $finding->message);
        self::assertStringContainsString('runs outside your sign-in', $finding->message);
        self::assertStringContainsString('db_dir under global_config', $finding->message);
        self::assertStringContainsString('\\\\server\\share', $finding->message);
        self::assertStringContainsString('The database folder Z:\\windb2 is on', $finding->message);
    }

    public function testAnOrdinaryLocalWindowsDriveIsNotRefused(): void
    {
        // 3 = DRIVE_FIXED, which is every normal install.
        self::assertNull(
            $this->windowsPreflight(3)->inspect('C:/ProgramData/Tabularr/databases'),
            'A local Windows drive must boot without comment.',
        );
    }

    /**
 * The degradation, stated as a test: with no FFI a mapped drive cannot be classified,
 * and an unclassifiable drive boots. A gate that guessed would turn one silent hang
 * into a Windows install refusing to start on a machine it could not identify.
 */
    public function testAMappedDriveBootsWhenWindowsCannotBeAsked(): void
    {
        self::assertNull($this->windowsPreflight(null)->inspect('Z:/windb2'));
    }

    // The database file's old name

    /** @return iterable<string, array{list<string>, bool}> */
    public static function databaseFiles(): iterable
    {
        yield 'the old file alone' => [[DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE], true];
        yield 'the new file alone' => [[MainDatabase::DEFAULT_FILE_NAME], false];
        yield 'both files' => [[DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE, MainDatabase::DEFAULT_FILE_NAME], false];
        yield 'neither file' => [[], false];
    }

    /** @param list<string> $files */
    #[DataProvider('databaseFiles')]
    public function testOnlyTheOldFileAloneIsRefused(array $files, bool $refused): void
    {
        $directory = $this->databaseDirectory($files);

        $refusal = (new DatabaseDirectoryPreflight())->renamedDatabase($directory, MainDatabase::DEFAULT_FILE_NAME);

        self::assertSame($refused, $refusal !== null);
        sort($files);
        self::assertSame($files, $this->filesIn($directory), 'The check created or removed a file.');
    }

    public function testTheRefusalNamesTheDirectoryBothFilesAndTheCompanionFiles(): void
    {
        $directory = $this->databaseDirectory([DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE]);

        $refusal = (string) (new DatabaseDirectoryPreflight())->renamedDatabase($directory, MainDatabase::DEFAULT_FILE_NAME);

        self::assertStringContainsString(PathNormalizer::forDisplay($directory), $refusal);
        self::assertStringContainsString('rename media_library.db to tabularr.db', $refusal);
        self::assertStringContainsString('-wal and -shm', $refusal);
        self::assertSame(
            str_replace(' ' . PathNormalizer::forDisplay($directory), '', $refusal),
            DatabaseDirectoryPreflight::renamedDatabaseWithoutFolder(),
            'A visitor on another computer reads the same without the folder.',
        );
    }

    /** A file name from the define is the operator's choice, so the old file beside it is no reason to stop. */
    public function testADefinedFileNameIsNotRefused(): void
    {
        $directory = $this->databaseDirectory([DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE]);

        self::assertNull((new DatabaseDirectoryPreflight())->renamedDatabase($directory, 'custom.db'));
    }

    public function testAnExplicitDatabasePathIsNotRefused(): void
    {
        $directory = $this->databaseDirectory([DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE]);
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE . '=' . $directory . '/elsewhere.db');

        self::assertNull((new DatabaseDirectoryPreflight())->renamedDatabase($directory, MainDatabase::DEFAULT_FILE_NAME));
    }

    /** The pre-container form reads `db_dir` from the config file, as the boot does. */
    public function testTheConfigFileFormReadsTheDatabaseDirectory(): void
    {
        $directory = $this->databaseDirectory([DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE]);
        $configPath = $this->createTemporaryDirectory('preflight-config') . '/config.json';
        file_put_contents($configPath, json_encode(['global_config' => ['db_dir' => $directory]], JSON_THROW_ON_ERROR));

        $refusal = (new DatabaseDirectoryPreflight())->renamedDatabaseForConfigFile($configPath);

        self::assertNotNull($refusal);
        self::assertStringContainsString(PathNormalizer::forDisplay($directory), $refusal);
    }

    /** @param list<string> $files */
    private function databaseDirectory(array $files): string
    {
        $directory = $this->createTemporaryDirectory('preflight-databases');
        foreach ($files as $file) {
            file_put_contents($directory . '/' . $file, 'x');
        }

        return $directory;
    }

    /** @return list<string> The file names, sorted. */
    private function filesIn(string $directory): array
    {
        $files = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        sort($files);

        return $files;
    }
}
