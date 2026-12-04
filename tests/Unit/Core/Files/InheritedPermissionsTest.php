<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileTransfer;
use App\Core\Files\PermissionState;
use App\Core\Files\TransferOptions;
use App\Core\Files\TransferReport;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The permissions what the app writes outside the data root takes from its folder, driven
 * through {@see FileTransfer}, which is the only caller of
 * {@see \App\Core\Files\InheritedPermissions}.
 *
 * The host's permissions are a {@see FakeFilePermissions} with Linux's rules: a service with
 * umask 0027 creates `0750` folders and `0640` files, only an owner may change a mode, and a
 * group may only be set to one the process holds. Without the rule every case below ends at
 * those umask values, which is what the other members of a library's group cannot change.
 */
final class InheritedPermissionsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /** The account the media belongs to. */
    private const int SONARR = 1001;

    /** The group every app that touches the media shares. */
    private const int MEDIA = 1500;

    private FakeFilePermissions $permissions;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('inherited-permissions');
        $this->permissions = (new FakeFilePermissions(heldGroups: [self::MEDIA]))
            ->name(self::SONARR, 'sonarr', 'sonarr')
            ->name(self::MEDIA, 'media', 'media');
    }

    // A group-shared 2775 library

    /** Every folder the app creates in a group-shared library is `2775` in the library's group. */
    public function testAFolderTheAppCreatesTakesItsParentsGroupAndMode(): void
    {
        $library = $this->library('shared', 02775, self::MEDIA);

        self::assertSucceeded($this->transfer()->createDirectory($library . '/Show/Season 01'));

        self::assertEquals(new PermissionState(02775, 900, self::MEDIA), $this->permissions->stateOf($library . '/Show'));
        self::assertEquals(new PermissionState(02775, 900, self::MEDIA), $this->permissions->stateOf($library . '/Show/Season 01'));
    }

    /** A copy is a new file, so it takes the folder's mode without the execute bits. */
    public function testACopyIntoAGroupSharedFolderIs0664InItsGroup(): void
    {
        $library = $this->library('shared', 02775, self::MEDIA);
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'movie.mkv');

        $report = $this->report($this->transfer()->copy($source, $library . '/movie.mkv', TransferOptions::labeled('copy-task')));

        self::assertSame('', $report->permissions);
        self::assertEquals(new PermissionState(0664, 900, self::MEDIA), $this->permissions->stateOf($library . '/movie.mkv'));
    }

    /**
     * A file the app wrote into `.tmp/` and now renames into place is new to the library, so
     * the rename settles it even though no byte moved.
     */
    public function testAFileTheAppWroteIsPlacedWithTheFoldersPermissions(): void
    {
        $library = $this->library('shared', 0775, self::MEDIA);
        mkdir($library . '/.tmp');
        $output = $this->fileIn($library . '/.tmp', 'episode.a1b2c3d4.srt');

        $this->report($this->transfer()->move($output, $library . '/episode.srt', TransferOptions::labeled('convert-subtitle')));

        self::assertEquals(new PermissionState(0664, 900, self::MEDIA), $this->permissions->stateOf($library . '/episode.srt'));
    }

    /** Bytes the app writes beside a library file land with the folder's group and mode. */
    public function testAFileTheAppWritesIsGroupSharedInAGroupSharedFolder(): void
    {
        $library = $this->library('shared', 02775, self::MEDIA);

        $report = $this->report($this->transfer()->writeFile($library . '/episode.srt', "1\n", TransferOptions::labeled('convert-subtitle')));

        self::assertSame('', $report->permissions);
        self::assertEquals(new PermissionState(0664, 900, self::MEDIA), $this->permissions->stateOf($library . '/episode.srt'));
    }

    /** A write over a file the app replaces keeps that file's mode and group. */
    public function testAWriteOverAFileKeepsTheModeAndGroupOfTheFileItReplaced(): void
    {
        $library = $this->library('rewrite', 02775, self::MEDIA);
        $subtitle = $this->fileIn($library, 'episode.srt');
        $this->permissions->set($subtitle, 0644, self::SONARR, self::MEDIA);

        $this->report($this->transfer()->writeFile($subtitle, "1\n", TransferOptions::labeled('trim-subtitle')->overwriting()));

        self::assertEquals(new PermissionState(0644, 900, self::MEDIA), $this->permissions->stateOf($subtitle));
    }

    /** A library file the app only renames keeps its own permissions, the way `mv` leaves them. */
    public function testALibraryFileThatIsOnlyRenamedKeepsItsOwnPermissions(): void
    {
        $library = $this->library('shared', 02775, self::MEDIA);
        $this->fileIn($library, 'Old Name.mkv');

        $this->report($this->transfer()->rename($library . '/Old Name.mkv', $library . '/New Name.mkv'));

        self::assertSame([], $this->permissions->changes);
    }

    // A private 0755 library

    /** A library only the service writes gets `0644` files and `0755` folders, readable by everyone. */
    public function testAPrivateFolderGives0644FilesAnd0755Folders(): void
    {
        $library = $this->library('private', 0755, 900, owner: 900);
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'movie.mkv');

        self::assertSucceeded($this->transfer()->createDirectory($library . '/Movie (2020)'));
        $this->report($this->transfer()->copy($source, $library . '/Movie (2020)/movie.mkv', TransferOptions::labeled('copy-task')));

        self::assertEquals(new PermissionState(0755, 900, 900), $this->permissions->stateOf($library . '/Movie (2020)'));
        self::assertEquals(new PermissionState(0644, 900, 900), $this->permissions->stateOf($library . '/Movie (2020)/movie.mkv'));
    }

    // A replaced file. The install swap's own cases are in FileTransferInstallNewVersionTest.

    /** An overwrite in place inherits from the file it overwrote. */
    public function testAnOverwriteKeepsTheModeAndGroupOfTheFileItOverwrote(): void
    {
        $library = $this->library('overwrite', 0775, self::MEDIA);
        $destination = $this->fileIn($library, 'subtitle.srt');
        $this->permissions->set($destination, 0644, self::SONARR, self::MEDIA);
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'subtitle.srt');

        $this->report($this->transfer(sameDevice: false)->move($source, $destination, TransferOptions::labeled('upload')->overwriting()));

        self::assertEquals(new PermissionState(0644, 900, self::MEDIA), $this->permissions->stateOf($destination));
    }

    // What cannot be set, and where the rule does not reach

    /**
     * A group the service does not hold cannot be set. The file lands, and the report and its
     * log line say which group it could not take.
     */
    public function testAGroupTheAccountCannotSetIsNamedAndTheFileStillLands(): void
    {
        $this->permissions = (new FakeFilePermissions())->name(self::MEDIA, 'media', 'media');
        $library = $this->library('not-a-member', 0777, self::MEDIA);
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'movie.mkv');

        $report = $this->report($this->transfer()->copy($source, $library . '/movie.mkv', TransferOptions::labeled('copy-task')));

        self::assertFileExists($library . '/movie.mkv');
        self::assertStringContainsString('Could not set the group of ' . $library . '/movie.mkv to media: Operation not permitted.', $report->permissions);
        self::assertStringContainsString($report->permissions, $report->describe($source, $library . '/movie.mkv'));
        self::assertSame(0666, $this->permissions->stateOf($library . '/movie.mkv')?->mode, 'The mode still takes.');
    }

    /** A folder whose group cannot be set is still created, and the outcome says so. */
    public function testAFolderWhoseGroupCannotBeSetIsStillCreated(): void
    {
        $this->permissions = (new FakeFilePermissions())->name(self::MEDIA, 'media', 'media');
        $library = $this->library('folder-not-a-member', 0777, self::MEDIA);

        $created = $this->transfer()->createDirectory($library . '/Show');

        self::assertTrue($created->isSuccess());
        self::assertDirectoryExists($library . '/Show');
        self::assertStringContainsString('Could not set the group of ' . $library . '/Show to media', $created->getMessage());
    }

    /** The data root keeps the service's umask, because the database and the credentials live there. */
    public function testTheDataRootKeepsTheServicesUmask(): void
    {
        $dataRoot = $this->library('data-root', 0777, self::MEDIA);
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'export.zip');
        $transfer = FileTransferFactory::withPermissions($this->permissions, false, $dataRoot);

        self::assertSucceeded($transfer->createDirectory($dataRoot . '/backups'));
        $this->report($transfer->copy($source, $dataRoot . '/backups/export.zip', TransferOptions::labeled('backup')));

        self::assertSame([], $this->permissions->changes);
    }

    /** A host without POSIX permissions has nothing to set. */
    public function testAHostWithoutPermissionsSetsNothing(): void
    {
        $library = $this->library('windows', 02775, self::MEDIA);
        $this->permissions->supported = false;
        $source = $this->fileIn($this->createTemporaryDirectory('inherited-source'), 'movie.mkv');

        self::assertSucceeded($this->transfer()->createDirectory($library . '/Show'));
        $this->report($this->transfer()->copy($source, $library . '/Show/movie.mkv', TransferOptions::labeled('copy-task')));

        self::assertSame([], $this->permissions->changes);
    }

    /** What the app wrote is told apart from what a person put in a library by where it sits. */
    public function testAFileIsAppWrittenInsideATempFolderOrTheDataRoot(): void
    {
        $rule = FileTransferFactory::inheritedPermissions($this->permissions, '/var/lib/tabularr');

        self::assertTrue($rule->isAppWritten('/media/tv/Show/.tmp/Episode.a1b2c3d4.mkv'));
        self::assertTrue($rule->isAppWritten('/var/lib/tabularr/runtime/upload.part'));
        self::assertFalse($rule->isAppWritten('/media/tv/Show/Episode.mkv'));
        self::assertFalse($rule->isAppWritten('/media/tv/tmp/Episode.mkv'), 'A folder the user named tmp is theirs.');
    }

    /** The rule is the only thing that knows the data root is exempt, so it says so for a replacement too. */
    public function testNoStateIsKeptForAFileUnderTheDataRoot(): void
    {
        $dataRoot = $this->library('data-root-replace', 0750, 900, owner: 900);
        $file = $this->fileIn($dataRoot, 'config.json');
        $rule = FileTransferFactory::inheritedPermissions($this->permissions, $dataRoot);

        self::assertNull($rule->stateToKeep($file));
    }

    private function transfer(bool $sameDevice = true): FileTransfer
    {
        return FileTransferFactory::withPermissions($this->permissions, $sameDevice);
    }

    /** A real folder with the given POSIX permissions. */
    private function library(string $name, int $mode, int $gid, int $owner = self::SONARR): string
    {
        $path = $this->root . '/' . $name;
        mkdir($path);
        $this->permissions->set($path, $mode, $owner, $gid);

        return $path;
    }

    private function fileIn(string $directory, string $name): string
    {
        $path = $directory . '/' . $name;
        file_put_contents($path, 'media bytes for ' . $name);

        return $path;
    }

    /** @param \App\Core\Models\Result<TransferReport> $result */
    private function report(\App\Core\Models\Result $result): TransferReport
    {
        return self::assertSucceeded($result);
    }
}
