<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * Keeps every long share path test in the group the gate runs under the bundled PHP.
 *
 * The development PHP opens no long device spelling, so it skips these tests, and the gate's
 * main run never sees them fail. A test that reaches the path through
 * {@see ReachesLongSharePaths} is checked by the trait itself. This reads the tests that skip on
 * their own, whose skip message names the long device spelling.
 */
final class LongSharePathTestsAreGroupedTest extends TestCase
{
    /** A floor, so a broken scan cannot report the suite clean having read nothing. */
    private const int MINIMUM_GROUPED_TESTS = 20;

    private const string GROUP_ATTRIBUTE = "#[Group('long-share-path')]";

    public function testEveryTestThatSkipsForTheLongDeviceSpellingIsInTheGroup(): void
    {
        $grouped = 0;
        $offenders = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2), FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !str_ends_with($file->getFilename(), 'Test.php') || $file->getRealPath() === __FILE__) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach (self::testMethods($source) as $name => [$attributes, $body]) {
                $inGroup = str_contains($attributes, self::GROUP_ATTRIBUTE);
                $grouped += $inGroup ? 1 : 0;
                if (!$inGroup && str_contains($body, 'long device spelling')) {
                    $offenders[] = $file->getFilename() . '::' . $name;
                }
            }
        }

        self::assertGreaterThanOrEqual(self::MINIMUM_GROUPED_TESTS, $grouped, 'The scan found too few grouped tests to have read the suite.');
        self::assertSame([], $offenders, "These tests skip for the long device spelling without #[Group('long-share-path')]:");
    }

    /**
     * Each test method with the attribute lines above it and its body up to the next method.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function testMethods(string $source): array
    {
        preg_match_all('/((?:[ \t]*#\[[^\n]*\]\n)*)[ \t]*public function (test\w+)\(/', $source, $matches, PREG_OFFSET_CAPTURE);
        $methods = [];
        foreach ($matches[2] as $index => [$name, $offset]) {
            $end = $matches[0][$index + 1][1] ?? strlen($source);
            $methods[$name] = [$matches[1][$index][0], substr($source, $offset, $end - $offset)];
        }

        return $methods;
    }
}
