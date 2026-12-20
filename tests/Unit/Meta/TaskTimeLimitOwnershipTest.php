<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Keeps fatal PHP timers out of the elapsed-time task engine. */
final class TaskTimeLimitOwnershipTest extends TestCase
{
    /**
     * Files that restart a web request's own limit, which is no task clock. A file stream
     * restarts it per chunk, so a download that keeps moving is not cut at the limit.
     */
    private const array WEB_REQUEST_LIMIT_FILES = ['src/Web/Http/Response.php'];

    /**
     * Files that run one step of a web request that waits on an outside app under a fresh limit, at
     * least as long as the step's own waits, each of which has a timeout, and put the configured
     * limit back after it, so a request that waits on several apps in turn is not ended inside one.
     */
    private const array WEB_REQUEST_STEP_FILES = ['src/Web/Http/RequestTimeLimit.php'];

    /**
     * Files that lift the limit for one step of a start, which no task runs in, and put it back.
     * A restore that lands at a start backs up the whole database first, while every other worker
     * thread of that start waits for it. The threads of the same start then wait in turn while one
     * of them applies the settings of the backup.
     */
    private const array START_STEP_FILES = ['src/Core/Database/SqliteFileSwap.php', 'src/Core/Database/LandedRestoreTurn.php'];

    /** The one call an exempt file may make, which restarts the configured limit and never lifts it. */
    private const string WEB_REQUEST_RESTART = 'set_time_limit($timeLimit)';

    public function testAppNeverCallsSetTimeLimit(): void
    {
        $root = dirname(__DIR__, 3);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($file->isFile() && $file->getExtension() === 'php' && !in_array($relative, [...self::WEB_REQUEST_LIMIT_FILES, ...self::WEB_REQUEST_STEP_FILES, ...self::START_STEP_FILES], true)) {
                self::assertDoesNotMatchRegularExpression(
                    '/\bset_time_limit\s*\(/',
                    (string) file_get_contents($file->getPathname()),
                    $file->getPathname() . ': TaskDeadline owns time limits. See docs/TASK_ENGINE.md "Time limits".',
                );
            }
        }
    }

    public function testAStartStepPutsTheLimitItReadBack(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::START_STEP_FILES as $relative) {
            $source = (string) file_get_contents($root . '/' . $relative);
            self::assertSame(2, preg_match_all('/\bset_time_limit\s*\(/', $source), $relative . ' lifts the limit once and puts it back once.');
            self::assertMatchesRegularExpression(
                '/\$limit = \(int\) ini_get\(\'max_execution_time\'\);\s+set_time_limit\(0\);\s+try \{.*?\} finally \{\s+set_time_limit\(\$limit\);\s+\}/s',
                $source,
                $relative . ' puts the limit it read back whatever happens.',
            );
        }
    }

    public function testAWebRequestStepPutsTheConfiguredLimitBack(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::WEB_REQUEST_STEP_FILES as $relative) {
            $source = (string) file_get_contents($root . '/' . $relative);
            self::assertSame(2, preg_match_all('/\bset_time_limit\s*\(/', $source), $relative . ' starts the step once and puts the limit back once.');
            self::assertMatchesRegularExpression(
                '/\$timeLimit = \(int\) ini_get\(\'max_execution_time\'\);.*?if \(\$timeLimit <= 0\) \{\s+return \$step\(\);\s+\}\s+'
                . 'set_time_limit\(max\(\$timeLimit, \$stepSeconds\)\);\s+try \{.*?\} finally \{\s+set_time_limit\(\$timeLimit\);\s+\}/s',
                $source,
                $relative . ' leaves no limit as none, never shortens a limit, and puts the configured limit back whatever happens.',
            );
        }
    }

    public function testAnExemptFileOnlyRestartsTheConfiguredLimit(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::WEB_REQUEST_LIMIT_FILES as $relative) {
            $source = (string) file_get_contents($root . '/' . $relative);
            self::assertSame(1, preg_match_all('/\bset_time_limit\s*\(/', $source), $relative . ' calls set_time_limit() once.');
            self::assertStringContainsString(self::WEB_REQUEST_RESTART, $source, $relative . ' restarts the limit it read.');
            self::assertStringContainsString("\$timeLimit = (int) ini_get('max_execution_time');", $source, $relative . ' reads the configured limit.');
        }
    }
}
