<?php

declare(strict_types=1);

/**
 * What the checks of each branch read, so a landing can say when it is given a commit that no check
 * read and passed.
 *
 * A check reads the files of a worktree, with the edits that are not committed, and a landing is
 * given a commit. So a passing check records the git tree of exactly the files it read, and a
 * commit whose tree is the same was read, whichever commit the worktree was on.
 */
final class GateChecked
{
    private const string RECORD = 'checked.jsonl';

    /** The tree of every file of the worktree that is not ignored, or null when git cannot say. */
    public static function tree(string $worktree): ?string
    {
        $index = trim(GateGit::run($worktree, ['rev-parse', '--path-format=absolute', '--git-path', 'index'])['out']);
        $copy = tempnam(sys_get_temp_dir(), 'gate-index-');
        if ($index === '' || $copy === false) {
            return null;
        }
        // Git reads only the files that changed since the index it starts from, and the worktree's own index stays as it is.
        $environment = ['GIT_INDEX_FILE' => $copy];
        try {
            if (!@copy($index, $copy) || GateGit::run($worktree, ['add', '-A'], $environment)['exit'] !== 0) {
                return null;
            }
            $tree = GateGit::run($worktree, ['write-tree'], $environment);

            return $tree['exit'] === 0 ? trim($tree['out']) : null;
        } finally {
            @unlink($copy);
            @unlink($copy . '.lock');
        }
    }

    /** Records that a check of everything the branch affects passed on these files. */
    public static function record(GateRepository $repository, string $branch, string $commit, string $tree): void
    {
        GateFile::append($repository->state(self::RECORD), ['at' => date('c'), 'branch' => $branch, 'commit' => $commit, 'tree' => $tree]);
    }

    /** The line a landing prints when no passing check of the branch read the commit, or null when one did. */
    public static function unread(GateRepository $repository, string $branch, string $tip): ?string
    {
        $passed = array_values(array_filter(
            GateFile::tail($repository->state(self::RECORD), PHP_INT_MAX),
            static fn(array $record): bool => ($record['branch'] ?? null) === $branch,
        ));
        if (in_array(self::treeOf($repository, $tip), array_column($passed, 'tree'), true)) {
            return null;
        }
        $says = 'gate: no check that passed has read ' . substr($tip, 0, 9) . ' of ' . $branch;
        $last = end($passed);
        if ($last === false) {
            return $says . ', and no check of the branch is on record as passed.';
        }
        [$read, $tree] = [(string) ($last['commit'] ?? ''), (string) ($last['tree'] ?? '')];
        $edits = self::treeOf($repository, $read) !== $tree;
        // Edits that a check read and the session committed afterward are a commit of the branch now.
        $commits = $edits ? GateGit::run($repository->common, ['log', '--format=%T %H', $tip, '--not', 'refs/heads/' . $repository->target])['out'] : '';
        if (preg_match('/^' . preg_quote($tree, '/') . ' (\w+)$/m', $commits, $holds) === 1) {
            [$read, $edits] = [$holds[1], false];
        }

        return $says . '. The last one of the branch that passed read ' . substr($read, 0, 9) . ($edits ? ' with edits that were not committed' : '') . '.';
    }

    private static function treeOf(GateRepository $repository, string $commit): string
    {
        return trim(GateGit::run($repository->common, ['rev-parse', '-q', '--verify', $commit . '^{tree}'])['out']);
    }
}
