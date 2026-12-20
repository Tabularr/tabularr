<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Says whether what a command writes to stdout is data for the app to read rather than text for a
 * person, which is what keeps it out of the logs.
 *
 * The answer comes from the command itself, so a caller that starts a new one cannot forget to
 * say it. The bytes are looked at as well, because a script task can run any program, and a
 * program's text may hold a stray control character or come in UTF-16, as some of Windows' own do.
 */
final class ToolDataOutput
{
    /** The names FFmpeg and other tools take for stdout where they take an output file. */
    private const array STDOUT_NAMES = ['-', 'pipe:', 'pipe:1', '/dev/stdout'];

    /** The FFmpeg options before a stdout name that make it something other than a media output. */
    private const array NOT_AN_OUTPUT = ['-i', '-progress'];

    /** The FFmpeg format that writes nothing. */
    private const string NULL_FORMAT = 'null';

    /** The arguments of which mkvmerge takes one to print what it found in a file as JSON. */
    private const array MKVMERGE_JSON = ['-J', 'json'];

    /** The control characters no tool prints in its text, which leaves out tabs, line ends, backspaces, and escapes. */
    private const string CONTROL_BYTES = "\x00\x01\x02\x03\x04\x05\x06\x07\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1C\x1D\x1E\x1F";

    /** The argument that makes Tesseract print the text it read instead of writing it to a file. */
    private const string TESSERACT_STDOUT = 'stdout';

    /** The bytes looked at together, so a picture after a long text is still found. */
    private const int BLOCK_BYTES = 1024;

    /** Text in UTF-8 holds at most one control character in this many bytes. */
    private const int UTF8_BYTES_PER_CONTROL = 10;

    /** Text in another encoding holds at most one in this many, because compressed sound and pictures hold about one in ten. */
    private const int OTHER_BYTES_PER_CONTROL = 50;

    private function __construct() {}

    /**
     * Whether stdout holds a file's own content, such as sound, a picture, or the text of a
     * subtitle. It is in no log line at all.
     */
    public static function isContent(CommandLine $command, string $stdout): bool
    {
        return self::writesMedia($command) || self::printsReadText($command) || self::text($stdout) === null;
    }

    /**
     * What a program wrote as text a person can read, or null where the bytes are data. Text in
     * UTF-16 comes back in UTF-8, and any other text as the program wrote it, with its stray
     * control characters, which a log line writes as escapes.
     */
    public static function text(string $bytes): ?string
    {
        if (strcspn($bytes, self::CONTROL_BYTES) === strlen($bytes)) {
            return self::fromUtf16($bytes) ?? $bytes;
        }
        $decoded = self::fromUtf16($bytes);
        if ($decoded !== null) {
            return $decoded;
        }
        $isUtf8 = mb_check_encoding($bytes, 'UTF-8');
        foreach (str_split($bytes, self::BLOCK_BYTES) as $block) {
            $allowed = intdiv(strlen($block), $isUtf8 ? self::UTF8_BYTES_PER_CONTROL : self::OTHER_BYTES_PER_CONTROL);
            if ($isUtf8 && !str_contains($block, "\x00")) {
                // A short line that rings the bell is still a line.
                $allowed = max(1, $allowed);
            }
            if (self::controls($block) > $allowed) {
                return null;
            }
        }

        return $bytes;
    }

    /**
     * Text in UTF-16 with its low byte first, as Windows programs write it, in UTF-8, or null for
     * any other bytes. It starts with its mark, or the high byte of at least half its characters
     * is zero, as in text of Latin letters. The trim of a captured stream can cut its last byte.
     */
    private static function fromUtf16(string $bytes): ?string
    {
        $marked = str_starts_with($bytes, "\xFF\xFE");
        if (!$marked && !str_contains($bytes, "\x00")) {
            return null;
        }
        $pairs = substr($bytes, $marked ? 2 : 0);
        $pairs .= strlen($pairs) % 2 === 1 ? "\x00" : '';
        if ($pairs === '') {
            return null;
        }
        if (!$marked) {
            $zeros = 0;
            for ($i = 1, $length = strlen($pairs); $i < $length; $i += 2) {
                $zeros += $pairs[$i] === "\x00" ? 1 : 0;
            }
            if ($zeros * 4 < strlen($pairs)) {
                return null;
            }
        }
        if (!mb_check_encoding($pairs, 'UTF-16LE')) {
            return null;
        }
        $text = mb_convert_encoding($pairs, 'UTF-8', 'UTF-16LE');

        return self::controls($text) * self::UTF8_BYTES_PER_CONTROL <= strlen($text) ? $text : null;
    }

    private static function controls(string $bytes): int
    {
        return strlen($bytes) - strlen(str_replace(str_split(self::CONTROL_BYTES), '', $bytes));
    }

    /** Whether this is a Tesseract command that prints the text of the pictures it read. */
    private static function printsReadText(CommandLine $command): bool
    {
        return $command->tool() === ExternalTool::Tesseract && in_array(self::TESSERACT_STDOUT, $command->argv(), true);
    }

    /**
     * Whether stdout holds a description of a file that the app parses, as MediaInfo, ffprobe, and
     * `mkvmerge -J` print one for each file. It is text, so a failure may quote a few lines of it.
     */
    public static function isDescription(CommandLine $command): bool
    {
        return match ($command->tool()) {
            ExternalTool::MediaInfo, ExternalTool::Ffprobe => true,
            ExternalTool::MkvMerge => array_intersect(self::MKVMERGE_JSON, $command->argv()) !== [],
            default => false,
        };
    }

    /**
     * Whether this is an FFmpeg command that writes one of its outputs to stdout. An output to
     * `-f null -` writes nothing, so the report beside it is FFmpeg's text.
     */
    public static function writesMedia(CommandLine $command): bool
    {
        if ($command->tool() !== ExternalTool::Ffmpeg) {
            return false;
        }
        $format = '';
        $before = '';
        foreach ($command->argv() as $argument) {
            if ($before === '-f') {
                $format = $argument;
            } elseif (in_array($argument, self::STDOUT_NAMES, true) && !in_array($before, self::NOT_AN_OUTPUT, true)) {
                if ($format !== self::NULL_FORMAT) {
                    return true;
                }
                $format = '';
            }
            $before = $argument;
        }

        return false;
    }
}
