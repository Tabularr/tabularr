<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every place in `src/` that starts a PHP child sets that child's console switch,
 * {@see \App\Core\Logging\ConsoleOutput::ENV_VAR}, to a literal rather than letting it inherit
 * the parent's.
 *
 * An inherited switch is wrong in both directions. The task worker runs silenced, so
 * Read Missing MediaInfo's child inherited the silence and its task, which reads the child's output,
 * never got a line. A child that inherits a switch left on writes debug lines into a pipe its
 * parent may read only after it exits. Unit tests that stub the child see neither. The fix in
 * each case is the literal, so a new spawn site that leaves it out fails here.
 *
 * A site is found by its use of {@see \App\Core\Process\PhpCliCommand}, which is the one
 * way to name the PHP CLI, in every PHP file of `src/`, `bin/` and `web/`. A file sets the
 * switch once for each time it names the CLI, so a second child added to a file that already
 * sets it for one fails too. `PHP_BINARY` names the PHP CLI only where
 * {@see PHP_BINARY_READERS} says why it is not a spawn. A child that never boots the app has
 * no console channel to set, and is listed in {@see NO_APP_BOOT} with the script it runs,
 * which is checked to boot nothing.
 */
final class PhpChildConsoleContractTest extends TestCase
{
    /** The scan's floor, so a discovery that finds nothing cannot pass as compliance. */
    private const int KNOWN_SITE_COUNT = 13;

    /** The calls that name the PHP CLI for a child. */
    private const array SPAWN_MARKERS = [
        'PhpCliCommand::prefix(',
        'PhpCliCommand::shellPrefix(',
        'PhpCliCommand::forHost(',
        'PhpCliCommand::forBinary(',
    ];

    /** The folders whose PHP files can start a child. */
    private const array SCANNED_FOLDERS = ['src', 'bin', 'web'];

    /**
     * The files that read `PHP_BINARY` without starting a PHP child with it, and why. Any
     * other reader names the CLI around {@see \App\Core\Process\PhpCliCommand}, out of this
     * test's sight.
     */
    private const array PHP_BINARY_READERS = [
        'src/Core/Process/PhpCliCommand.php' => 'the one place that turns it into a command',
        'src/Core/Diagnostics/WindowsProcessTable.php' => 'matches a process image name',
    ];

    /** The files that define or compose the PHP CLI rather than start a child with it. */
    private const array NOT_SPAWN_SITES = [
        'src/Core/Process/PhpCliCommand.php',
        'src/Core/Process/CommandLine.php',
    ];

    /**
     * Sites whose child never boots the app, keyed by path, with the script the child runs.
     * Such a child has no logger and so no console channel. An inline script, run with `-r`,
     * is named by the constant that holds it.
     */
    private const array NO_APP_BOOT = [
        'src/Backup/BackupCopy.php' => 'bin/backup-copy.php',
        'src/Core/Files/DiskQuestions.php' => 'bin/disk-answer.php',
        'src/Library/Cleanup/TrashSurvey.php' => 'bin/trash-survey.php',
        'src/Core/Files/PathAnswerProbeFactory.php' => 'PathAnswerChild::WINDOWS_SCRIPT',
        'src/Library/Watch/ChildProcessDirectoryHandleOpener.php' => 'Kernel32DirectoryChanges::OPENER_SCRIPT',
    ];

    /** The marks of a child that boots the app and so builds a console sink. */
    private const array APP_BOOT_MARKERS = ['cli_boot(', '_cli_bootstrap.php', 'Bootstrap::'];

    public function testTheScanFindsTheKnownSpawnSites(): void
    {
        $sites = $this->spawnSites();

        self::assertGreaterThanOrEqual(self::KNOWN_SITE_COUNT, count($sites), sprintf(
            'Found %d place(s) that start a PHP child, and at least %d exist. The scan has collapsed, so this test checks nothing.',
            count($sites),
            self::KNOWN_SITE_COUNT,
        ));
    }

    public function testEveryPhpChildGetsItsConsoleSwitchAsALiteral(): void
    {
        $inherits = [];
        foreach ($this->spawnSites() as $path => $code) {
            if (array_key_exists($path, self::NO_APP_BOOT)) {
                continue;
            }
            $children = self::markerCount($code);
            $switches = self::switchCount($code);
            if ($switches < $children) {
                $inherits[] = sprintf('%s names the PHP CLI %d time(s) and sets the switch %d time(s)', $path, $children, $switches);
            }
        }

        self::assertSame([], $inherits, implode("\n", [
            'These start a PHP child without setting ConsoleOutput::ENV_VAR, so the child inherits whatever the parent runs with:',
            ...$inherits,
            'Set it to "1" when nothing reads the child\'s console, and to "0" when its output is read. Name the CLI once per child.',
        ]));
    }

