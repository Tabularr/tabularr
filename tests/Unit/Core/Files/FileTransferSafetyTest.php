<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferMethod;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins source preservation and staging cleanup when a streamed move fails. */
final class FileTransferSafetyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    #[DataProvider('copyFailures')]
    public function testFailedCopiesKeepTheSourceAndRemoveTheStagingDirectory(string $fault): void
    {
        $root = $this->createTemporaryDirectory('transfer-safety');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        file_put_contents($source, 'complete source');
        $ledger = new FakeTempFileRegistry();
        $observed = [];
        $transfer = $this->transfer($ledger, static function ($handle, string $chunk) use ($source, $destination, $fault, &$observed): int|false {
            $observed[] = [file_get_contents($source), file_exists($destination)];
            if ($fault === 'write') {
                fwrite($handle, 'partial');
                return false;
            }
            if ($fault === 'short') {
                return fwrite($handle, substr($chunk, 0, -1));
            }
            if ($fault === 'size') {
                fwrite($handle, substr($chunk, 0, -1));
                return strlen($chunk);
            }
            return fwrite($handle, str_repeat('x', strlen($chunk)));
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertSame(
            [true, 'complete source', false, false, []],
            [$result->isFailure(), file_get_contents($source), file_exists($destination),
                is_dir(TempDirectoryNames::outputTempDirectoryFor($root)), array_diff($ledger->remembered, $ledger->forgotten)],
        );
        self::assertSame(array_fill(0, 3, ['complete source', false]), $observed);
    }

    /** @return array<string, array{string}> */
    public static function copyFailures(): array
    {
        return ['partial write' => ['write'], 'short write' => ['short'], 'size mismatch' => ['size'], 'window mismatch' => ['windows']];
    }

    public function testFullHashFailureKeepsTheSourceAndRemovesStaging(): void
    {
        $root = $this->createTemporaryDirectory('transfer-full-hash-safety');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        file_put_contents($source, str_repeat('a', 40 * SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES));
        $ledger = new FakeTempFileRegistry();
        $transfer = $this->transfer($ledger, static function ($handle, string $chunk): int|false {
            if (ftell($handle) === 0) {
                $chunk[2 * SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES] = 'b';
            }
            return fwrite($handle, $chunk);
        });

        $result = $transfer->move($source, $destination, new TransferOptions(verifyFullHash: true));

        self::assertStringContainsString('full xxh128 digest', $result->getMessage());
        self::assertSame(
            [true, true, false, false, []],
            [$result->isFailure(), is_file($source), file_exists($destination),
                is_dir(TempDirectoryNames::outputTempDirectoryFor($root)), array_diff($ledger->remembered, $ledger->forgotten)],
        );
    }

    public function testAFailedFinalRenameDiscardsTheVerifiedStagingFile(): void
    {
        $root = $this->createTemporaryDirectory('transfer-swap');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        file_put_contents($source, 'verified bytes');
        $ledger = new FakeTempFileRegistry();
        $transfer = $this->transfer($ledger, static function ($handle, string $chunk) use ($destination): int|false {
            mkdir($destination);
            return fwrite($handle, $chunk);
        });

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move'));

        self::assertStringContainsString('could not be moved into place', $result->getMessage());
        self::assertSame(
            [true, 'verified bytes', true, false, []],
            [$result->isFailure(), file_get_contents($source), is_dir($destination),
                is_dir(TempDirectoryNames::outputTempDirectoryFor($root)), array_diff($ledger->remembered, $ledger->forgotten)],
        );
    }

    public function testAReadOnlyDestinationRefusesAnOverwriteBeforeStaging(): void
    {
        $root = $this->createTemporaryDirectory('transfer-refusal');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        file_put_contents($source, 'source bytes');
        file_put_contents($destination, 'existing bytes');
        $ledger = new FakeTempFileRegistry();
        $transfer = new FileTransfer(
            self::createStub(DeviceIdentity::class),
            self::createStub(MonotonicClock::class),
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            $ledger,
            FixedWritePolicy::readOnlyUnder([$destination]),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
        );

        $result = $transfer->move($source, $destination, TransferOptions::labeled('move')->overwriting());

        self::assertSame(
            [true, 'source bytes', 'existing bytes', [], false],
            [$result->isFailure(), file_get_contents($source), file_get_contents($destination), $ledger->remembered,
                is_dir(TempDirectoryNames::outputTempDirectoryFor($root))],
        );
    }

    public function testAnEmptyCrossDeviceMoveVerifiesAndRemovesTheSource(): void
    {
        $root = $this->createTemporaryDirectory('transfer-empty');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        file_put_contents($source, '');
        $ledger = new FakeTempFileRegistry();

        $result = $this->transfer($ledger)->move($source, $destination, TransferOptions::labeled('move'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [TransferMethod::StreamCopy, 0, false, '', false, []],
            [$result->getValue()->method, $result->getValue()->bytes, file_exists($source), file_get_contents($destination),
                is_dir(TempDirectoryNames::outputTempDirectoryFor($root)), array_diff($ledger->remembered, $ledger->forgotten)],
        );
    }

    public function testProgressReportsWrittenBytesWhileTheSourceStillExists(): void
    {
        $root = $this->createTemporaryDirectory('transfer-progress-safety');
        $source = $root . '/source.mkv';
        $destination = $root . '/destination.mkv';
        $chunkBytes = SettingsRegistry::TRANSFER_COPY_CHUNK_BYTES;
        file_put_contents($source, str_repeat('a', 3 * $chunkBytes));
        $now = 0.0;
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(static function () use (&$now): float {
            return $now;
        });
        $reports = [];
        $device = self::createStub(DeviceIdentity::class);
        $device->method('sameDevice')->willReturn(false);
        $transfer = new FileTransfer(
            $device,
            $clock,
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            /** @param resource $handle */
            static function ($handle, string $chunk) use (&$now): int|false {
                $now += 5.0;
                return fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );

        $result = $transfer->move($source, $destination, new TransferOptions(
            progress: static function (int $done, int $total) use (&$reports, $source, $destination): void {
                $reports[] = [$done, $total, is_file($source), file_exists($destination)];
            },
        ));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            [$chunkBytes, 3 * $chunkBytes, true, false],
            [2 * $chunkBytes, 3 * $chunkBytes, true, false],
            [3 * $chunkBytes, 3 * $chunkBytes, true, false],
        ], $reports);
    }

    /** @param (callable(resource, string): (int|false))|null $writer */
    private function transfer(FakeTempFileRegistry $ledger, ?callable $writer = null): FileTransfer
    {
        $device = self::createStub(DeviceIdentity::class);
        $device->method('sameDevice')->willReturn(false);

        return new FileTransfer(
            $device,
            self::createStub(MonotonicClock::class),
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            $ledger,
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            $writer,
            static function (int $seconds): void {},
        );
    }
}
