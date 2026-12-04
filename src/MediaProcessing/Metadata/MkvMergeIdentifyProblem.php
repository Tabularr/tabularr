<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

use App\Core\Process\ToolOutputExcerpt;
use App\Core\Utils\Json;

/**
 * Why `mkvmerge -J` could not describe a file, read from the JSON it prints.
 *
 * Identify mode states its errors inside the document rather than as plain lines: a file
 * that cannot be opened exits with 2 and lists the reason under `errors`, and a file in no
 * format mkvmerge knows exits with 0, lists no error and carries no `tracks` key.
 */
final class MkvMergeIdentifyProblem
{
    /**
     * The problem a decoded identify document reports, or null when it describes the file.
     *
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data): ?string
    {
        $errors = [];
        foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $error) {
            if (is_string($error) && trim($error) !== '') {
                $errors[] = trim($error);
            }
        }
        if ($errors !== []) {
            return implode(' ', $errors);
        }

        $container = is_array($data['container'] ?? null) ? $data['container'] : [];
        if (($container['recognized'] ?? true) === false) {
            return 'mkvmerge does not recognize the file as a media container. It may be incomplete or still being written.';
        }

        return null;
    }

    /**
     * The problem a failed identify run's raw output reports: the document's own errors when
     * it is JSON, else the output's diagnostic lines, else `$fallback`.
     */
    public static function fromOutput(string $output, string $fallback): string
    {
        $data = Json::decodeValue($output, $jsonError);
        if (is_array($data)) {
            $problem = self::of($data);
            if ($problem !== null) {
                return $problem;
            }
        }
        $lines = ToolOutputExcerpt::lines($output);

        return $lines !== [] ? implode("\n", $lines) : $fallback;
    }
}
