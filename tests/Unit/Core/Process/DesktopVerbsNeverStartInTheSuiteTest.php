<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No test constructs the spawner that starts a program.
 *
 * `DesktopOpener` has three verbs and each one hands a path to the shell: `explorer.exe`
 * opens the file with whatever the machine associates with it, `rundll32
 * shell32.dll,OpenAs_RunDLL` raises the "Open with" chooser, and the reveal script calls
 * `SHOpenFolderAndSelectItems`. A test that reaches the opener with a spawner that starts
 * things therefore opens windows on the screen of whoever ran the suite, one set per run.
 *
 * That is not hypothetical. A controller test asserting that an in-library path reaches the
 * opener drove a real opener through all three verbs, and the run was green the whole time,
 * because a verb the shell accepts reports success. `explorer.exe` handed a path that does
 * not exist does not fail either; it opens a default folder. Nothing in a test's output
 * says any of this happened, which is why it is caught here rather than by reading.
 *
 * The rule is one line: a test hands the opener a
 * {@see \Tests\Support\Process\RecordingDesktopSpawner}. Naming
 * {@see \App\Core\Process\ProcessDesktopSpawner} in a test is the only way back to a real
 * spawn, so naming it is what this refuses.
 */
final class DesktopVerbsNeverStartInTheSuiteTest extends TestCase
{
    /** The class whose whole purpose is to start the program. */
    private const string REAL_SPAWNER = 'ProcessDesktopSpawner';

    public function testNoTestNamesTheSpawnerThatStartsAProgram(): void
    {
        $offenders = [];
        foreach ($this->testSources() as $relativePath => $source) {
            // Against code rather than prose. This file explains the rule in its own
            // docblock, and so will the next test that has to say why it takes a recording
            // spawner; a detector that reads documentation polices the wrong thing.
            if (str_contains($this->codeWithoutComments($source), self::REAL_SPAWNER)) {
                $offenders[] = $relativePath;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'These tests can start a program on the screen of whoever runs the suite. '
            . 'Hand the opener a RecordingDesktopSpawner and assert the argv it was given.',
        );
    }

    /**
     * The detector, proved against a real construction rather than a comment about one.
     *
     * Without this the test above passes on a tree where the scan silently stopped
     * matching, and a guard tested only through the absence it reports is not tested.
     */
    public function testTheDetectorReadsCodeAndNotComments(): void
    {
        $documented = <<<'PHP'
        <?php
        // A test never constructs ProcessDesktopSpawner; it records instead.
        $opener = new DesktopOpener(new RecordingDesktopSpawner());
        PHP;
        $offending = <<<'PHP'
        <?php
        $opener = new DesktopOpener(new ProcessDesktopSpawner());
        PHP;

        self::assertStringNotContainsString(
            self::REAL_SPAWNER,
            $this->codeWithoutComments($documented),
            'A comment naming the real spawner must not be flagged.',
        );
        self::assertStringContainsString(
            self::REAL_SPAWNER,
            $this->codeWithoutComments($offending),
            'A real construction must be caught, or this gate polices nothing.',
        );
    }

    /**
     * Every test file except this one, keyed by its path from `tests/`.
     *
     * @return array<string, string>
     */
    private function testSources(): array
    {
        $testsDir = dirname(__DIR__, 3);
        $found = [];

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testsDir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                continue;
            }
            if ($entry->getPathname() === __FILE__) {
                continue;
            }
            $source = @file_get_contents($entry->getPathname());
            if ($source === false || !str_contains($source, self::REAL_SPAWNER)) {
                continue;
            }
            $relative = str_replace('\\', '/', $entry->getPathname());
            $found[substr($relative, strpos($relative, '/tests/') + 1)] = $source;
        }

        ksort($found);

        return $found;
    }

    /** The source with every comment and docblock removed. */
    private function codeWithoutComments(string $source): string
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
