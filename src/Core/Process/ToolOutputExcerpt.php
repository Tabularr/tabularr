<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The lines of a tool's output that say what went wrong, short enough for a log line and a
 * task monitor row.
 *
 * Output is split on `\r` as well as `\n`, because ffmpeg and mkvmerge redraw their
 * progress with a carriage return. Progress lines are dropped. Lines that name an error or
 * a warning are preferred over the rest, and the last of them are kept, since a tool states
 * its fatal error last. Output with no such line keeps its last lines instead.
 */
final class ToolOutputExcerpt
{
    private const int MAX_LINES = 6;
    private const int MAX_LINE_CHARS = 300;
    private const int MAX_CHARS = 1000;

    private const string DIAGNOSTIC = '/\b(error|warning|invalid|failed|failure|cannot|could not|unable|no such|denied|not permitted|not found|corrupt)\b/i';

    private const array PROGRESS = [
        '/^Progress:\s*\d+%/i',
        '/^#GUI#/',
        '/^(frame|size)=\s*\S/',
    ];

    /**
     * The diagnostic lines of `$output`, one per element, newest last.
     *
     * @return list<string>
     */
    public static function lines(string $output): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || self::isProgress($line)) {
                continue;
            }
            $lines[] = mb_strlen($line) > self::MAX_LINE_CHARS ? mb_substr($line, 0, self::MAX_LINE_CHARS - 1) . '…' : $line;
        }

        $diagnostic = array_values(array_filter($lines, static fn(string $line): bool => preg_match(self::DIAGNOSTIC, $line) === 1));
        $kept = array_slice($diagnostic !== [] ? $diagnostic : $lines, -self::MAX_LINES);

        $out = [];
        $chars = 0;
        foreach (array_reverse($kept) as $line) {
            $chars += mb_strlen($line) + 1;
            if ($out !== [] && $chars > self::MAX_CHARS) {
                break;
            }
            array_unshift($out, $line);
        }

        return $out;
    }

    /**
     * A failure message for a tool that exited with `$exitCode`: the last diagnostic line
     * on the first line, which is what a task monitor row shows, and the other kept lines
     * under it.
     */
    public static function failureMessage(string $label, int $exitCode, string $output): string
    {
        $head = $label . ' failed with exit code ' . $exitCode;
        $lines = self::lines($output);
        if ($lines === []) {
            return $head . '.';
        }
        $last = array_pop($lines);

        return $head . ': ' . $last . ($lines === [] ? '' : "\n" . implode("\n", $lines));
    }

    private static function isProgress(string $line): bool
    {
        foreach (self::PROGRESS as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
