<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\WritePolicy;
use App\Core\Logging\LogText;
use App\Core\Models\Result;

/**
 * Why a file of a stopped rename did not get its name, in words a person reads after "because" on the
 * Status page and in Run Info. The system's own answer names both paths and an error code, so the
 * causes a person can do something about have a sentence of their own, and any other keeps the answer.
 */
final readonly class WhyNotRenamed
{
    /** @param Result<mixed> $failure */
    public static function of(string $path, Result $failure): string
    {
        $answer = $failure->getMessage();
        $folder = dirname($path);
        foreach ([WritePolicy::GLOBAL_READ_ONLY_MESSAGE, WritePolicy::LIBRARY_READ_ONLY_START, WritePolicy::NOT_WRITABLE_START] as $refusal) {
            $start = strpos($answer, $refusal);
            if ($start !== false) {
                // Tabularr's own refusal is a sentence that says where a person changes it.
                return str_replace(WritePolicy::LIBRARY_READ_ONLY_START, lcfirst(WritePolicy::LIBRARY_READ_ONLY_START), substr($answer, $start));
            }
        }

        return match (true) {
            preg_match('/being used by another process|\(code: 32\)/i', $answer) === 1 => 'another program holds ' . LogText::path($path) . ' open',
            preg_match('/Read-only file system|\(code: 19\)/i', $answer) === 1         => 'the disk that holds the folder ' . LogText::path($folder) . ' can only be read now',
            preg_match('/Permission denied|Operation not permitted|Access is denied|\(code: 5\)/i', $answer) === 1 => 'Tabularr has no permission to rename files in the folder ' . LogText::path($folder),
            default => LogText::path($path) . ' could not be renamed now. ' . $answer,
        };
    }
}
