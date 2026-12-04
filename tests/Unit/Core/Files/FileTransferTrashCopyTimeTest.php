<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TransferOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A copy in the trash keeps the modified time of the file it was made from, and a file that comes
 * back from the trash keeps the time of its copy, whatever options the caller passed.
 *
 * A move to a trash on another disk is a copy, and a copy is dated to the moment it is made unless
 * the engine carries the time across. A file with no row of its own, such as an NFO file or a
 * picture, has nothing else that records its time, so without this it comes back from the trash
 * dated to its move there.
 */
final class FileTransferTrashCopyTimeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int MADE_AT = 1_700_000_000;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('trash-copy-time') . '/trash-copy-time';
        mkdir($this->root . '/library', 0777, true);
        mkdir($this->root . '/trash', 0777, true);
    }

    /** @return iterable<string, array{string}> */
    public static function fileNames(): iterable
    {
        yield 'a video' => ['Show - S01E01.mkv'];
        yield 'a subtitle' => ['Show - S01E01.en.srt'];
        yield 'an NFO file' => ['Show - S01E01.nfo'];
        yield 'a picture' => ['Show - S01E01-thumb.jpg'];
    }

    #[DataProvider('fileNames')]
    public function testAMoveToATrashOnAnotherDiskKeepsTheTimeAndSoDoesTheMoveBack(string $name): void
    {
        $file = $this->root . '/library/' . $name;
        $copy = $this->root . '/trash/' . $name . '.trashed';
        file_put_contents($file, 'the bytes of ' . $name);
        touch($file, self::MADE_AT);
        $transfer = FileTransferFactory::crossDevice();

        $moved = $transfer->move($file, $copy, TransferOptions::labeled('archive-original'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        clearstatcache();
        self::assertSame(self::MADE_AT, filemtime($copy), 'the copy in the trash keeps the time of the file');

        $back = $transfer->move($copy, $file, TransferOptions::labeled('put back'));

        self::assertTrue($back->isSuccess(), $back->getMessage());
        clearstatcache();
        self::assertSame(self::MADE_AT, filemtime($file), 'the file that came back keeps the time it had');
        self::assertSame('the bytes of ' . $name, file_get_contents($file));
        self::assertSame(strlen('the bytes of ' . $name), filesize($file));
    }

    /** A backup copy, whose file stays in the library, is a copy on every disk, and keeps the time too. */
    public function testABackupCopyInTheTrashKeepsTheTime(): void
    {
        $file = $this->root . '/library/Show - S01E01.en.srt';
        $copy = $this->root . '/trash/Show - S01E01.en.ORIGINAL.srt.trashed';
        file_put_contents($file, 'the cues');
        touch($file, self::MADE_AT);

        $copied = FileTransferFactory::sameDevice()->copy($file, $copy, TransferOptions::labeled('backup'));

        self::assertTrue($copied->isSuccess(), $copied->getMessage());
        clearstatcache();
        self::assertSame(self::MADE_AT, filemtime($copy));
        self::assertSame(self::MADE_AT, filemtime($file));
    }

    /** A copy that is no trash copy is a new file, which is dated to the moment it was made. */
    public function testACopyOutsideTheTrashIsDatedToItsCopy(): void
    {
        $file = $this->root . '/library/Show - S01E01.mkv';
        $copy = $this->root . '/trash/Show - S01E01.mkv';
        file_put_contents($file, 'the bytes');
        touch($file, self::MADE_AT);

        $moved = FileTransferFactory::crossDevice()->move($file, $copy, TransferOptions::labeled('install'));

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        clearstatcache();
        self::assertGreaterThan(self::MADE_AT, filemtime($copy));
    }
}
