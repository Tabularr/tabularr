<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Tasks;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\GuardsTemporaryTransfers;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies that task transfer guards refuse unsafe paths before an engine can move bytes. */
final class GuardsTemporaryTransfersTest extends TestCase
{
    use GuardsTemporaryTransfers;
    use CreatesTemporaryDirectories;

    /** @param 'move'|'copy'|'rename' $method */
    #[DataProvider('transferMethods')]
    public function testAnOutsideOperandNeverReachesTheEngine(string $method, bool $outsideSource): void
    {
        $inside = $this->createTemporaryFile('transfer-guard', 'inside.mkv');
        $outside = dirname(sys_get_temp_dir()) . '/task-transfer-outside.mkv';
        $engine = $this->createMock(FileTransfer::class);
        $engine->expects(self::never())->method($method);
        $guarded = $this->temporaryTransfer($engine);
        $source = $outsideSource ? $outside : $inside;
        $destination = $outsideSource ? $inside : $outside;
        $result = $method === 'rename' ? $guarded->rename($source, $destination)
            : $guarded->$method($source, $destination, TransferOptions::labeled('test'));
        self::assertTrue($result->isFileSystemFailure());
        self::assertFileExists($inside);
    }

    /** @return iterable<string, array{'move'|'copy'|'rename', bool}> */
    public static function transferMethods(): iterable
    {
        foreach (['move', 'copy', 'rename'] as $method) {
            yield $method . ' source' => [$method, true];
            yield $method . ' destination' => [$method, false];
        }
    }

    public function testATemporaryRenameUsesTheRealEngine(): void
    {
        $source = $this->createTemporaryFile('transfer-guard', 'source.mkv');
        file_put_contents($source, 'original');
        $destination = dirname($source) . '/destination.mkv';
        $result = $this->temporaryTransfer(FileTransferFactory::sameDevice())->rename($source, $destination);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('original', file_get_contents($destination));
        self::assertFileDoesNotExist($source);
    }

    public function testTheGuardedTransferSaysAFileWaitingInAHiddenFolderIsThere(): void
    {
        $root = $this->createTemporaryDirectory('transfer-guard');
        mkdir($root . '/.tabularr-rename');
        $waiting = $root . '/.tabularr-rename/Show - S01E01.mkv';
        file_put_contents($waiting, 'video');
        $guarded = $this->guardedTransfer($root, FileTransferFactory::sameDevice());

        self::assertTrue($guarded->isThere($waiting));
        self::assertFalse($guarded->isThere(dirname($waiting) . '/Show - S01E02.mkv'));
    }
}
