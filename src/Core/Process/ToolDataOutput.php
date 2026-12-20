<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Says whether what a command writes to stdout is data for the app to read rather than text for a
 * person, which is what keeps it out of the logs.
 *
 * The answer comes from the command itself, so a caller that starts a new one cannot forget to
 * say it. The bytes are looked at as well, because a script task can run any program.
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
    private const string BINARY_BYTES = "\x00\x01\x02\x03\x04\x05\x06\x07\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1C\x1D\x1E\x1F";

    private function __construct() {}

    /**
     * Whether stdout holds a file's own content, such as sound, a picture, or a subtitle track.
     * It is in no log line at all.
     */
    public static function isContent(CommandLine $command, string $stdout): bool
    {
        return self::writesMedia($command) || strcspn($stdout, self::BINARY_BYTES) !== strlen($stdout);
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
