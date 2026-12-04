<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;

/**
 * Finds that a tool stopped reading its input before the end.
 *
 * On a read error, as of a share that drops or a disk that fails, FFmpeg and mkvmerge write what
 * they read until then and end as after a whole copy: FFmpeg with 0, and mkvmerge with 1, which
 * also says that it finished with warnings. The output is then a file that plays and is too short.
 */
final class UnreadInput
{
    private const array LINES = [
        '/Error during demuxing: .+/',
        '/^.*: Input\/output error\s*$/m',
        '/This usually indicates a damaged file structure\. The file will not be processed further\./',
        '/Could not read chunk number .+ Aborting\./',
    ];

    /**
     * The failure of a command whose output says so, or null.
     *
     * @return Result<never>|null
     */
    public static function failure(string $output): ?Result
    {
        foreach (self::LINES as $line) {
            if (preg_match($line, $output, $match) === 1) {
                return Result::commandFailure("The source could not be read to its end\n" . trim($match[0]))
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }
}
