<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/**
 * Why a copy between two drives failed, carried as a Result's failure reason.
 *
 * {@see FileTransfer} sets it, and the batch processor reads it anywhere in a failure's cause
 * chain, so the file's report says what happened in the words of a person rather than of the
 * system call that failed.
 */
enum TransferFailure
{
    /**
     * The server of a share at one end of a copy stopped answering, while the bytes moved or
     * when the folder for them was opened or made.
     */
    case ShareStoppedAnswering;

    /**
     * The source of a move to another drive has the read-only attribute, which keeps Windows
     * from deleting it after the copy, so the move was refused before anything was copied.
     */
    case ReadOnlyAttribute;

    /**
     * The text a person reads of a failed move or copy. A failure with one of these reasons
     * carries the sentences for the reader on its first line and the log's words after it, so
     * only the first line is read. Any other failure reads as {@see ReaderMessage} gives it.
     *
     * @param Result<mixed> $failure
     */
    public static function readerText(Result $failure): string
    {
        if (!$failure->getFailureReason() instanceof self) {
            return ReaderMessage::of($failure);
        }

        return trim(explode("\n", trim($failure->getMessage()), 2)[0]);
    }

    /** The summary a failed file shows. */
    public function summary(): string
    {
        return match ($this) {
            self::ShareStoppedAnswering => 'The share stopped answering',
            self::ReadOnlyAttribute => 'The file has the read-only attribute',
        };
    }
}
