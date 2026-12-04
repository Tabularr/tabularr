<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The `.deb` and `.rpm` payload leaves out every path `.gitattributes` marks `export-ignore`.
 *
 * `deploy/linux/prune-export-ignore.php` applies the list to the stage, and `stage-payload.sh`
 * runs it. These cases run the pruner on PHP_BINARY against the real `.gitattributes`, so they
 * need no Linux, and a stage carrying a marked path fails here before a package ships it.
 */
final class ExportIgnorePayloadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PRUNER = 'deploy/linux/prune-export-ignore.php';

    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The literal paths the real `.gitattributes` marks `export-ignore`.
     *
     * @return list<string>
     */
    private function markedPaths(): array
    {
        $lines = file($this->repositoryRoot() . '/.gitattributes', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        $paths = [];
        foreach ($lines as $line) {
            $fields = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            if (is_array($fields) && $fields !== [] && in_array('export-ignore', $fields, true)) {
                $paths[] = ltrim($fields[0], '/');
            }
        }

        return $paths;
    }

    public function testTheRealListMarksTheAgentFolder(): void
    {
        self::assertContains('.claude', $this->markedPaths(), 'the folder holding the preview servers of a development checkout');
    }

    public function testEveryMarkedPathLeavesTheStageAndEverythingElseStays(): void
    {
        $stage = $this->stageWith([...$this->markedPaths(), 'docs/README.md', 'src/Kernel/Bootstrap.php']);

        [$exit, $output] = $this->runPruner($this->repositoryRoot(), $stage);

        self::assertSame(0, $exit, $output);
        foreach ($this->markedPaths() as $path) {
            self::assertFileDoesNotExist($stage . '/' . $path, $path . ' is marked export-ignore');
        }
        self::assertFileExists($stage . '/docs/README.md');
        self::assertFileExists($stage . '/src/Kernel/Bootstrap.php');
    }

    public function testCheckFailsAStageThatCarriesAMarkedPath(): void
    {
        $stage = $this->stageWith(['.claude/launch.json', 'docs/README.md']);

        [$exit, $output] = $this->runPruner($this->repositoryRoot(), $stage, '--check');

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('.claude', $output);
        self::assertFileExists($stage . '/.claude/launch.json', '--check removes nothing');
    }

    public function testCheckPassesAStageWithNoMarkedPath(): void
    {
        $stage = $this->stageWith(['docs/README.md']);

        [$exit, $output] = $this->runPruner($this->repositoryRoot(), $stage, '--check');

        self::assertSame(0, $exit, $output);
    }

    /** A pattern with a slash is anchored, and one without matches a name at any depth. */
    public function testAnchoringFollowsGit(): void
    {
        $source = $this->sourceWith("docs/private export-ignore\n.claude export-ignore\n");
        $stage = $this->stageWith(['web/docs/private/kept.md', 'src/.claude/gone.md', 'docs/private/gone.md']);

        [$exit, $output] = $this->runPruner($source, $stage);

        self::assertSame(0, $exit, $output);
        self::assertFileExists($stage . '/web/docs/private/kept.md');
        self::assertDirectoryDoesNotExist($stage . '/src/.claude');
        self::assertDirectoryDoesNotExist($stage . '/docs/private');
    }

    /** A pattern the pruner cannot match the way git does stops the build. */
    public function testAPatternGitReadsDifferentlyStopsThePruner(): void
    {
        foreach (["docs/**/drafts export-ignore\n", "drafts/ export-ignore\n", "docs/private -export-ignore\n"] as $attributes) {
            [$exit, $output] = $this->runPruner($this->sourceWith($attributes), $this->stageWith(['docs/README.md']));

            self::assertSame(2, $exit, $attributes . $output);
        }
    }

    public function testStagePayloadRunsThePrunerBeforeVendorIsStaged(): void
    {
        $script = (string) file_get_contents($this->repositoryRoot() . '/deploy/linux/stage-payload.sh');

        $copy = strpos($script, 'cp -R "$APP_ROOT/$item" "$APP_STAGE/"');
        $prune = strpos($script, '"$FRANKENPHP" php-cli "$LINUX_DIR/prune-export-ignore.php"');
        $vendor = strpos($script, 'run_composer install --no-dev');

        self::assertIsInt($copy, 'the allowlist copy has moved');
        self::assertIsInt($prune, 'stage-payload.sh no longer runs the pruner');
        self::assertIsInt($vendor, 'the vendor install has moved');
        self::assertGreaterThan($copy, $prune, 'the pruner must run after the tree is copied');
        self::assertLessThan($vendor, $prune, 'the list describes this repository, not vendor/');
    }

    /**
     * `help/` survives the pruner, and the help build runs after it, so the pruner never sees
     * the build's scratch copy of `site/`, which lives outside the stage.
     */
    public function testTheHelpPagesSurviveThePrunerAndTheSiteCopyNeverEntersTheStage(): void
    {
        $stage = $this->stageWith(['help/index.json', 'help/pages/guides/getting-started/your-first-hour.html', 'src/Kernel/Bootstrap.php']);

        [$exit, $output] = $this->runPruner($this->repositoryRoot(), $stage);

        self::assertSame(0, $exit, $output);
        self::assertFileExists($stage . '/help/index.json', 'help/ is marked export-ignore, so no package would carry it');
        self::assertFileExists($stage . '/help/pages/guides/getting-started/your-first-hour.html');
        self::assertNotContains('help', $this->markedPaths());

        $script = (string) file_get_contents($this->repositoryRoot() . '/deploy/linux/stage-payload.sh');
        $prune = strpos($script, '"$FRANKENPHP" php-cli "$LINUX_DIR/prune-export-ignore.php"');
        $help = strpos($script, 'HELP_SITE="$(mktemp -d /tmp/');
        self::assertIsInt($prune, 'stage-payload.sh no longer runs the pruner');
        self::assertIsInt($help, 'stage-payload.sh no longer makes the help build a scratch copy of site/');
        self::assertGreaterThan($prune, $help, 'the help build runs before the pruner, which then reads a stage it changed');
    }

    /** @param list<string> $files */
    private function stageWith(array $files): string
    {
        $stage = $this->createTemporaryDirectory('export-ignore-stage');
        foreach ($files as $file) {
            $path = $stage . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            if (!str_contains(basename($file), '.')) {
                mkdir($path, 0777, true);
                continue;
            }
            file_put_contents($path, 'content');
        }

        return $stage;
    }

    private function sourceWith(string $attributes): string
    {
        $source = $this->createTemporaryDirectory('export-ignore-source');
        file_put_contents($source . '/.gitattributes', $attributes);

        return $source;
    }

    /** @return array{0: int, 1: string} the exit code and stderr */
    private function runPruner(string $source, string $stage, ?string $flag = null): array
    {
        $command = [PHP_BINARY, $this->repositoryRoot() . '/' . self::PRUNER, '--source=' . $source, '--stage=' . $stage];
        if ($flag !== null) {
            $command[] = $flag;
        }

        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame('', $stdout, 'stage-payload.sh keeps stdout for its key=value output');

        return [proc_close($process), $stderr];
    }
}
