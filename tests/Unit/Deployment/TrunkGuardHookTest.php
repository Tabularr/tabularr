<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The hooks refuse a commit and a merge made by hand on master, and let a merge finished by hand
 * after a conflict through when it changes CHANGELOG.md. Each case runs real git in a scratch
 * repository whose `core.hooksPath` is this checkout's hook directory, so the hooks under test
 * are the ones a clone installs.
 */
#[ReadsFolders('deploy/git-hooks')]
final class TrunkGuardHookTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $repo;

    protected function setUp(): void
    {
        $this->repo = $this->createTemporaryDirectory('trunk-guard');
        file_put_contents($this->repo . '/.gitignore', ".commit-stamp\n");
        file_put_contents($this->repo . '/CHANGELOG.md', "# Changelog\n");
        file_put_contents($this->repo . '/notes.txt', "base\n");

        $this->mustGit(['init', '-b', 'master']);
        $this->mustGit(['config', 'user.name', 'Guard Test']);
        $this->mustGit(['config', 'user.email', 'guard@example.invalid']);
        $this->mustGit(['add', '.']);
        $this->mustGit(['commit', '-m', 'base']);

        $hooks = realpath(__DIR__ . '/../../../deploy/git-hooks');
        self::assertIsString($hooks);
        $this->mustGit(['config', 'core.hooksPath', str_replace('\\', '/', $hooks)]);
    }

    /** Git writes its objects read-only, and Windows refuses to unlink a read-only file. */
    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    public function testACommitOnMasterIsRefusedAndKeepsTheStagedChange(): void
    {
        $head = $this->mustGit(['rev-parse', 'HEAD']);
        $this->stage('notes.txt', "edited on master\n");

        [$code, , $err] = $this->git(['commit', '-m', 'straight onto master']);

        self::assertNotSame(0, $code, 'A commit on master must be refused.');
        self::assertStringContainsString('master takes merges only', $err);
        self::assertStringContainsString('git switch -c <branch>', $err);
        self::assertSame($head, $this->mustGit(['rev-parse', 'HEAD']));
        self::assertSame('notes.txt', $this->mustGit(['diff', '--cached', '--name-only']));
    }

    /** `develop` is the trunk branches land on, so it is guarded as master is. */
    public function testACommitAndAMergeOnDevelopAreRefusedAndNameDevelop(): void
    {
        $this->branchWithChangelog('feature', 'notes.txt', "from the branch\n");
        $this->mustGit(['switch', '-c', 'develop', 'master']);
        $head = $this->mustGit(['rev-parse', 'HEAD']);

        [$merged, , $mergeErr] = $this->git(['merge', '--no-ff', 'feature', '-m', 'Merge branch feature']);
        // The refusal leaves the merge in progress, and the message says to abort it.
        $this->mustGit(['merge', '--abort']);
        $this->stage('notes.txt', "edited on develop\n");
        [$committed, , $commitErr] = $this->git(['commit', '-m', 'straight onto develop']);

        self::assertNotSame(0, $merged, 'A merge into develop made by hand must be refused.');
        self::assertStringContainsString('branches land on develop through the merge gate', $mergeErr);
        self::assertNotSame(0, $committed, 'A commit on develop must be refused.');
        self::assertStringContainsString('develop takes merges only', $commitErr);
        self::assertSame($head, $this->mustGit(['rev-parse', 'develop']));
    }

    public function testTheRefusedChangeCommitsOnceItIsMovedToABranch(): void
    {
        $this->stage('notes.txt', "edited on master\n");
        $this->git(['commit', '-m', 'straight onto master']);

        $this->mustGit(['switch', '-c', 'feature']);
        $this->mustGit(['commit', '-m', 'on a branch']);

        self::assertSame('on a branch', $this->mustGit(['log', '-1', '--format=%s']));
    }

    /** The branch carries its changelog entry, so the merge itself is what is refused. */
    public function testAMergeIntoMasterMadeByHandIsRefusedAndNamesTheGate(): void
    {
        $head = $this->mustGit(['rev-parse', 'HEAD']);
        $this->branchWithChangelog('feature', 'notes.txt', "from the branch\n");
        $this->mustGit(['switch', 'master']);

        [$code, , $err] = $this->git(['merge', '--no-ff', 'feature', '-m', 'Merge branch feature']);

        self::assertNotSame(0, $code, 'A merge into master made by hand must be refused.');
        self::assertStringContainsString('php tools/gate.php land <branch>', $err);
        self::assertSame($head, $this->mustGit(['rev-parse', 'HEAD']));
        self::assertSame($head, $this->mustGit(['rev-parse', 'master']));
    }

    public function testNoVerifyGetsAMergePastTheHook(): void
    {
        $this->branchWithChangelog('feature', 'notes.txt', "from the branch\n");
        $this->mustGit(['switch', 'master']);

        $this->mustGit(['merge', '--no-ff', '--no-verify', 'feature', '-m', 'Merge branch feature']);

        self::assertCount(3, $this->headAndParents());
    }

    /** A conflicted merge is finished with `git commit`, which fires `pre-commit`. */
    public function testAConflictedMergeFinishedByHandIsLetThrough(): void
    {
        $this->branchWithChangelog('feature', 'notes.txt', "from the branch\n");
        $this->stopOnAConflictWith('feature');

        $this->stage('notes.txt', "resolved\n");
        $this->mustGit(['commit', '--no-edit']);

        self::assertCount(3, $this->headAndParents());
    }

    public function testAConflictedMergeFinishedByHandNeedsAChangelogEntry(): void
    {
        $this->mustGit(['switch', '-c', 'feature']);
        $this->stage('notes.txt', "no entry\n");
        $this->mustGit(['commit', '-m', 'feature']);
        $this->stopOnAConflictWith('feature');
        $head = $this->mustGit(['rev-parse', 'HEAD']);
        $this->stage('notes.txt', "resolved\n");

        [$code, , $err] = $this->git(['commit', '--no-edit']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('feature does not change CHANGELOG.md', $err);
        self::assertSame($head, $this->mustGit(['rev-parse', 'HEAD']));

        $this->mustGit(['commit', '--no-edit', '--no-verify']);

        self::assertCount(3, $this->headAndParents());
    }

    public function testNoVerifyGetsPastTheGuard(): void
    {
        $this->stage('notes.txt', "deliberate\n");

        $this->mustGit(['commit', '--no-verify', '-m', 'deliberate commit on master']);

        self::assertSame('deliberate commit on master', $this->mustGit(['log', '-1', '--format=%s']));
    }

    public function testAMergeOnADetachedHeadNeedsNoEntry(): void
    {
        $this->mustGit(['switch', '-c', 'feature']);
        $this->stage('notes.txt', "no entry\n");
        $this->mustGit(['commit', '-m', 'feature']);
        $this->mustGit(['switch', '--detach', 'master']);

        $this->mustGit(['merge', '--no-ff', 'feature', '-m', 'Merge branch feature']);

        self::assertCount(3, $this->headAndParents());
    }

    /** A branch that catches up with master has no changelog entry to write. */
    public function testAMergeOfMasterIntoABranchNeedsNoEntry(): void
    {
        $this->mustGit(['switch', '-c', 'feature']);
        $this->stage('feature.txt', "from the branch\n");
        $this->mustGit(['commit', '-m', 'feature']);
        $this->mustGit(['switch', 'master']);
        $this->stage('notes.txt', "from master\n");
        $this->mustGit(['commit', '--no-verify', '-m', 'move master']);
        $this->mustGit(['switch', 'feature']);

        $this->mustGit(['merge', '--no-ff', 'master', '-m', 'Merge master']);

        self::assertCount(3, $this->headAndParents());
    }

    public function testADetachedHeadIsNotMaster(): void
    {
        $this->mustGit(['switch', '--detach']);
        $this->stage('notes.txt', "detached\n");

        $this->mustGit(['commit', '-m', 'on a detached head']);

        self::assertSame('on a detached head', $this->mustGit(['log', '-1', '--format=%s']));
    }

    /** Leaves master in a merge of `$branch` that stopped on a conflict in notes.txt. */
    private function stopOnAConflictWith(string $branch): void
    {
        $this->mustGit(['switch', 'master']);
        $this->stage('notes.txt', "from master\n");
        $this->mustGit(['commit', '--no-verify', '-m', 'diverge master']);

        [$code] = $this->git(['merge', '--no-ff', $branch, '-m', 'Merge branch ' . $branch]);
        self::assertNotSame(0, $code, 'The fixture must stop on a conflict.');
        self::assertSame('notes.txt', $this->mustGit(['diff', '--name-only', '--diff-filter=U']));
    }

    /** @return list<string> */
    private function headAndParents(): array
    {
        return explode(' ', $this->mustGit(['rev-list', '--parents', '-n', '1', 'HEAD']));
    }

    private function branchWithChangelog(string $branch, string $file, string $contents): void
    {
        $this->mustGit(['switch', '-c', $branch]);
        file_put_contents($this->repo . '/CHANGELOG.md', "# Changelog\n\n- " . $branch . "\n");
        $this->stage($file, $contents);
        $this->mustGit(['add', 'CHANGELOG.md']);
        $this->mustGit(['commit', '-m', $branch]);
    }

    private function stage(string $file, string $contents): void
    {
        file_put_contents($this->repo . '/' . $file, $contents);
        $this->mustGit(['add', $file]);
    }

    /** @param list<string> $args */
    private function mustGit(array $args): string
    {
        [$code, $out, $err] = $this->git($args);
        self::assertSame(0, $code, 'git ' . implode(' ', $args) . "\n" . $err);

        return $out;
    }

    /**
     * Runs git in the scratch repository with argv rather than a shell string.
     *
     * @param list<string> $args
     * @return array{int, string, string} The exit code, then stdout and stderr, trimmed.
     */
    private function git(array $args): array
    {
        $out = $this->createTemporaryFile('trunk-guard-out', 'out.txt');
        $err = $this->createTemporaryFile('trunk-guard-err', 'err.txt');
        $environment = ProcessEnvironment::forChild([]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        try {
            $process = proc_open(
                ['git', ...$args],
                [0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
                $pipes,
                $this->repo,
                $environment->getValue(),
            );
            self::assertIsResource($process);
            $code = proc_close($process);

            return [$code, trim((string) file_get_contents($out)), trim((string) file_get_contents($err))];
        } finally {
            unlink($out);
            unlink($err);
        }
    }
}
