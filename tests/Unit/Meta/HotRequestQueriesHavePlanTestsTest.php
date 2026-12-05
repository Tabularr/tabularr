<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;

/**
 * Every class that runs SQL for a request a person waits on is named by a test that reads the
 * query plan, so the next slow query of the Media table, the top bar, Metadata Matches, the title
 * page, or search fails a test before it ships rather than in the live server's slow request lines.
 *
 * The requests are served by the controllers in {@see HOT_CONTROLLERS}. A class is reached when a
 * controller takes it in its constructor, or a class it takes does, and so on, the way the
 * container builds them. A reached class runs SQL when its source both reads rows through the
 * statement runner and holds a SELECT. A plan test is a test file that names the class and runs
 * `EXPLAIN QUERY PLAN`, as HotQueryPlansOnLiveStatisticsTest does on a large library's statistics.
 *
 * The classes of {@see WITHOUT_PLAN_TEST_FILE} ran SQL for those requests before this rule, with no
 * plan test. The list only shrinks: a class that gains a plan test, or is no longer reached, leaves
 * it, and a class newly reached carries its plan test from the start. A class only the rest of the
 * app reaches is not held here. docs/CODING_STANDARDS.md "Speed checks" states the rule.
 */
final class HotRequestQueriesHavePlanTestsTest extends TestCase
{
    /** The controllers that serve the requests a person waits on. */
    private const array HOT_CONTROLLERS = [
        \App\Web\Controllers\MediaTableController::class,
        \App\Web\Controllers\MediaDetailController::class,
        \App\Web\Controllers\TopbarController::class,
        \App\Web\Controllers\SettingsStatusController::class,
        \App\Web\Controllers\ProviderMatchController::class,
    ];

    private const string WITHOUT_PLAN_TEST_FILE = __DIR__ . '/fixtures/hot-queries-without-plan-tests.txt';

    /**
     * A source that calls a read of the statement runner, any of them, so a class that reads only
     * through `exists`, `fetchUntil`, or `fetchColumnList` is held as well. The call is matched,
     * because a sentence that says a file exists names no read.
     */
    private const string READS_ROWS = '/->(?:fetchOne|fetchAll|fetchScalarInt|fetchColumn|fetchColumnList|fetchRows|fetchUntil|exists)\(/';

    public function testEveryClassThatRunsSqlForAHotRequestHasAPlanTest(): void
    {
        $missing = array_values(array_diff($this->runningSqlWithoutPlanTest(), $this->listedWithoutPlanTest()));

        self::assertSame([], $missing, "These classes run SQL for a request a person waits on, and no test that reads EXPLAIN QUERY PLAN names them. Add a plan test for each, on a large library's statistics as HotQueryPlansOnLiveStatisticsTest plans:\n" . implode("\n", $missing));
    }

    public function testTheListOfClassesWithoutAPlanTestOnlyShrinks(): void
    {
        $stale = array_values(array_diff($this->listedWithoutPlanTest(), $this->runningSqlWithoutPlanTest()));

        self::assertSame([], $stale, "These classes have a plan test now, or no hot request reaches them, so they leave tests/Unit/Meta/fixtures/hot-queries-without-plan-tests.txt:\n" . implode("\n", $stale));
    }

    /** @return list<string> */
    private function runningSqlWithoutPlanTest(): array
    {
        $planTests = $this->planTestSources();
        $found = [];
        foreach ($this->reachedClasses() as $class) {
            $source = $this->sourceOf($class);
            if (preg_match(self::READS_ROWS, $source) !== 1 || preg_match('/\bSELECT\b/', $source) !== 1) {
                continue;
            }
            $short = substr($class, (int) strrpos($class, '\\') + 1);
            $named = false;
            foreach ($planTests as $test) {
                if (preg_match('/\b' . preg_quote($short, '/') . '\b/', $test) === 1) {
                    $named = true;
                    break;
                }
            }
            if (!$named) {
                $found[] = $class;
            }
        }
        sort($found);

        return $found;
    }

    /** @return list<string> */
    private function listedWithoutPlanTest(): array
    {
        $lines = file(self::WITHOUT_PLAN_TEST_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')));
    }

    /**
     * The concrete classes of the app the hot controllers reach through their constructors.
     *
     * @return list<string>
     */
    private function reachedClasses(): array
    {
        $seen = [];
        $queue = self::HOT_CONTROLLERS;
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;
            $constructor = (new \ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                $name = $type->getName();
                if (str_starts_with($name, 'App\\') && class_exists($name)) {
                    $queue[] = $name;
                }
            }
        }

        return array_keys($seen);
    }

    private function sourceOf(string $class): string
    {
        self::assertTrue(class_exists($class));
        $file = (new \ReflectionClass($class))->getFileName();
        self::assertIsString($file);

        return (string) file_get_contents($file);
    }

    /** @return list<string> The source of every test that reads a query plan. */
    private function planTestSources(): array
    {
        $sources = [];
        $tests = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2), \FilesystemIterator::SKIP_DOTS));
        foreach ($tests as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), 'Test.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'EXPLAIN QUERY PLAN')) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