    public function testOnlyTheListedFilesReadPhpBinary(): void
    {
        $readers = [];
        foreach (self::sourceFiles() as $path => $source) {
            if (str_contains(self::code($source), 'PHP_BINARY')) {
                $readers[] = $path;
            }
        }
        sort($readers);
        $listed = array_keys(self::PHP_BINARY_READERS);
        sort($listed);

        self::assertSame($listed, $readers, 'PHP_BINARY is the PHP CLI only through PhpCliCommand, which this test follows. A file that reads it otherwise is listed with its reason.');
    }

    public function testAChildListedAsNotBootingTheAppReallyBootsNothing(): void
    {
        $sites = $this->spawnSites();
        foreach (self::NO_APP_BOOT as $path => $child) {
            self::assertArrayHasKey($path, $sites, $path . ' no longer starts a PHP child. Drop its entry.');
            if (str_starts_with($child, 'bin/')) {
                self::assertStringContainsString(basename($child), $sites[$path], $path . ' no longer starts ' . $child . '.');
            }

            $childCode = self::childCode($child);
            foreach (self::APP_BOOT_MARKERS as $marker) {
                self::assertStringNotContainsString($marker, $childCode, sprintf(
                    '%s now boots the app (%s), so its child has a console channel and %s must set ConsoleOutput::ENV_VAR.',
                    $child,
                    $marker,
                    $path,
                ));
            }
        }
    }

    public function testTheCheckRejectsASiteThatLeavesTheSwitchInherited(): void
    {
        $inherits = self::code(<<<'PHP'
            <?php
            // ConsoleOutput::ENV_VAR is left to the parent here.
            $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script);
            $environment = ProcessEnvironment::forChild(['SCOPE' => $file]);
            PHP);
        $sets = self::code(<<<'PHP'
            <?php
            $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script);
            $environment = ProcessEnvironment::forChild([ConsoleOutput::ENV_VAR => '1']);
            PHP);

        $twoChildren = self::code(<<<'PHP'
            <?php
            $one = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script);
            $environment = ProcessEnvironment::forChild([ConsoleOutput::ENV_VAR => '1']);
            $two = PhpCliCommand::shellPrefix() . ' ' . $other;
            PHP);

        self::assertSame(0, self::switchCount($inherits), 'A comment that names the switch is not code that sets it.');
        self::assertSame(1, self::switchCount($sets));
        self::assertSame(1, self::markerCount($sets));
        self::assertGreaterThan(self::switchCount($twoChildren), self::markerCount($twoChildren), 'A second child in a file that sets the switch once is caught.');
    }

    private static function switchCount(string $code): int
    {
        return (int) preg_match_all('/ConsoleOutput::ENV_VAR\s*(?:\]\s*=|=>)\s*\'[01]\'/', $code);
    }

    private static function markerCount(string $code): int
    {
        $count = 0;
        foreach (self::SPAWN_MARKERS as $marker) {
            $count += substr_count($code, $marker);
        }

        return $count;
    }

    /** The code of the child a {@see NO_APP_BOOT} entry names, without comments. */
    private static function childCode(string $child): string
    {
        $root = dirname(__DIR__, 4);
        if (str_starts_with($child, 'bin/')) {
            $source = file_get_contents($root . '/' . $child);
            self::assertIsString($source, $child . ' is missing.');

            return self::code($source);
        }

        [$class, $constant] = explode('::', $child);
        $matches = self::classesNamed($class);
        self::assertCount(1, $matches, 'Expected one class named ' . $class . '.');
        $value = constant($matches[0] . '::' . $constant);
        self::assertIsString($value);

        return $value;
    }

    /** @return list<class-string> */
    private static function classesNamed(string $shortName): array
    {
        $found = [];
        foreach (self::sourceFiles() as $path => $source) {
            if (basename($path, '.php') !== $shortName || preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1) {
                continue;
            }
            /** @var class-string $class */
            $class = $namespace[1] . '\\' . $shortName;
            $found[] = $class;
        }

        return $found;
    }

    /**
     * Each place that starts a PHP child, keyed by repository-relative path, with its code
     * stripped of comments.
     *
     * @return array<string, string>
     */
    private function spawnSites(): array
    {
        $sites = [];
        foreach (self::sourceFiles() as $path => $source) {
            if (in_array($path, self::NOT_SPAWN_SITES, true)) {
                continue;
            }
            $code = self::code($source);
            foreach (self::SPAWN_MARKERS as $marker) {
                if (str_contains($code, $marker)) {
                    $sites[$path] = $code;
                    break;
                }
            }
        }
        ksort($sites);

        return $sites;
    }

    /** @return array<string, string> Each PHP file under {@see SCANNED_FOLDERS}, by repository-relative path. */
    private static function sourceFiles(): array
    {
        $root = dirname(__DIR__, 4);
        $files = [];
        foreach (self::SCANNED_FOLDERS as $folder) {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($entry->getPathname());
                if ($source === false) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
                $files[$relative] = $source;
            }
        }

        return $files;
    }

    /** The source with every comment and docblock removed. */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
