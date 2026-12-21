<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\WaitingFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The `.ignore` file of a folder a file waits in, which only such a folder gets and which goes with it. */
final class WaitingFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function folders(): iterable
    {
        yield 'a .tmp folder' => ['/media/Show/Season 01/.tmp', true];
        yield 'a .tmp folder on Windows' => ['C:\\media\\Show\\Season 01\\.tmp\\', true];
        yield 'a folder files trade names in' => ['/media/Show/Season 01/.0123abcd.trading-names', true];
        yield 'a folder named by eight digits, which no trade gives' => ['/media/Show/Season 01/.12345678.trading-names', false];
        yield 'a season folder' => ['/media/Show/Season 01', false];
        yield 'a folder inside a .tmp folder' => ['/media/Show/.tmp/pictures', false];
        yield 'a folder a person named tmp' => ['/media/Show/tmp', false];
    }

    #[DataProvider('folders')]
    public function testOnlyAFolderAFileWaitsInIsOne(string $folder, bool $waiting): void
    {
        self::assertSame($waiting, WaitingFolders::isWaitingFolder($folder));
    }

    public function testMarkWritesAnEmptyIgnoreFileOnceAndLeavesAnyOtherFolderAlone(): void
    {
        $root = $this->createTemporaryDirectory('waiting-folders');
        mkdir($root . '/.tmp');
        mkdir($root . '/Season 01');
        file_put_contents($root . '/.tmp/.ignore', 'a rule a person wrote');
        $transfer = FileTransferFactory::sameDevice();

        self::assertTrue($transfer->markWaitingFolder($root . '/.tmp'));
        self::assertFalse($transfer->markWaitingFolder($root . '/Season 01'));
        self::assertFalse($transfer->markWaitingFolder($root . '/Season 02/.tmp'));

        self::assertSame('a rule a person wrote', file_get_contents($root . '/.tmp/.ignore'), 'An .ignore file that is there is never written over.');
        self::assertFileDoesNotExist($root . '/Season 01/.ignore');
        self::assertDirectoryDoesNotExist($root . '/Season 02');
    }

    public function testRemoveTakesTheIgnoreFileAndTheFolderButKeepsAFolderThatHoldsAPersonsFile(): void
    {
        $root = $this->createTemporaryDirectory('waiting-folders');
        mkdir($root . '/.tmp');
        mkdir($root . '/.0123abcd.trading-names');
        mkdir($root . '/Season 01');
        $transfer = FileTransferFactory::sameDevice();
        $transfer->markWaitingFolder($root . '/.tmp');
        $transfer->markWaitingFolder($root . '/.0123abcd.trading-names');
        file_put_contents($root . '/.0123abcd.trading-names/notes.txt', 'mine');

        self::assertTrue($transfer->removeEmptyWaitingFolder($root . '/.tmp'));
        self::assertFalse($transfer->removeEmptyWaitingFolder($root . '/.0123abcd.trading-names'));
        self::assertFalse($transfer->removeEmptyWaitingFolder($root . '/Season 01'));

        self::assertDirectoryDoesNotExist($root . '/.tmp');
        self::assertFileExists($root . '/.0123abcd.trading-names/notes.txt');
        self::assertSame('', file_get_contents($root . '/.0123abcd.trading-names/.ignore'));
        self::assertDirectoryExists($root . '/Season 01');
    }
}
