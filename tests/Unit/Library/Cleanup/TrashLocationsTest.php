<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\InProcessPathAnswerPoller;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\VolumeIdentity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\TrashLocations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

final class TrashLocationsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private function locations(
        string $configured,
        string $library,
        ?DirectoryWriteAccess $access = null,
        ?PathAnswerPoller $poller = null,
        ?ConfiguredMounts $mounts = null,
        ?VolumeIdentity $volumes = null,
    ): TrashLocations {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($configured);
        return new TrashLocations($config, FixedLibraryRegistry::of([
            new Library('tv', 'TV', '', [new LibraryPath($library . '/', 'series', 1, null, false)]),
            new Library('nested', 'Nested', '', [new LibraryPath($library . '/Nested', 'series', 1, null, false)]),
            new Library('work', 'Work', '', [new LibraryPath($library . '/Work', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]), $access ?? FixedDirectoryWriteAccess::allWritable(), $poller ?? new InProcessPathAnswerPoller(), new \App\Library\Cleanup\TrashRootJudgment($mounts ?? new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB), $volumes ?? new VolumeIdentity()));
    }

    public function testMostSpecificRootsAndConfiguredPrecedence(): void
    {
        $library = $this->createTemporaryDirectory('trash-locations');
        mkdir($library . '/Nested');
        mkdir($library . '/Work');
        $loose = $this->createTemporaryDirectory('loose');
        $locations = $this->locations('', $library);
        foreach ([
            $library . '/Show/a.mkv' => $library . '/.trash',
            $library . '/Nested/Show/a.mkv' => $library . '/Nested/.trash',
            $library . '/Work/a.mkv' => $library . '/Work/.trash',
            $loose . '/a.mkv' => $loose . '/.trash',
        ] as $path => $expected) {
            $result = $locations->rootFor($path);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, $result->getValue());
            self::assertDirectoryDoesNotExist($expected);
        }
        $configured = $this->createTemporaryDirectory('configured');
        $result = $this->locations($configured . '/', $library)->rootFor($library . '/Nested/a.mkv');
        self::assertTrue($result->isSuccess());
        self::assertSame($configured, $result->getValue());
    }

    /** The folder rootFor() reads is named without the disk, so a share that is gone answers too. */
    public function testTheDecidingFolderIsTheOneRootForReads(): void
    {
        $library = '//nas.invalid/media';
        $locations = $this->locations('', $library);

        self::assertSame($library . '/Nested', $locations->folderFor($library . '/Nested/Show/a.mkv'));
        self::assertSame($library, $locations->folderFor($library . '/Show/a.mkv'));
        self::assertSame('/loose/Show', $locations->folderFor('/loose/Show/a.mkv'));
        self::assertSame('//nas.invalid/trash', $this->locations('//nas.invalid/trash/', $library)->folderFor($library . '/Show/a.mkv'));
    }

    public function testARootIsClaimedByTheConfiguredDirectoryOrAFolderThatHoldsIt(): void
    {
        $library = '/srv/media/TV';
        $locations = $this->locations('', $library);
        $configured = $this->locations('/srv/trash', $library);

        self::assertSame([true, true, true, false, false], [
            $locations->isClaimed($library . '/.trash'),
            $locations->isClaimed($library . '/Show/.trash'),
            $locations->isClaimed($library . '/Work/.trash'),
            $locations->isClaimed('/srv/media/Deleted Library/.trash'),
            $locations->isClaimed('/srv/trash'),
        ]);
        self::assertSame([true, true, false], [
            $configured->isClaimed('/srv/trash'),
            $configured->isClaimed('/srv/trash/ConvertToMp4'),
            $configured->isClaimed('/srv/elsewhere/.trash'),
        ]);
    }

    /**
     * Gone needs the storage to answer. An unclaimed root whose nearest existing parent holds
     * something is gone. One whose nearest parent is empty, as an unmounted mount point is,
     * stays offline, and so does any claimed root and any root with no recorded volume.
     */
    public function testARootIsGoneOnlyWhenNothingNamesItAndItsStorageAnswers(): void
    {
        $base = $this->createTemporaryDirectory('trash-gone');
        $library = $base . '/Kept';
        mkdir($library);
        mkdir($library . '/Nested');
        mkdir($library . '/Work');
        $locations = $this->locations('', $library);
        $empty = $this->createTemporaryDirectory('trash-unmounted');

        $volume = self::volumeOf($base);

        self::assertSame([true, false, false, false], [
            $locations->isGone($base . '/Deleted Library/.trash', $volume),
            $locations->isGone($empty . '/Share Library/.trash', self::volumeOf($empty)),
            $locations->isGone($library . '/Gone Show/.trash', $volume),
            $locations->isGone($base . '/Deleted Library/.trash'),
        ]);
    }

    /**
     * A share fstab mounts and that is not mounted is never gone, whatever its mount point
     * holds, because files written while nothing was mounted there say nothing about the share.
     */
    public function testARootOnAnUnmountedFstabShareIsNeverGone(): void
    {
        $share = $this->createTemporaryDirectory('trash-fstab');
        file_put_contents($share . '/written-while-unmounted.txt', 'x');
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "# a comment
//nas/media " . $share . " cifs soft 0 0
");
        $unmounted = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($unmounted, "/dev/sda1 / ext4 rw 0 0
");
        $mounted = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($mounted, "/dev/sda1 / ext4 rw 0 0
//nas/media " . $share . " cifs rw 0 0
");
        $elsewhere = $this->createTemporaryDirectory('trash-library');

        $volume = self::volumeOf($share);

        self::assertSame([false, true], [
            $this->locations('', $elsewhere, mounts: new ConfiguredMounts($fstab, $unmounted))->isGone($share . '/Deleted Library/.trash', $volume),
            $this->locations('', $elsewhere, mounts: new ConfiguredMounts($fstab, $mounted))->isGone($share . '/Deleted Library/.trash', $volume),
        ]);
    }

    /**
     * A library still configured under the same folder and missing says the storage there is
     * not all present, as when a share that held several libraries is unmounted.
     */
    public function testAMissingConfiguredFolderBesideTheRootKeepsItOffline(): void
    {
        $share = $this->createTemporaryDirectory('trash-siblings');
        file_put_contents($share . '/stray.txt', 'x');
        $locations = $this->locations('', $share . '/Kept Library');

        $volume = self::volumeOf($share);

        self::assertFalse($locations->isGone($share . '/Deleted Library/.trash', $volume));
        mkdir($share . '/Kept Library');
        mkdir($share . '/Kept Library/Nested');
        mkdir($share . '/Kept Library/Work');
        self::assertTrue($locations->isGone($share . '/Deleted Library/.trash', $volume));
    }

    /** The volume `$folder` is on, or a skip where this filesystem names none. */
    private static function volumeOf(string $folder): string
    {
        $volume = (new VolumeIdentity())->of($folder);
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }

        return $volume;
    }

    public function testARootAnswersUnlessItsStorageIsSilent(): void
    {
        $root = $this->createTemporaryDirectory('trash-silent');
        $poller = new HeldPathAnswerPoller();
        $locations = $this->locations('', $root, poller: $poller);

        self::assertSame(PathAnswer::Answered, $locations->answerOf($root . '/.trash'));
        $poller->hold($root . '/.trash');
        self::assertSame(PathAnswer::Silent, $locations->answerOf($root . '/.trash'));
    }

    public function testARootStillAnswersOnlyWhileItsFolderIsThere(): void
    {
        $root = $this->createTemporaryDirectory('trash-answers');
        $locations = $this->locations('', $root);

        self::assertTrue($locations->stillAnswers($root));
        rmdir($root);
        self::assertFalse($locations->stillAnswers($root));
    }

    public function testMissingAndUnwritableRootsNeverGainADirectory(): void
    {
        $library = $this->createTemporaryDirectory('trash-locations');
        $missing = $library . '/offline';
        $result = $this->locations($missing, $library)->rootFor($library . '/a.mkv');
        self::assertTrue($result->isFailure());
        self::assertSame('The trash folder does not exist: ' . $missing
            . '. Nothing can be moved to the trash until it is back. Reconnect the drive, or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.', $result->getMessage());
        self::assertDirectoryDoesNotExist($missing);
        $result = $this->locations('', $missing)->rootFor($missing . '/a.mkv');
        self::assertTrue($result->isFailure());
        self::assertSame('The library folder ' . $missing . ' is not reachable, so its trash cannot be used.', $result->getMessage());
        self::assertDirectoryDoesNotExist($missing);
        $result = $this->locations('', $library, FixedDirectoryWriteAccess::refusing([$library => 'Permission denied']))->rootFor($library . '/a.mkv');
        self::assertTrue($result->isFailure());
        self::assertSame('The trash folder in ' . $library . ' cannot be written: Permission denied. Check ownership and permissions on it, or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.', $result->getMessage());
        self::assertDirectoryDoesNotExist($library . '/.trash');
        $result = $this->locations($library, $library, FixedDirectoryWriteAccess::refusing([$library => 'Permission denied']))->rootFor($library . '/a.mkv');
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The trash folder cannot be written: ' . $library . ': Permission denied.', $result->getMessage());
    }

    /**
     * The trash folder's sentence gives the advice of its reason: a read-only drive is made
     * writable, a full one has space freed, and a folder whose owner or permissions refuse has them
     * checked, each with another trash folder as the other way out.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTrashFolders(): iterable
    {
        yield 'a read-only drive' => ['Read-only file system', 'Make the drive writable, or choose another trash folder on ' . NameMark::of(SettingsPath::Trash->value) . '.'];
        yield 'a full drive' => ['No space left on device', 'Free some space on the disk that holds it, or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.'];
        yield 'permissions that refuse' => ['Permission denied', 'Check ownership and permissions on it, or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTrashFolders')]
    public function testARefusedTrashFolderIsGivenTheAdviceOfItsReason(string $reason, string $advice): void
    {
        $library = $this->createTemporaryDirectory('trash-locations');

        $configured = $this->locations($library, $library, FixedDirectoryWriteAccess::refusing([$library => $reason]))->rootFor($library . '/a.mkv');
        $own = $this->locations('', $library, FixedDirectoryWriteAccess::refusing([$library => $reason]))->rootFor($library . '/a.mkv');

        self::assertTrue($configured->isFailure() && $own->isFailure());
        self::assertSame('The trash folder cannot be written: ' . $library . ': ' . $reason . '. Nothing can be moved to the trash until that is fixed. ' . $advice, $configured->getMessage());
        self::assertStringEndsWith(' cannot be written: ' . $reason . '. ' . $advice, $own->getMessage());
    }

    public function testExactEntriesAndWindowsRoots(): void
    {
        $library = $this->createTemporaryDirectory('trash-locations');
        mkdir($library . '/.trash/Task', 0777, true);
        $path = $library . '/.trash/Task/a.srt.trashed';
        file_put_contents($path, 'subtitle');
        $locations = $this->locations('', $library);
        self::assertSame($path, $locations->resolveEntry($path));
        self::assertNull($locations->resolveEntry('a.srt.trashed'));
        self::assertNull($locations->resolveEntry($library . '/a.srt'));
        self::assertNull($locations->resolveEntry($library . '/.trash/../a.srt'));
        self::assertSame('D:/Media/.trash', $locations->rootOf('D:\\Media\\.trash\\Task\\a.mkv.trashed'));
        self::assertSame('/media/.trash/x/.trash', $locations->rootOf('/media/.trash/x/.trash/a.mkv'));
        self::assertNull($locations->rootOf('D:/Media/.trash-old/a.mkv'));
        $configured = $this->locations($library . '/.trash', $library);
        self::assertSame($path, $configured->resolveEntry('Task/a.srt.trashed'));
        self::assertNull($configured->resolveEntry('../a.srt'));
    }

    public function testMeasurementIncludesExistingLibraryAndWorkRootsOnly(): void
    {
        $library = $this->createTemporaryDirectory('trash-locations');
        mkdir($library . '/.trash');
        mkdir($library . '/Work/.trash', 0777, true);
        self::assertSame([$library . '/.trash', $library . '/Work/.trash'], $this->locations('', $library)->measuredRoots());
        self::assertSame([$library], $this->locations($library, $library)->measuredRoots());
    }
    /**
     * The folders a trash lives in come from the configuration alone, so they can be asked
     * about on a share that does not answer: the configured directory, or every library and
     * work folder, whether or not its `.trash` exists.
     */
    public function testFoldersHoldingTrashOpenNothing(): void
    {
        $missing = '//192.0.2.1/media/Series';

        self::assertSame([$missing, $missing . '/Nested', $missing . '/Work'], $this->locations('', $missing)->foldersHoldingTrash());
        self::assertSame(['//192.0.2.1/media/Trash'], $this->locations('//192.0.2.1/media/Trash', $missing)->foldersHoldingTrash());
    }

    /** Trash records retain their configured root and reject traversal segments. */
    public function testRecordedPathsRejectTraversalAndAmbiguousBasenames(): void
    {
        $root = $this->createTemporaryDirectory('trash-records');
        $locations = $this->locations($root, $root . '/library');

        foreach (['', '../Task/a', './Task/a', 'Task/../a', 'Task/./a', 'a.trashed'] as $entry) {
            self::assertNull($locations->recordedPath($entry), $entry);
        }
        self::assertSame($root . '/Task/a.trashed', $locations->recordedPath('Task/a.trashed'));
        self::assertSame($root, $locations->rootOf($root . '/Task/a.trashed'));
        self::assertNull($locations->rootOf('relative/.trash/a.trashed'));
        self::assertNull($locations->rootOf($root . '/Task/../a.trashed'));
        self::assertNull($locations->rootOf($root . '/Task/./a.trashed'));
        self::assertNull($this->locations('', $root)->recordedPath('Task/a.trashed'));
    }

    /** A resolved trash record names an existing file within a recognized root. */
    public function testEntryResolutionRejectsDirectoriesMissingFilesAndFilesOutsideTrash(): void
    {
        $root = $this->createTemporaryDirectory('trash-resolve');
        mkdir($root . '/.trash/Task', 0777, true);
        file_put_contents($root . '/outside.txt', 'outside');
        $locations = $this->locations('', $root);

        self::assertNull($locations->resolveEntry($root . '/.trash/Task'));
        self::assertNull($locations->resolveEntry($root . '/.trash/Task/missing'));
        self::assertNull($locations->resolveEntry($root . '/outside.txt'));
        self::assertSame('D:/OfflineTrash', $this->locations('D:/OfflineTrash', $root)->rootOf('D:/OfflineTrash/Task/a'));
    }

}
