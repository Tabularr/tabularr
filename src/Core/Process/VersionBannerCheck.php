<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;

/**
 * Identifies a tool by the banner it prints when asked for its version.
 *
 * Each tool opens its version answer with its own name, such as `ffmpeg version 7.1.5` or
 * `mkvmerge v92.0`, and a program that is something else does not. A file of random bytes at
 * the FFmpeg path runs through `/bin/sh`, prints a shell error and exits, which is enough to
 * be told apart from FFmpeg without decoding anything.
 *
 * The spawn is its own rather than {@see CommandRunner}'s, because that class asks
 * {@see ToolAvailability} before every command and this check is part of the answer. The
 * child writes into two anonymous temporary files rather than pipes, so a full pipe never
 * stops it on Windows and the loop only watches the clock. A program that does not exit in
 * time is ended unread. On POSIX the program first closes what it inherited past 2, as
 * {@see CommandRunner} starts a tool.
 */
final readonly class VersionBannerCheck implements ToolIdentityCheck
{
    /** How long a program may take to print its version before it counts as not the tool. */
    public const int TIMEOUT_SECONDS = 10;

    /** The longest share of a wrong answer quoted back in the reason. */
    private const int QUOTED_CHARS = 120;

    private const int POLL_MICROSECONDS = 20000;

    public function __construct(
        private MonotonicClock $clock,
    ) {}

    public function mismatch(ExternalTool $tool, string $path): ?string
    {
        // Without somewhere to write, nothing can be asked, and the program is trusted as found
        // rather than refusing every task over a temporary directory.
        $stdout = @tmpfile();
        $stderr = @tmpfile();
        if ($stdout === false || $stderr === false) {
            return null;
        }

        $flag = self::versionFlag($tool);
        $argv = CommandLine::create($path)->with($flag)->argv();
        $process = @proc_open(
            HostPlatform::current()->isWindows() ? $argv : ProcessUtils::argvWithFdCleanup($argv),
            [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr],
            $pipes,
            null,
            // The locale every media tool gets, which CommandRunner::inheritedEnvironment() gives.
            CommandRunner::inheritedEnvironment(),
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            fclose($stdout);
            fclose($stderr);

            return sprintf('The program at %s could not be started to check that it is %s.', $path, $tool->label());
        }
        fclose($pipes[0]);

        $startedAt = $this->clock->now();
        while (proc_get_status($process)['running']) {
            if ($this->clock->now() - $startedAt >= self::TIMEOUT_SECONDS) {
                proc_terminate($process);
                fclose($stdout);
                fclose($stderr);

                return sprintf(
                    'The program at %s did not answer `%s` within %d seconds, so it is not %s.',
                    $path,
                    $flag,
                    self::TIMEOUT_SECONDS,
                    $tool->label(),
                );
            }
            usleep(self::POLL_MICROSECONDS);
        }

        proc_close($process);
        // Rewound rather than read at offset 0, because PHP still holds this handle's position
        // at 0 after the child wrote through it, and skips the seek an offset would ask for.
        rewind($stdout);
        rewind($stderr);
        $output = (string) stream_get_contents($stdout) . "\n" . (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        if (preg_match(self::bannerPattern($tool), $output) === 1) {
            return null;
        }

        return sprintf(
            'The program at %s is not %s. Asked for its version with `%s`, it answered %s.',
            $path,
            $tool->label(),
            $flag,
            self::quoted($output),
        );
    }

    /** The argument each tool answers with its version banner. */
    public static function versionFlag(ExternalTool $tool): string
    {
        return match ($tool) {
            ExternalTool::Ffmpeg, ExternalTool::Ffprobe => '-version',
            default => '--version',
        };
    }

    /** The line that opens the tool's own version answer, anywhere in what it printed. */
    private static function bannerPattern(ExternalTool $tool): string
    {
        return match ($tool) {
            ExternalTool::Ffmpeg      => '/^\s*ffmpeg version\b/mi',
            ExternalTool::Ffprobe     => '/^\s*ffprobe version\b/mi',
            ExternalTool::MediaInfo   => '/^\s*MediaInfo(Lib)?\b/mi',
            ExternalTool::MkvMerge    => '/^\s*mkvmerge v\d/mi',
            ExternalTool::MkvExtract  => '/^\s*mkvextract v\d/mi',
            ExternalTool::MkvPropEdit => '/^\s*mkvpropedit v\d/mi',
            ExternalTool::DoviTool    => '/^\s*dovi_tool \d/mi',
            ExternalTool::Tesseract   => '/^\s*tesseract v?\d/mi',
            // sherpa-onnx's programs have no version flag and answer one with their usage, which
            // names what each of them is.
            ExternalTool::SherpaVad   => '/^\s*This program shows how to use VAD in sherpa-onnx/mi',
            ExternalTool::SherpaLanguageId => '/^\s*Spoken language identification with sherpa-onnx/mi',
        };
    }

    /** The first line the program printed, quoted and shortened, or a note that it printed nothing. */
    private static function quoted(string $output): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                return '"' . mb_strimwidth($line, 0, self::QUOTED_CHARS, '…') . '"';
            }
        }

        return 'with nothing';
    }
}
