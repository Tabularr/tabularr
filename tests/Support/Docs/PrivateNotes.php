<?php

declare(strict_types=1);

namespace Tests\Support\Docs;

use PHPUnit\Framework\Assert;

/**
 * Finds the private notes, the repository beside the main checkout named with `-private`.
 *
 * The notes hold the identifying patterns `NoPersonalReferencesTest` bans and the records
 * under `plans/` whose names `NoPlanReferencesTest` bans. A clone with no notes beside it
 * gets null, and each test runs its generic rules alone.
 */
final class PrivateNotes
{
    /**
     * The private notes beside the main checkout of `$repoRoot`, or null when there are none.
     *
     * A linked worktree's `.git` is a file naming the main checkout's `.git/worktrees/<name>`,
     * so the main checkout is found the same way from a worktree and from the checkout.
     */
    public static function locate(string $repoRoot): ?string
    {
        $root = realpath($repoRoot);
        Assert::assertNotFalse($root, 'repo root not resolvable');
        $main = $root;

        $dotGit = $root . '/.git';
        if (is_file($dotGit) && preg_match('/^gitdir:\s*(.+)$/m', (string) file_get_contents($dotGit), $match) === 1) {
            $gitDir = str_replace('\\', '/', trim($match[1]));
            $marker = strrpos($gitDir, '/.git/worktrees/');
            if ($marker !== false) {
                $main = substr($gitDir, 0, $marker);
            }
        }

        $notes = dirname($main) . '/' . basename($main) . '-private';

        return is_dir($notes) ? $notes : null;
    }
}
