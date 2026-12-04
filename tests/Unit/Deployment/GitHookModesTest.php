<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Every file of `deploy/git-hooks` is executable in the index.
 *
 * Git on Linux and macOS skips a hook that lacks the executable bit, and says so only in a
 * hint. Windows runs it either way, so a mode that is wrong shows nowhere but on those systems.
 */
final class GitHookModesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    private const string HOOKS = 'deploy/git-hooks';

    /** The hooks that exist today, so a read that collapsed cannot pass. */
    private const int FLOOR = 10;

    public function testEveryHookIsExecutable(): void
    {
        $modes = $this->indexModes();

        self::assertGreaterThanOrEqual(self::FLOOR, count($modes), 'git ls-files found almost no hook, so the read has collapsed.');
        self::assertSame([], array_keys(array_filter($modes, static fn(string $mode): bool => $mode !== '100755')), 'Run git update-index --chmod=+x on each of these.');
    }

    /** @return array<string, string> each tracked hook with its mode in the index */
    private function indexModes(): array
    {
        $root = realpath(self::REPO_ROOT) ?: self::REPO_ROOT;
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg($root) . ' ls-files -s -- ' . self::HOOKS . ' 2>&1', $output, $status);
        if ($status !== 0) {
            self::markTestSkipped('git ls-files is unavailable here, so the modes cannot be read: ' . implode(' ', $output));
        }

        $modes = [];
        foreach ($output as $line) {
            if (preg_match('/^(\d{6}) [0-9a-f]+ \d\t(.+)$/', $line, $match) === 1) {
                $modes[$match[2]] = $match[1];
            }
        }

        return $modes;
    }
}
