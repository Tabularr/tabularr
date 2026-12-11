<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Logging\LogCategory;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/**
 * A library save the database refused, in the words a person reads in the dialog: which
 * library, and which path when one path's write failed, and that nothing was saved, with the
 * database's own words kept as the cause, which the log shows. The path is spelled as the
 * Libraries page spells it, through {@see PathNormalizer::forDisplay()}, so a Windows path
 * that config.json holds with forward slashes reads with backslashes.
 */
final class LibrarySaveFailure
{
    private function __construct() {}

    /**
     * The failed write of the library `$libraryName`, and of its path `$path` when one is given.
     *
     * A busy, full, or read-only database keeps the sentence {@see ReaderMessage} gives it, because
     * that sentence names what to do, and a failure that is not the database's keeps its own text.
     *
     * @template T
     * @param Result<T> $failure
     * @return Result<T>
     */
    public static function named(Result $failure, string $libraryName, ?string $path = null): Result
    {
        if (!$failure->isDatabaseFailure() || ReaderMessage::of($failure) !== ReaderMessage::DATABASE_ERROR) {
            return $failure;
        }

        $path = $path === null ? null : PathNormalizer::forDisplay($path);
        $duplicate = str_contains($failure->getMessage(), 'UNIQUE constraint failed');
        $message = match (true) {
            $path === null => sprintf('Tabularr could not save the library "%s", because the database refused the change. Nothing was saved, and the log has the reason the database gave.', $libraryName),
            $duplicate     => sprintf('Tabularr could not save the library "%s", because the database already holds its path "%s" and cannot hold that path twice. Nothing was saved, and the log has the reason the database gave.', $libraryName, $path),
            default        => sprintf('Tabularr could not save the path "%s" of the library "%s", because the database refused the change. Nothing was saved, and the log has the reason the database gave.', $path, $libraryName),
        };

        /** @var Result<T> */
        return Result::databaseFailure($message)
            ->withFailureReason(MessageAudience::Reader)
            ->withCause($failure)
            ->withCategory(LogCategory::forClass(LibraryRepository::class));
    }
}
