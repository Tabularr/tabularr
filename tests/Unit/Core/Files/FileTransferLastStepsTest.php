<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the end of a move between disks: the copy goes into place without replacing a file that
 * arrived meanwhile, it is synced, the source is asked again, and a failed delete undoes the copy
 * only while the source is provably there.
 */
final class FileTransferLastStepsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testASourceThatIsGoneWhenItsDeleteFailsLeavesTheMoveStanding(): void
    {
        [$source, $destination] = $this->pair('gone-source');
        $ledger = new FakeTempFileRegistry();
        $transfer = FileTransferFactory::scriptedSource($ledger, removeSource: static function (string $path): bool {
            unlink($path);

            return false;
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([false, 'source bytes'], [file_exists($source), (string) @file_get_contents($destination)]);
    }

    public function testASourceThatStaysWhenItsDeleteFailsUndoesTheCopy(): void
    {
        [$source, $destination] = $this->pair('staying-source');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), removeSource: static fn(string $path): bool => false);

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertStringContainsString('the move was undone', $result->getMessage());
        self::assertSame([true, 'source bytes', false], [$result->isFailure(), (string) file_get_contents($source), file_exists($destination)]);
    }

    public function testASourceWhoseFolderNoLongerAnswersKeepsTheCopy(): void
    {
        [$source, $destination] = $this->pair('silent-source');
        $moved = dirname($source) . '-elsewhere';
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), removeSource: static function (string $path) use ($moved): bool {
            rename(dirname($path), $moved);

            return false;
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('kept', $result->getMessage());
        self::assertSame('source bytes', (string) @file_get_contents($destination));
    }

    public function testAFileThatArrivesDuringTheCopyIsNotReplaced(): void
    {
        [$source, $destination] = $this->pair('late-arrival');
        $ledger = new FakeTempFileRegistry();
        $transfer = FileTransferFactory::scriptedSource($ledger, chunkWriter: static function ($handle, string $chunk) use ($destination): int|false {
            if (!file_exists($destination)) {
                file_put_contents($destination, 'their file');
            }

            return fwrite($handle, $chunk);
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertStringContainsString('arrived', $result->getMessage());
        self::assertSame(
            [true, 'source bytes', 'their file', false, []],
            [$result->isFailure(), (string) file_get_contents($source), (string) file_get_contents($destination),
                is_dir(TempDirectoryNames::outputTempDirectoryFor(dirname($destination))), array_values(array_diff($ledger->remembered, $ledger->forgotten))],
        );
    }

    public function testAFileThatArrivesDuringAnOverwritingCopyIsReplaced(): void
    {
        [$source, $destination] = $this->pair('late-arrival-overwrite');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), chunkWriter: static function ($handle, string $chunk) use ($destination): int|false {
            if (!file_exists($destination)) {
                file_put_contents($destination, 'their file');
            }

            return fwrite($handle, $chunk);
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move')->overwriting());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([false, 'source bytes'], [file_exists($source), (string) file_get_contents($destination)]);
    }

    public function testAnEditOfTheSameSizeDuringTheCopyIsCopiedAgain(): void
    {
        [$source, $destination] = $this->pair('same-size-edit');
        $edited = false;
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), chunkWriter: static function ($handle, string $chunk) use ($source, &$edited): int|false {
            if (!$edited) {
                $edited = true;
                file_put_contents($source, 'SOURCE BYTES');
                touch($source, time() + 60);
            }

            return fwrite($handle, $chunk);
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([false, 'SOURCE BYTES'], [file_exists($source), (string) file_get_contents($destination)]);
    }

    public function testTheCopyIsSyncedInPlaceBeforeTheSourceGoes(): void
    {
        [$source, $destination] = $this->pair('sync-order');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry());

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['sync:destination.mkv', 'remove:source.mkv'], $transfer->steps);
    }

    public function testACopyThatWillNotSyncLeavesTheSourceAsTheFileOfRecord(): void
    {
        [$source, $destination] = $this->pair('failed-sync');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), syncPlaced: static fn(string $path): string => 'Input/output error');

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertStringContainsString('Input/output error', $result->getMessage());
        self::assertSame([true, 'source bytes', false, ['sync:destination.mkv']], [$result->isFailure(), (string) file_get_contents($source), file_exists($destination), $transfer->steps]);
    }

    public function testASourceEditedAfterItsCopyIsKept(): void
    {
        [$source, $destination] = $this->pair('late-edit');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry(), syncPlaced: static function (string $path) use ($source): ?string {
            file_put_contents($source, 'SOURCE BYTES');
            touch($source, time() + 60);

            return null;
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertStringContainsString('changed', $result->getMessage());
        self::assertSame([true, 'SOURCE BYTES', false], [$result->isFailure(), (string) file_get_contents($source), file_exists($destination)]);
    }

    public function testACopyLeavesItsSourceAloneAndIsSynced(): void
    {
        [$source, $destination] = $this->pair('copy-sync');
        $transfer = FileTransferFactory::scriptedSource(new FakeTempFileRegistry());

        $result = $transfer->copy($source, $destination, TransferOptions::labeled('copy'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([true, 'source bytes', ['sync:destination.mkv']], [is_file($source), (string) file_get_contents($destination), $transfer->steps]);
    }

    /** @return array{string, string} */
    private function pair(string $name): array
    {
        $root = $this->createTemporaryDirectory('transfer-last-' . $name);
        mkdir($root . '/from');
        mkdir($root . '/to');
        $source = $root . '/from/source.mkv';
        file_put_contents($source, 'source bytes');

        return [$source, $root . '/to/destination.mkv'];
    }
}
