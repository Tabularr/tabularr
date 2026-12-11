<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Logging\LogCategory;
use App\Core\Models\MessageAudience;
use App\Core\Models\PathMessage;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/**
 * A library save the database refused, in the words a person reads in the dialog: which
 * library, and which path when one path's write failed, and that nothing was saved, with the
 * database's own words kept as the cause, which the log shows. The path is kept apart from the
 * words in a {@see PathMessage}, so the answer spells it as the Libraries page shows it, through
 * the mount map when paths are shown as the person's own computer names them. The log, and every
 * reader without that map, reads it as the server holds it, with the separators its root calls
 * for.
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

        $duplicate = str_contains($failure->getMessage(), 'UNIQUE constraint failed');
        $message = PathMessage::of(match (true) {
            $path === null => 'Tabularr could not save the library "{library}", because the database refused the change. Nothing was saved, and the log has the reason the database gave.',
            $duplicate     => 'Tabularr could not save the library "{library}", because the database already holds its path "{path}" and cannot hold that path twice. Nothing was saved, and the log has the reason the database gave.',
            default        => 'Tabularr could not save the path "{path}" of the library "{library}", because the database refused the change. Nothing was saved, and the log has the reason the database gave.',
        }, $path === null ? [] : ['{path}' => $path], ['{library}' => $libraryName]);

        /** @var Result<T> */
        return Result::databaseFailure($message->text())
            ->withPathMessage($message)
            ->withFailureReason(MessageAudience::Reader)
            ->withCause($failure)
            ->withCategory(LogCategory::forClass(LibraryRepository::class));
    }
}
