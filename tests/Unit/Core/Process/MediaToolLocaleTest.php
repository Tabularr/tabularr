<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ProcessUtils;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Worker\MediaInfoRead;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every media tool Tabularr starts runs under the UTF-8 locale that
 * {@see CommandRunner::localeEnvironment()} fills in, whoever starts it.
 *
 * A tool that inherits the POSIX locale reads nothing from a file whose path holds a character
 * outside ASCII. In the Docker image, which set no locale, a library scan's MediaInfo read no
 * track from `Séries.mkv` or `★ Star.mkv`, because {@see MediaInfoRead::start()} called
 * `proc_open()` with no environment while {@see CommandRunner} passed its own. The locale rule
 * does nothing on Windows, so the check that each starter passes it reads the starters'
 * source, which holds on every host, and the run below checks what a child really gets.
 */
final class MediaToolLocaleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The starters that call `proc_open()` themselves for a media tool, which the scan must find. */
    private const array KNOWN_STARTERS = [
        'src/Core/Process/CommandRunner.php',
        'src/Core/Process/VersionBannerCheck.php',
        'src/MediaInfo/Worker/MediaInfoRead.php',
        'src/Web/Http/ToolStream.php',
    ];

    /**
     * A file that calls `proc_open()` and shapes a media tool's command with
     * {@see ProcessUtils::mediaToolArgv()} or takes an {@see \App\Core\Process\ExternalTool}
     * passes an environment to each `proc_open()`, because a null one inherits the server's,
     * which in a container or under a service manager can be the POSIX locale.
     */
    public function testEveryProcOpenOfAMediaToolPassesAnEnvironment(): void
    {
        $starters = [];
        foreach (self::filesCalling('/ProcessUtils::mediaToolArgv\(\$|\bExternalTool \$/') as $file) {
            $calls = self::procOpenArguments((string) file_get_contents(self::repositoryRoot() . '/' . $file));
            if ($calls !== []) {
                $starters[$file] = $calls;
            }
        }
        foreach (self::KNOWN_STARTERS as $known) {
            self::assertArrayHasKey($known, $starters, 'The scan no longer finds ' . $known . '. Has it collapsed?');
        }

        foreach ($starters as $starter => $calls) {
            foreach ($calls as $arguments) {
                $environment = $arguments[4] ?? 'null';
                self::assertNotSame('null', strtolower($environment), $starter . ' starts a media tool with no environment: proc_open(' . implode(', ', $arguments) . ')');
            }
        }
    }

    /**
     * The detached shell that starts a media tool, as HLS streaming does with FFmpeg, exports
     * the locale before it becomes the tool, because `shell_exec()` takes no environment. It
     * exports only what the inherited environment leaves empty, and nothing for another command.
     */
    public function testADetachedMediaToolExportsTheLocaleItsEnvironmentLacks(): void
    {
        $bare = ProcessUtils::detachedShellCommandUnder('ffmpeg -i in.mkv', '/dev/null', '/bin/bash', HostPlatform::Linux, true, environment: ['PATH' => '/usr/bin', 'LC_ALL' => '']);
        self::assertStringContainsString('export LC_ALL=C.UTF-8 LANG=C.UTF-8; exec ffmpeg', $bare);

        $mac = ProcessUtils::detachedShellCommandUnder('ffmpeg -i in.mkv', '/dev/null', '/bin/bash', HostPlatform::MacOs, true, environment: []);
        self::assertStringContainsString('export LC_ALL=C.UTF-8 LANG=C.UTF-8; exec ffmpeg', $mac);

        $german = ProcessUtils::detachedShellCommandUnder('ffmpeg', '/dev/null', '/bin/bash', HostPlatform::Linux, true, environment: ['LC_ALL' => 'de_DE.UTF-8']);
        self::assertStringContainsString('export LANG=C.UTF-8; exec ffmpeg', $german);
        self::assertStringNotContainsString('LC_ALL=', $german);

        $chosen = ProcessUtils::detachedShellCommandUnder('ffmpeg', '/dev/null', '/bin/bash', HostPlatform::Linux, true, environment: ['LC_ALL' => 'de_DE.UTF-8', 'LANG' => 'de_DE.UTF-8']);
        self::assertStringNotContainsString('export', $chosen);

        $worker = ProcessUtils::detachedShellCommandUnder('php task-worker.php', '/dev/null', '/bin/bash', HostPlatform::Linux, environment: []);
        self::assertStringNotContainsString('export', $worker);
    }

    /**
     * A real read: the stand-in for mediainfo reports its own locale, under a server whose
     * locale is empty, and gets what {@see CommandRunner::inheritedEnvironment()} gives, which
     * is `C.UTF-8` off Windows and the server's own on Windows, where the rule does nothing.
     */
    public function testAMediaInfoReadGetsTheLocaleTheRuleGives(): void
    {
        $saved = ['LC_ALL' => getenv('LC_ALL'), 'LANG' => getenv('LANG')];
        putenv('LC_ALL=');
        putenv('LANG=');

        try {
            $expected = CommandRunner::inheritedEnvironment();
            $dir = $this->createTemporaryDirectory('media-tool-locale');
            $command = CommandLine::fromPrefix(PhpCliCommand::prefix())
                ->with('-r', 'echo json_encode([(string) getenv("LC_ALL"), (string) getenv("LANG")]);', '--');
            $read = MediaInfoRead::start(
                ['mediaFileId' => 1, 'filePath' => $dir . '/★ Séries 語.mkv', 'sourceSize' => 1, 'sourceMtime' => 1],
                $command,
                MediaInfoParseSpeed::Fast,
                HostPlatform::current(),
                $dir . '/read.out',
                0.0,
            );
            self::assertTrue($read->isSuccess(), $read->getMessage());
            $process = $read->getValue();
            $deadline = microtime(true) + 20.0;
            while (!$process->hasEnded() && microtime(true) < $deadline) {
                $process->readAvailable();
                usleep(20_000);
            }

            self::assertSame(
                json_encode([$expected['LC_ALL'] ?? '', $expected['LANG'] ?? '']),
                $process->output(),
            );
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /**
     * The arguments of each `proc_open()` call in `$source`, as their source text, split at
     * the commas outside brackets.
     *
     * @return list<list<string>>
     */
    private static function procOpenArguments(string $source): array
    {
        $tokens = token_get_all($source);
        $calls = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'proc_open') {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (($tokens[$j] ?? null) !== '(') {
                continue;
            }
            $depth = 0;
            $arguments = [''];
            for ($k = $j; $k < $count; $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                if (in_array($text, ['(', '[', '{'], true) || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($text === ',' && $depth === 1) {
                    $arguments[] = '';
                    continue;
                }
                if (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $arguments[count($arguments) - 1] .= $text;
            }
            $calls[] = array_values(array_filter(array_map(trim(...), $arguments), static fn(string $a): bool => $a !== ''));
        }

        return $calls;
    }

    /**
     * The files under `src/` whose source matches `$pattern`, as paths from the repository root.
     *
     * @return list<string>
     */
    private static function filesCalling(string $pattern): array
    {
        $root = self::repositoryRoot();
        $found = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($found);

        return $found;
    }

    private static function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
