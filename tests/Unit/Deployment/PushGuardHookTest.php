<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/git-hooks/push-guard.sh` refuses a push that reaches history from before the
 * published root, and `write-commit-stamp.sh` numbers a commit the same with that history
 * attached as without it. Each case runs real git: a repository that holds the older history
 * on `old` and the published one on `master`, joined by a replace ref, and a bare repository
 * to push to. One `fast-import` builds the history, because each process is slow under the gate.
 */
#[ReadsFolders('deploy/git-hooks')]
final class PushGuardHookTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int OLDER_COMMITS = 3;

    private string $repo;

    private string $remote;

    protected function setUp(): void
    {
        $base = strtr($this->createTemporaryDirectory('push-guard'), '\\', '/');
        $this->repo = $base . '/work';
        $this->remote = $base . '/public.git';
        mkdir($this->repo);
        $hooks = realpath(__DIR__ . '/../../../deploy/git-hooks');
        self::assertIsString($hooks);
        $hooks = strtr($hooks, '\\', '/');

        $this->mustGit(['init', '-q', '-b', 'master']);
        $this->mustGit(['init', '-q', '--bare', $this->remote]);
        $this->mustGit(['fast-import', '--quiet', '--done'], $this->history());
        $this->mustGit(['replace', '--graft', 'published', 'old']);
        $this->mustGit(['reset', '-q', '--hard']);
        file_put_contents($this->repo . '/.git/config', implode("\n", [
            '[core]', 'hooksPath = ' . $hooks,
            '[remote "public"]', 'url = ' . $this->remote,
            '[alias]', 'stamp = "!sh \'' . $hooks . '/write-commit-stamp.sh\'"', '',
        ]), FILE_APPEND);
    }

    /** Git writes its objects read-only, and Windows refuses to unlink a read-only file. */
    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($this->repo), \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    public function testAPublishedBranchIsPushedWithoutTheAttachedHistory(): void
    {
        self::assertCount(
            self::OLDER_COMMITS + 2,
            explode("\n", $this->mustGit(['log', '--format=%H', 'master'])),
            'The working copy must show the older history behind the published root.',
        );

        $this->mustGit(['push', '-q', 'public', 'master', 'master:refs/heads/develop', 'v-new', 'master:refs/heads/gone']);
        $this->mustGit(['push', '-q', 'public', ':refs/heads/gone']);

        self::assertSame(
            "refs/heads/develop\nrefs/heads/master\nrefs/tags/v-new",
            $this->atRemote(['for-each-ref', '--format=%(refname)']),
        );
        $sent = $this->atRemote(['cat-file', '--batch-check=%(objecttype)', '--batch-all-objects']);
        self::assertSame(2, substr_count($sent, 'commit'), 'No older commit may reach the remote.');
    }

    /** The guard names every refused ref of a push, so one push holds most cases. */
    public function testAPushThatReachesTheOlderHistoryIsRefused(): void
    {
        $blob = $this->mustGit(['rev-parse', 'published:deploy/build-number-base']);
        $refused = [
            'refs/heads/old' => 'old',
            'refs/tags/v-old' => 'v-old',
            'refs/heads/mixed' => 'mixed',
            'refs/heads/zero' => 'zero',
            'refs/heads/word' => 'word',
            'old^{/older 2}' => 'old^{/older 2}:refs/heads/by-message',
            $blob => $blob . ':refs/tags/a-file',
        ];

        $said = $this->refusal(['master', ...array_values($refused)]);
        foreach (array_keys($refused) as $ref) {
            self::assertStringContainsString('    ' . $ref . ': ', $said);
        }
        self::assertStringNotContainsString('refs/heads/master: ', $said);

        self::assertStringContainsString('a replace ref', $this->refusal(['refs/replace/*:refs/heads/shown/*']));
        self::assertSame('', $this->atRemote(['for-each-ref']), 'A refused push must leave the remote as it was.');
    }

    /** @param list<string> $refspecs */
    private function refusal(array $refspecs): string
    {
        [$code, , $err] = $this->git(['push', 'public', ...$refspecs]);
        self::assertNotSame(0, $code, 'The push must be refused.');
        self::assertStringContainsString('Refused: this push would carry history from before', $err);

        return $err;
    }

    public function testACommitHasOneBuildNumberWithAndWithoutTheAttachedHistory(): void
    {
        $this->mustGit(['stamp']);
        $attached = (string) file_get_contents($this->repo . '/.commit-stamp');
        $this->mustGit(['replace', '--delete', 'published']);
        $this->mustGit(['stamp']);
        $alone = (string) file_get_contents($this->repo . '/.commit-stamp');

        self::assertSame((string) (self::OLDER_COMMITS + 2), explode("\n", $attached)[1]);
        self::assertSame($attached, $alone);
    }

    /** The `fast-import` stream: `old`, `master` from its own root, and the refs a push must refuse. */
    private function history(): string
    {
        $old = 0;
        $stream = '';
        for ($mark = 1; $mark <= self::OLDER_COMMITS; $mark++) {
            $stream .= $this->commit($mark, 'old', 'older ' . $mark, $old === 0 ? '' : "from :$old\n", ['old.txt' => "older $mark\n"]);
            $old = $mark;
        }
        $root = $old + 1;
        $master = $old + 2;

        return $stream
            . $this->commit($root, 'published', 'published root', '', [
                'deploy/build-number-base' => self::OLDER_COMMITS . "\n",
                '.gitignore' => ".commit-stamp\n",
            ])
            . $this->commit($master, 'master', 'published work', "from :$root\n", ['new.txt' => "new\n"])
            . $this->commit($old + 3, 'mixed', 'mixed', "from :$master\nmerge :$old\n", ['old.txt' => "merged\n"])
            . $this->commit($old + 4, 'zero', 'zero', '', ['deploy/build-number-base' => "0\n"])
            . $this->commit($old + 5, 'word', 'word', '', ['deploy/build-number-base' => "none\n"])
            . $this->tag('v-old', $old)
            . $this->tag('v-new', $master)
            . "done\n";
    }

    /**
     * One commit of the stream.
     *
     * @param array<string, string> $files
     */
    private function commit(int $mark, string $branch, string $message, string $parents, array $files): string
    {
        $stream = "commit refs/heads/$branch\nmark :$mark\n"
            . 'committer Guard Test <guard@example.invalid> ' . (1700000000 + $mark) . " +0000\n"
            . 'data ' . strlen($message) . "\n$message\n" . $parents;
        foreach ($files as $path => $contents) {
            $stream .= "M 644 inline $path\ndata " . strlen($contents) . "\n$contents\n";
        }

        return $stream;
    }

    private function tag(string $name, int $mark): string
    {
        return "tag $name\nfrom :$mark\ntagger Guard Test <guard@example.invalid> 1700000000 +0000\ndata 3\ntag\n";
    }

    /** @param list<string> $args */
    private function atRemote(array $args): string
    {
        return $this->mustGit(['-C', $this->remote, ...$args]);
    }

    /** @param list<string> $args */
    private function mustGit(array $args, string $input = ''): string
    {
        [$code, $out, $err] = $this->git($args, $input);
        self::assertSame(0, $code, 'git ' . implode(' ', $args) . "\n" . $err);

        return $out;
    }

    /**
     * Runs git in the repository with argv rather than a shell string.
     *
     * @param list<string> $args
     * @return array{int, string, string} The exit code, then stdout and stderr, trimmed.
     */
    private function git(array $args, string $input = ''): array
    {
        $in = $this->createTemporaryFile('push-guard-in', 'in.txt');
        $out = $this->createTemporaryFile('push-guard-out', 'out.txt');
        $err = $this->createTemporaryFile('push-guard-err', 'err.txt');
        file_put_contents($in, $input);
        $environment = ProcessEnvironment::forChild([]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        try {
            $process = proc_open(
                ['git', ...$args],
                [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
                $pipes,
                $this->repo,
                $environment->getValue(),
            );
            self::assertIsResource($process);
            $code = proc_close($process);

            return [$code, trim((string) file_get_contents($out)), trim((string) file_get_contents($err))];
        } finally {
            unlink($in);
            unlink($out);
            unlink($err);
        }
    }
}
