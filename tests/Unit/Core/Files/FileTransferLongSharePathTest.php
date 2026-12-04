<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DeviceIdentity;
use App\Core\Files\TransferMethod;
use App\Core\Files\TransferOptions;
use App\Core\Files\TransferReport;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * Each entry point of the engine reaches a Windows share path past MAX_PATH, which PHP opens
 * only in the device spelling the scan uses. Before that spelling, every hop here failed at
 * its first guard, "source does not exist or is not a regular file".
 */
final class FileTransferLongSharePathTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    private string $local;

    protected function setUp(): void
    {
        $this->local = PathNormalizer::toUnix($this->createTemporaryDirectory('longshare-transfer'));
    }

    #[Group('long-share-path')]
    public function testAMoveOnOneShareRenamesALongPath(): void
    {
        $folder = $this->longShareFolder($this->local, self::longFolderName('a') . '/' . self::longFolderName('b'));
        $this->writeLocal('a', 'b', 'Movie.mkv', 'bytes');

        $moved = FileTransferFactory::measuringDevices()->move($folder . '/Movie.mkv', $folder . '/Renamed.mkv', TransferOptions::labeled('move'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertSame(TransferMethod::Rename, $this->report($moved->getValue())->method);
        self::assertSame(['bytes', false], [$this->readLocal('a', 'b', 'Renamed.mkv'), $this->localExists('a', 'b', 'Movie.mkv')]);
    }

    /** The staging file in the destination's `.tmp/` is longer than the destination, and opens too. */
    #[Group('long-share-path')]
    public function testACopyAcrossDevicesStagesVerifiesAndPlacesALongPath(): void
    {
        $source = $this->longShareFolder($this->local, self::longFolderName('a') . '/' . self::longFolderName('b'));
        $destination = $this->longShareFolder($this->local, self::longFolderName('c') . '/' . self::longFolderName('d'));
        $this->writeLocal('a', 'b', 'Movie.mkv', str_repeat('x', 70_000));

        $moved = FileTransferFactory::crossDevice()->move($source . '/Movie.mkv', $destination . '/Movie.mkv', TransferOptions::labeled('move'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertSame(TransferMethod::StreamCopy, $this->report($moved->getValue())->method);
        self::assertSame(str_repeat('x', 70_000), $this->readLocal('c', 'd', 'Movie.mkv'));
        self::assertFalse($this->localExists('a', 'b', 'Movie.mkv'), 'the source goes once the copy verified');
        self::assertDirectoryDoesNotExist($this->local . '/' . self::longFolderName('c') . '/' . self::longFolderName('d') . '/.tmp');
    }

    #[Group('long-share-path')]
    public function testARenameReachesALongPath(): void
    {
        $folder = $this->longShareFolder($this->local, self::longFolderName('a') . '/' . self::longFolderName('b'));
        $this->writeLocal('a', 'b', 'movie.srt', 'cue');

        $renamed = FileTransferFactory::measuringDevices()->rename($folder . '/movie.srt', $folder . '/Movie.en.srt');

        self::assertTrue($renamed->isSuccess(), $renamed->getMessage());
        self::assertSame('cue', $this->readLocal('a', 'b', 'Movie.en.srt'));
    }

    #[Group('long-share-path')]
    public function testAFolderAndAFileAreCreatedPastMaxPath(): void
    {
        $this->requireLongShareSpelling($this->local);
        $folder = $this->longShareFolder($this->local, self::longFolderName('a'));
        $transfer = FileTransferFactory::measuringDevices();

        $created = $transfer->createDirectory($folder . '/' . self::longFolderName('b') . '/Season 01');
        $written = $transfer->writeFile($folder . '/' . self::longFolderName('b') . '/Season 01/poster.txt', 'art', TransferOptions::labeled('write'));

        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame('art', (string) file_get_contents($this->local . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/Season 01/poster.txt'));
    }

    /** A folder past MAX_PATH reports the volume serial a short folder of the same share does. */
    #[Group('long-share-path')]
    public function testTheDeviceOfALongShareFolderIsTheShareVolume(): void
    {
        $long = $this->longShareFolder($this->local, self::longFolderName('a') . '/' . self::longFolderName('b'));
        mkdir($this->local . '/short');
        $this->writeLocal('a', 'b', 'Movie.mkv', 'bytes');

        $same = (new DeviceIdentity(FileTransferFactory::silentLogger(), FileTransferFactory::inheritedPermissions()))->sameDevice($long . '/Movie.mkv', $this->shareSpellingOf($this->local) . '/short');

        self::assertTrue($same);
    }

    /** A long folder whose nearest existing parent is short is created one folder at a time. */
    #[Group('long-share-path')]
    public function testDirectoryMakerCreatesALongShareFolderBelowAShortOne(): void
    {
        $this->requireLongShareSpelling($this->local);
        $share = $this->shareSpellingOf($this->local);
        $target = $share . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/Season 01';

        self::assertTrue((new DirectoryMaker())->make($target));
        self::assertDirectoryExists($this->local . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/Season 01');
    }

    private function report(mixed $value): TransferReport
    {
        self::assertInstanceOf(TransferReport::class, $value);

        return $value;
    }

    private function writeLocal(string $first, string $second, string $name, string $contents): void
    {
        file_put_contents($this->local . '/' . self::longFolderName($first) . '/' . self::longFolderName($second) . '/' . $name, $contents);
    }

    private function readLocal(string $first, string $second, string $name): string
    {
        return (string) file_get_contents($this->local . '/' . self::longFolderName($first) . '/' . self::longFolderName($second) . '/' . $name);
    }

    private function localExists(string $first, string $second, string $name): bool
    {
        return is_file($this->local . '/' . self::longFolderName($first) . '/' . self::longFolderName($second) . '/' . $name);
    }
}
