<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/git-hooks/css-ownership-guard.sh` checks the staged files, not the checkout. Each case
 * runs real git in a scratch repository whose `core.hooksPath` is this checkout's hook
 * directory. The scratch repository's checker starts this checkout's checker, so the rules
 * and postcss are the real ones and only the fixture tree is small.
 */
#[ReadsFolders('deploy/git-hooks')]
final class CssOwnershipGuardHookTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LAYOUT = "<?php \$cssLayers = [\n    'tokens' => ['tokens'],\n    'components' => ['switch'],\n];\n";

    private const string MANIFEST = '{"files": {"tokens.css": {"kind": "foundation", "owns": []}, '
        . '"switch.css": {"kind": "component", "owns": ["%s"]}}, "features": {}, "families": [], "patterns": {}, '
        . '"exceptions": [], "bannedWords": [], "state": ["is", "has"], "vendor": []}' . "\n";

    private string $repo;

    /** The hook's TMPDIR, so a case can see that the snapshot is gone afterwards. */
    private string $hookTemp;

    protected function setUp(): void
    {
        $this->repo = $this->createTemporaryDirectory('css-guard');
        $this->hookTemp = str_replace('\\', '/', $this->createTemporaryDirectory('css-guard-tmp'));

        $checker = realpath(__DIR__ . '/../../../tools/css-class-ownership.mjs');
        self::assertIsString($checker);
        $this->write('.gitignore', ".commit-stamp\n");
        $this->write('CHANGELOG.md', "# Changelog\n");
        $this->write('tools/css-class-ownership.mjs', 'import {spawnSync} from "node:child_process";' . "\n"
            . 'const run = spawnSync(process.execPath, [' . json_encode($checker, JSON_UNESCAPED_SLASHES) . '], {stdio: "inherit"});' . "\n"
            . "process.exit(run.status ?? 1);\n");
        $this->write('tools/css-ownership.json', sprintf(self::MANIFEST, 'switch'));
        $this->write('src/Web/Views/layout.php', self::LAYOUT);
        $this->write('src/Web/Views/page.php', "<label class=\"switch\"></label>\n");
        $this->write('web/assets/css/app/tokens.css', ":root { --gap: 4px; }\n");
        $this->write('web/assets/css/app/switch.css', ".switch { display: inline-flex; }\n");

        $this->mustGit(['init', '-b', 'master']);
        $this->mustGit(['config', 'user.name', 'Guard Test']);
        $this->mustGit(['config', 'user.email', 'guard@example.invalid']);
        $this->mustGit(['add', '.']);
        $this->mustGit(['commit', '--no-verify', '-m', 'base']);
        $this->mustGit(['switch', '-c', 'feature']);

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

    public function testTheCssHalfOfARenameIsRefusedWhileTheCheckoutIsClean(): void
    {
        $head = $this->mustGit(['rev-parse', 'HEAD']);
        $this->stageRenameStylesheetAndManifest();
        $this->write('src/Web/Views/page.php', "<label class=\"toggle\"></label>\n");

        [$code, , $err] = $this->git(['commit', '-m', 'half a rename']);

        self::assertNotSame(0, $code, 'The staged tree has a class no consumer uses.');
        self::assertStringContainsString('CO7 toggle', $err);
        self::assertStringContainsString('Refused: the CSS class ownership check failed on the staged files', $err);
        self::assertSame($head, $this->mustGit(['rev-parse', 'HEAD']));
        self::assertSame([], $this->leftInHookTemp());
    }

    public function testTheWholeRenameCommits(): void
    {
        $this->stageRenameStylesheetAndManifest();
        $this->write('src/Web/Views/page.php', "<label class=\"toggle\"></label>\n");
        $this->mustGit(['add', 'src/Web/Views/page.php']);

        $this->mustGit(['commit', '-m', 'whole rename']);

        self::assertSame('whole rename', $this->mustGit(['log', '-1', '--format=%s']));
    }

    public function testACleanStagedTreeCommitsWhileTheCheckoutViolates(): void
    {
        $this->write('web/assets/css/app/switch.css', ".switch { display: inline-flex; gap: 4px; }\n");
        $this->mustGit(['add', 'web/assets/css/app/switch.css']);
        $this->write('web/assets/css/app/switch.css', ".switch { display: inline-flex; gap: 4px; }\n.stray { color: red; }\n");

        $this->mustGit(['commit', '-m', 'clean half']);

        self::assertSame('clean half', $this->mustGit(['log', '-1', '--format=%s']));
        self::assertSame([], $this->leftInHookTemp());
    }

    /** A checkout that matches the index is checked in place. */
    public function testAViolationStagedAsItStandsInTheCheckoutIsRefused(): void
    {
        $this->write('web/assets/css/app/switch.css', ".switch { display: inline-flex; }\n.stray { color: red; }\n");
        $this->mustGit(['add', 'web/assets/css/app/switch.css']);

        [$code, , $err] = $this->git(['commit', '-m', 'stray class']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('CO1 stray', $err);
    }

    /** An untracked stylesheet is not in the commit, so the checkout is not the snapshot. */
    public function testAnUntrackedStylesheetIsLeftOutOfTheCheck(): void
    {
        $this->write('web/assets/css/app/switch.css', ".switch { display: inline-flex; gap: 4px; }\n");
        $this->mustGit(['add', 'web/assets/css/app/switch.css']);
        $this->write('web/assets/css/app/unlisted.css', ".unlisted { color: red; }\n");

        $this->mustGit(['commit', '-m', 'untracked sibling']);

        self::assertSame('untracked sibling', $this->mustGit(['log', '-1', '--format=%s']));
    }

    public function testTheIndexNamedByGitIndexFileIsTheOneChecked(): void
    {
        $index = $this->createTemporaryFile('css-guard-index', 'index');
        self::assertTrue(copy($this->repo . '/.git/index', $index));
        $blob = $this->mustGit(['hash-object', '-w', '--stdin'], [], ".switch { display: inline-flex; }\n.stray { color: red; }\n");
        $scratch = ['GIT_INDEX_FILE' => str_replace('\\', '/', $index)];
        $this->mustGit(['update-index', '--cacheinfo', '100644,' . $blob . ',web/assets/css/app/switch.css'], $scratch);

        [$code, , $err] = $this->git(['hook', 'run', 'pre-commit'], $scratch);
        [$ownCode] = $this->git(['hook', 'run', 'pre-commit']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('CO1 stray', $err);
        self::assertSame(0, $ownCode, 'The repository index stages nothing and has nothing to check.');
    }

    public function testAWorktreeChecksItsOwnStagedFiles(): void
    {
        $worktree = $this->createTemporaryDirectory('css-guard-worktree') . '/side';
        $this->mustGit(['worktree', 'add', '-b', 'side', str_replace('\\', '/', $worktree)]);
        file_put_contents($worktree . '/web/assets/css/app/switch.css', ".switch { display: inline-flex; }\n.stray { color: red; }\n");
        $this->mustGit(['add', 'web/assets/css/app/switch.css'], [], null, $worktree);
        file_put_contents($worktree . '/web/assets/css/app/switch.css', ".switch { display: inline-flex; }\n");

        [$code, , $err] = $this->git(['commit', '-m', 'stray in a worktree'], [], null, $worktree);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('CO1 stray', $err);
        self::assertSame([], $this->leftInHookTemp());
    }

    private function stageRenameStylesheetAndManifest(): void
    {
        $this->write('web/assets/css/app/switch.css', ".toggle { display: inline-flex; }\n");
        $this->write('tools/css-ownership.json', sprintf(self::MANIFEST, 'toggle'));
        $this->mustGit(['add', 'web/assets/css/app/switch.css', 'tools/css-ownership.json']);
    }

    /** @return list<string> */
    private function leftInHookTemp(): array
    {
        $entries = scandir($this->hookTemp);
        self::assertIsArray($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->repo . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function mustGit(array $args, array $env = [], ?string $stdin = null, ?string $cwd = null): string
    {
        [$code, $out, $err] = $this->git($args, $env, $stdin, $cwd);
        self::assertSame(0, $code, 'git ' . implode(' ', $args) . "\n" . $err);

        return $out;
    }

    /**
     * Runs git with argv rather than a shell string, with the hook's TMPDIR set.
     *
     * @param list<string> $args
     * @param array<string, string> $env Variables added to the inherited environment.
     * @return array{int, string, string} The exit code, then stdout and stderr, trimmed.
     */
    private function git(array $args, array $env = [], ?string $stdin = null, ?string $cwd = null): array
    {
        $in = $this->createTemporaryFile('css-guard-in', 'in.txt');
        $out = $this->createTemporaryFile('css-guard-out', 'out.txt');
        $err = $this->createTemporaryFile('css-guard-err', 'err.txt');
        file_put_contents($in, $stdin ?? '');
        $environment = ProcessEnvironment::forChild(['TMPDIR' => $this->hookTemp, ...$env]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            ['git', ...$args],
            [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            $cwd ?? $this->repo,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $code = proc_close($process);

        return [$code, trim((string) file_get_contents($out)), trim((string) file_get_contents($err))];
    }
}
