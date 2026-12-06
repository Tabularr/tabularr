<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * File calls on what a run wrote for one file, such as a temp output.
 *
 * A task worker ends on any PHP diagnostic, so none of these raises one. A locked or vanished
 * file then fails, or costs a log line for, the one file it was made for.
 */
final class ProducedFile
{
    private function __construct() {}

    /**
     * Why the file a run wrote cannot be used, or null when it holds bytes. `$whenEmpty` answers
     * for a path that is no regular file or holds no bytes, and not for a size that cannot be read.
     */
    public static function problem(string $path, string $whenEmpty): ?string
    {
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return $whenEmpty;
        }
        $size = FileRead::size($path);
        if ($size->isFailure()) {
            return $size->getMessage();
        }

        return $size->getValue() === 0 ? $whenEmpty : null;
    }

    /**
     * Deletes a temp file. Success says it is gone, whoever deleted it, and a file that stays is
     * a warning with the reason.
     *
     * @return Result<null>
     */
    public static function delete(string $path): Result
    {
        $phpPath = WindowsLongPath::forPhp($path);
        error_clear_last();
        $deleted = !file_exists($phpPath) || @unlink($phpPath);
        $reason = PhpErrorMessage::last('the system gave no reason');
        clearstatcache(true, $phpPath);
        if ($deleted || !file_exists($phpPath)) {
            return Result::success('The temporary file is gone.', LogLevel::Debug);
        }

        return Result::fileSystemFailure("A temporary file could not be deleted\n" . LogText::path($path) . ': ' . $reason, LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
