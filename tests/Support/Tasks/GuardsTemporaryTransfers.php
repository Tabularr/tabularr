<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Files\TransferReport;
use App\Core\Files\WrittenFile;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use Infection\StreamWrapper\IncludeInterceptor;

/** Restricts task test transfers to their temporary directory before bytes move. */
trait GuardsTemporaryTransfers
{
    /** Wraps the real transfer engine with assertions on both filesystem operands. */
    private function guardedTransfer(string $root, FileTransfer $engine): FileTransfer
    {
        $transfer = self::createStub(FileTransfer::class);
        foreach (['copy', 'move'] as $method) {
            $transfer->method($method)->willReturnCallback(
                /** @return Result<TransferReport> */
                static function (string $source, string $destination, TransferOptions $options) use ($root, $engine, $method): Result {
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                    return self::withNativeFileStreams(static fn(): Result => $engine->$method($source, $destination, $options));
                },
            );
        }
        $transfer->method('opensForRewrite')->willReturnCallback(
            /** @return Result<null> */
            static function (string $path, TransferOptions $options) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $path), $path);

                return self::withNativeFileStreams(static fn(): Result => $engine->opensForRewrite($path, $options));
            },
        );
        $transfer->method('rewriteInPlace')->willReturnCallback(
            /** @return Result<TransferReport> */
            static function (string $path, string $contents, TransferOptions $options) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $path), $path);

                return self::withNativeFileStreams(static fn(): Result => $engine->rewriteInPlace($path, $contents, $options));
            },
        );
        $transfer->method('forgetFormerName')->willReturnCallback(static function (string $one, string $other) use ($engine): void {
            $engine->forgetFormerName($one, $other);
        });
        $transfer->method('isStoppedMove')->willReturnCallback(
            static function (string $source, string $destination) use ($root, $engine): bool {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->isStoppedMove($source, $destination);
            },
        );
        $transfer->method('finishStoppedMove')->willReturnCallback(
            /** @return Result<null> */
            static function (string $source, string $destination, TransferOptions $options) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return self::withNativeFileStreams(static fn(): Result => $engine->finishStoppedMove($source, $destination, $options));
            },
        );
        $transfer->method('putBackSetAsideSource')->willReturnCallback(
            /** @return Result<bool> */
            static function (string $source, TransferOptions $options) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);

                return self::withNativeFileStreams(static fn(): Result => $engine->putBackSetAsideSource($source, $options));
            },
        );
        $transfer->method('roomToCopyAll')->willReturnCallback(
            /**
             * @param list<string> $sources
             * @return Result<null>
             */
            static function (array $sources, string $destination, WrittenFile $what) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->roomToCopyAll(array_values(array_filter($sources, is_string(...))), $destination, $what);
            },
        );
        $transfer->method('roomToMove')->willReturnCallback(
            /** @return Result<null> */
            static function (array $sources, string $destination, WrittenFile $what) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->roomToMove(array_values(array_filter($sources, is_string(...))), $destination, $what);
            },
        );
        $transfer->method('roomToReplaceContents')->willReturnCallback(
            /** @return Result<null> */
            static function (string $path, string $contents) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $path), $path);

                return $engine->roomToReplaceContents($path, $contents);
            },
        );
        $transfer->method('roomToCopy')->willReturnCallback(
            /** @return Result<null> */
            static function (string $source, string $destination, WrittenFile $what) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->roomToCopy($source, $destination, $what);
            },
        );
        $transfer->method('replaceContents')->willReturnCallback(
            /** @return Result<TransferReport> */
            static function (string $path, string $contents, TransferOptions $options) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $path), $path);

                return self::withNativeFileStreams(static fn(): Result => $engine->replaceContents($path, $contents, $options));
            },
        );
        $transfer->method('rename')->willReturnCallback(
            /** @return Result<TransferReport> */
            static function (string $source, string $destination) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return self::withNativeFileStreams(static fn(): Result => $engine->rename($source, $destination));
            },
        );
        $transfer->method('createDirectory')->willReturnCallback(
            /** @return Result<list<string>> */
            static function (string $directory) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $directory), $directory);

                return $engine->createDirectory($directory);
            },
        );
        foreach (['markWaitingFolder', 'removeEmptyWaitingFolder'] as $method) {
            $transfer->method($method)->willReturnCallback(static function (string $directory) use ($root, $engine, $method): bool {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $directory), $directory);

                return $engine->$method($directory);
            });
        }
        $transfer->method('removeCreatedFolders')->willReturnCallback(
            /** @return list<string> */
            static function (array $folders) use ($root, $engine): array {
                $paths = array_values(array_map(static fn(mixed $folder): string => Cast::toString($folder), $folders));
                foreach ($paths as $folder) {
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $folder), $folder);
                }

                return $engine->removeCreatedFolders($paths);
            },
        );
        $transfer->method('renameFolder')->willReturnCallback(
            /** @return Result<TransferReport> */
            static function (string $folder, string $destination) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $folder), $folder);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->renameFolder($folder, $destination);
            },
        );
        $transfer->method('moveLink')->willReturnCallback(
            /** @return Result<TransferReport> */
            static function (string $link, string $destination) use ($root, $engine): Result {
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $link), $link);
                self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);

                return $engine->moveLink($link, $destination);
            },
        );
        // Asked of the real engine, so a test sees a file that waits in a hidden folder, as a stopped rename leaves one.
        $transfer->method('isThere')->willReturnCallback(static fn(string $path): bool => $engine->isThere($path));
        $transfer->method('sameFileUnderAnotherCase')->willReturnCallback(
            static fn(string $source, string $destination): bool => $engine->sameFileUnderAnotherCase($source, $destination),
        );
        $transfer->method('mayRenameFolderInto')->willReturnCallback(
            static fn(string $folder, string $destinationDirectory): bool => $engine->mayRenameFolderInto($folder, $destinationDirectory),
        );
        $transfer->method('readOnlyGroupRefusal')->willReturnCallback(
            static function (array $moves, TransferOptions $options) use ($root, $engine): ?Result {
                /** @var list<array{string, string}> $moves the moves the task under test hands over */
                foreach ($moves as [$source, $destination]) {
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $source), $source);
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk($root, $destination), $destination);
                }

                return $engine->readOnlyGroupRefusal($moves, $options);
            },
        );

        return $transfer;
    }

    /** Refuses paths outside the system temporary directory before a transfer starts. */
    private function temporaryTransfer(FileTransfer $engine): FileTransfer
    {
        $root = sys_get_temp_dir();
        $guarded = $this->guardedTransfer($root, $engine);
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('isThere')->willReturnCallback(static fn(string $path): bool => $engine->isThere($path));
        foreach (['copy', 'move', 'rename'] as $method) {
            $transfer->method($method)->willReturnCallback(
                /** @return Result<TransferReport> */
                static function (string $source, string $destination, ?TransferOptions $options = null) use ($root, $guarded, $method): Result {
                    if (!PathNormalizer::isAncestorOrEqualOnDisk($root, $source)
                        || !PathNormalizer::isAncestorOrEqualOnDisk($root, $destination)) {
                        return Result::fileSystemFailure('Transfer path leaves the test temporary directory.');
                    }
                    return $method === 'rename'
                        ? $guarded->rename($source, $destination)
                        : $guarded->$method($source, $destination, $options ?? TransferOptions::labeled('test'));
                },
            );
        }
        $transfer->method('createDirectory')->willReturnCallback(
            /** @return Result<list<string>> */
            static function (string $directory) use ($root, $guarded): Result {
                if (!PathNormalizer::isAncestorOrEqualOnDisk($root, $directory)) {
                    return Result::fileSystemFailure('Folder path leaves the test temporary directory.');
                }

                return $guarded->createDirectory($directory);
            },
        );
        $transfer->method('removeCreatedFolders')->willReturnCallback(
            /** @return list<string> */
            static fn(array $folders): array => $guarded->removeCreatedFolders(
                array_values(array_map(static fn(mixed $folder): string => Cast::toString($folder), $folders)),
            ),
        );
        foreach (['markWaitingFolder', 'removeEmptyWaitingFolder'] as $method) {
            $transfer->method($method)->willReturnCallback(static fn(string $directory): bool => $guarded->$method($directory));
        }
        $transfer->method('moveLink')->willReturnCallback(
            /** @return Result<TransferReport> */
            static fn(string $link, string $destination): Result => $guarded->moveLink($link, $destination),
        );
        $transfer->method('renameFolder')->willReturnCallback(
            /** @return Result<TransferReport> */
            static fn(string $folder, string $destination): Result => $guarded->renameFolder($folder, $destination),
        );
        $transfer->method('sameFileUnderAnotherCase')->willReturnCallback(
            static fn(string $source, string $destination): bool => $guarded->sameFileUnderAnotherCase($source, $destination),
        );
        $transfer->method('putBackSetAsideSource')->willReturnCallback(
            /** @return Result<bool> */
            static fn(string $source, TransferOptions $options): Result => PathNormalizer::isAncestorOrEqualOnDisk($root, $source)
                ? $guarded->putBackSetAsideSource($source, $options)
                : Result::fileSystemFailure('Transfer path leaves the test temporary directory.'),
        );
        return $transfer;
    }

    /** Guards all installer paths and preserves native streams during the real install. */
    private function temporaryInstaller(FileInstaller $engine, string $destination, string $trashPath): FileInstaller
    {
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturnCallback(
            static fn(TaskRunFile $file, ?string $extension = null): Result => $engine->planNewVersionPath($file, $extension),
        );
        $installer->method('installNewVersion')->willReturnCallback(
            /** @return Result<FileReplacement> */
            static function (TaskRunFile $file, string $tempFile, ?string $forcedExtension = null) use ($engine, $destination, $trashPath): Result {
                foreach ([$file->getEffectivePath(), $tempFile, $destination, $trashPath] as $path) {
                    self::assertTrue(PathNormalizer::isAncestorOrEqualOnDisk(sys_get_temp_dir(), $path), $path);
                }
                return self::withNativeFileStreams(static fn(): Result => $engine->installNewVersion($file, $tempFile, $forcedExtension));
            },
        );
        return $installer;
    }

    /** Uses native streams for fsync and restores the file wrapper that was active.
     * @template T
     * @param \Closure(): Result<T> $operation
     * @return Result<T>
     */
    private static function withNativeFileStreams(\Closure $operation): Result
    {
        $stream = fopen(__FILE__, 'rb');
        self::assertIsResource($stream);
        $intercepted = (stream_get_meta_data($stream)['wrapper_data'] ?? null) instanceof IncludeInterceptor;
        fclose($stream);
        if ($intercepted) {
            IncludeInterceptor::disable();
        }
        try {
            return $operation();
        } finally {
            if ($intercepted) {
                IncludeInterceptor::enable();
            }
        }
    }
}
