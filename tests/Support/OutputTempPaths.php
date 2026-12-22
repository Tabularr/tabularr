<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;

/**
 * An {@see OutputTempPathProvider} that hands out a path the test chose.
 *
 * The real provider decides a placement from a setting, creates a directory, checks free space
 * and writes a ledger row, none of which is the subject of a test about what ffmpeg was asked to
 * do. What those tests need is a known path, so that is all this is.
 *
 * It stands in for the decision, never for the file. A test that asserts on the output's
 * contents still has to write one at the path this returns, because nothing here creates
 * anything. A held output is named `held.<ext>` beside its temp.
 */
final class OutputTempPaths
{
    /** Every request answers with `$path`, whatever the source or the container. */
    public static function alwaysReturning(string $path): OutputTempPathProvider
    {
        return new class ($path) extends OutputTempPathProvider {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * Nothing below the path is used.
             */
            public function __construct(private readonly string $path) {}

            #[\Override]
            public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
            {
                return Result::successWithString($this->path);
            }

            #[\Override]
            public function recordWritten(string $path, string $sourcePath): void {}

            #[\Override]
            public function release(string $path): void {}

            #[\Override]
            public function heldPathFor(string $tempPath, string $sourcePath): string
            {
                return dirname($tempPath) . DIRECTORY_SEPARATOR . 'held.' . pathinfo($tempPath, PATHINFO_EXTENSION);
            }
        };
    }

    /**
     * Every request refuses, which is the shape of a full disk, or of `custom` placement with
     * no directory configured.
     */
    public static function refusing(string $message): OutputTempPathProvider
    {
        return new class ($message) extends OutputTempPathProvider {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * Nothing below the refusal is used.
             */
            public function __construct(private readonly string $message) {}

            #[\Override]
            public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
            {
                return Result::fileSystemFailure($this->message);
            }

            #[\Override]
            public function recordWritten(string $path, string $sourcePath): void {}

            #[\Override]
            public function release(string $path): void {}

            #[\Override]
            public function heldPathFor(string $tempPath, string $sourcePath): string
            {
                return dirname($tempPath) . DIRECTORY_SEPARATOR . 'held.' . pathinfo($tempPath, PATHINFO_EXTENSION);
            }
        };
    }

    /**
     * A fresh path per call, inside `$directory`, for the callers that take more than one, such
     * as a retry loop, and would otherwise all get the same file.
     */
    public static function under(string $directory): OutputTempPathProvider
    {
        return new class ($directory) extends OutputTempPathProvider {
            private int $issued = 0;

            /**
             * @noinspection PhpMissingParentConstructorInspection
             * Nothing below the path is used.
             */
            public function __construct(private readonly string $directory) {}

            #[\Override]
            public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
            {
                $this->issued++;
                $stem = pathinfo($sourcePath, PATHINFO_FILENAME);
                $ext = ltrim($extension ?? pathinfo($sourcePath, PATHINFO_EXTENSION), '.');

                return Result::successWithString(
                    rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR
                    . $stem . '.' . $this->issued . ($ext === '' ? '' : '.' . $ext),
                );
            }

            /** @param non-empty-list<string> $sourcePaths */
            #[\Override]
            public function forSources(array $sourcePaths, string $extension, int $pieceBytes = 0): Result
            {
                return $this->forSource($sourcePaths[0], $extension, pieceBytes: $pieceBytes);
            }

            #[\Override]
            public function recordWritten(string $path, string $sourcePath): void {}

            #[\Override]
            public function release(string $path): void {}

            #[\Override]
            public function heldPathFor(string $tempPath, string $sourcePath): string
            {
                return dirname($tempPath) . DIRECTORY_SEPARATOR . 'held.' . pathinfo($tempPath, PATHINFO_EXTENSION);
            }
        };
    }
}
