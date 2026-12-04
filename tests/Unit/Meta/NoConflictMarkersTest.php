<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;

/** No tracked file holds a conflict marker, because a merge committed half resolved in a comment breaks no other test. */
final class NoConflictMarkersTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The tree tracks about 9,000 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    public function testNoTrackedFileHoldsAConflictMarker(): void
    {
        $tracked = $this->git('ls-files');
        if ($tracked === []) {
            self::markTestSkipped('git ls-files unavailable here (deployed copy without .git?).');
        }
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked));
        self::assertSame([], $this->git('grep -n -I -E "^([<]{7}|[>]{7}|[|]{7}) "'));
        self::assertNotSame([], $this->git('grep -n -I -E "^namespace Tests.Unit.Meta;"'), 'The search reads the tree.');
    }

    /** @return list<string> the lines git printed */
    private function git(string $arguments): array
    {
        $output = [];
        exec('git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ' . $arguments . ' 2>&1', $output);

        return $output;
    }
}
