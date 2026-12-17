<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The workflows on GitHub run a stranger's code, so each one reads, holds no secret, and runs only
 * what a full commit hash or a digest names. The build of the runtimes runs only the maintainer's
 * own commits, by its button or a release tag, and may write nothing but the attestation of what it
 * built. The sign-off check runs on real git.
 */
final class GithubChecksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    /**
     * The workflows that build files for a release rather than check a change. A stranger's pull
     * request never starts one.
     */
    private const array BUILDS = ['runtimes.yml'];

    /** How many days a build keeps what it uploads. The build rig takes the files the same day. */
    private const int MOST_RETENTION_DAYS = 7;

    /** A commit by Dependabot carries this author and another address in its sign-off. */
    private const string DEPENDABOT = '49699333+dependabot[bot]@users.noreply.github.com';

    /** @return array<string, array{string, array<mixed>}> */
    public static function workflowProvider(): array
    {
        $found = [];
        foreach ([...(glob(self::ROOT . '/.github/workflows/*.yml') ?: []), ...(glob(self::ROOT . '/.github/workflows/*.yaml') ?: [])] as $path) {
            $text = (string) file_get_contents($path);
            $workflow = Yaml::parse($text);
            self::assertIsArray($workflow);
            $found[basename($path)] = [$text, $workflow];
        }
        self::assertArrayHasKey('checks.yml', $found);

        return $found;
    }

    /** @param array<mixed> $workflow */
    #[DataProvider('workflowProvider')]
    public function testAWorkflowRunsOnAPullRequestAndAPushAlone(string $text, array $workflow): void
    {
        $on = $workflow['on'] ?? null;
        self::assertIsArray($on, 'A workflow names its events as a map.');
        if (self::isBuild($workflow)) {
            self::assertSame(['workflow_dispatch' => null, 'push' => ['tags' => ['v*']]], $on, 'A build starts by its button or a release tag, never by a pull request.');

            return;
        }
        self::assertSame([], array_diff(array_keys($on), ['pull_request', 'push']), 'pull_request_target and workflow_run give a stranger\'s code the repository\'s own token.');
        if (isset($on['push'])) {
            self::assertIsArray($on['push']);
            self::assertSame(['develop', 'master'], $on['push']['branches'] ?? null);
        }
    }

    /** @param array<mixed> $workflow */
    #[DataProvider('workflowProvider')]
    public function testAWorkflowReadsAndHoldsNoSecret(string $text, array $workflow): void
    {
        $permissions = self::isBuild($workflow)
            ? ['contents' => 'read', 'id-token' => 'write', 'attestations' => 'write']
            : ['contents' => 'read'];
        self::assertSame($permissions, $workflow['permissions'] ?? null);
        self::assertDoesNotMatchRegularExpression('/\bsecrets\b|github\.token|GITHUB_TOKEN/', preg_replace('/^\s*#.*$/m', '', $text) ?? '');
        foreach (self::jobs($workflow) as $name => $job) {
            self::assertArrayNotHasKey('permissions', $job, "$name takes the workflow's permissions.");
            self::assertArrayNotHasKey('environment', $job);
            self::assertArrayHasKey('timeout-minutes', $job, "$name must end by itself.");
            $runner = $job['runs-on'] ?? null;
            self::assertIsString($runner);
            self::assertMatchesRegularExpression('/^(ubuntu|windows|macos)-\d/', $runner, "$name runs on a hosted runner of one version.");
        }
    }

    /** @param array<mixed> $workflow */
    #[DataProvider('workflowProvider')]
    public function testEveryActionIsPinnedAndNoCheckoutKeepsTheToken(string $text, array $workflow): void
    {
        $checkouts = 0;
        foreach (self::jobs($workflow) as $job) {
            foreach (self::steps($job) as $step) {
                if (!isset($step['uses'])) {
                    continue;
                }
                self::assertIsString($step['uses']);
                self::assertMatchesRegularExpression('~^[\w.-]+/[\w./-]+@[0-9a-f]{40}$~', $step['uses'], 'A tag can be moved to other code.');
                self::assertMatchesRegularExpression('~' . preg_quote($step['uses'], '~') . ' # v\d~', $text, 'The comment says which version the hash is.');
                if (str_starts_with($step['uses'], 'actions/checkout@')) {
                    $checkouts++;
                    self::assertIsArray($step['with'] ?? null);
                    self::assertFalse($step['with']['persist-credentials'] ?? true);
                }
            }
        }
        self::assertSame(count(self::jobs($workflow)), $checkouts);
    }

    /**
     * A title or a branch name in a `run` text is a command its author wrote.
     *
     * @param array<mixed> $workflow
     */
    #[DataProvider('workflowProvider')]
    public function testNoCommandHoldsAValueAPersonTyped(string $text, array $workflow): void
    {
        foreach (self::jobs($workflow) as $job) {
            foreach (self::steps($job) as $step) {
                $run = $step['run'] ?? '';
                self::assertIsString($run);
                self::assertStringNotContainsString('${{', $run, 'A value reaches a command through `env`.');
            }
        }
    }

    /**
     * A build attests every file the build rig takes from it before it uploads them, and keeps
     * the upload a few days, because the rig refuses a file its attestation does not name.
     */
    public function testABuildAttestsWhatItUploadsAndKeepsItAFewDays(): void
    {
        $builds = array_filter(self::workflowProvider(), static fn(array $found): bool => self::isBuild($found[1]));
        self::assertSame(self::BUILDS, array_keys($builds));
        foreach ($builds as $name => [, $workflow]) {
            foreach (self::jobs($workflow) as $jobName => $job) {
                $attested = null;
                $uploaded = null;
                foreach (self::steps($job) as $step) {
                    $uses = is_string($step['uses'] ?? null) ? $step['uses'] : '';
                    $with = is_array($step['with'] ?? null) ? $step['with'] : [];
                    if (str_starts_with($uses, 'actions/attest-build-provenance@')) {
                        self::assertNull($uploaded, "$name $jobName attests before it uploads.");
                        self::assertIsString($with['subject-path'] ?? null);
                        $attested = array_values(array_filter(array_map('trim', explode("\n", $with['subject-path']))));
                    }
                    if (str_starts_with($uses, 'actions/upload-artifact@')) {
                        self::assertIsInt($with['retention-days'] ?? null, "$name $jobName names how long it keeps its upload.");
                        self::assertGreaterThan(0, $with['retention-days']);
                        self::assertLessThanOrEqual(self::MOST_RETENTION_DAYS, $with['retention-days']);
                        self::assertIsString($with['path'] ?? null);
                        $uploaded = rtrim($with['path'], '/') . '/';
                    }
                }
                self::assertNotNull($attested, "$name $jobName attests what it built.");
                self::assertNotSame([], $attested);
                self::assertNotNull($uploaded, "$name $jobName uploads what it built.");
                foreach ($attested as $subject) {
                    self::assertStringStartsWith($uploaded, $subject, "$name $jobName uploads every file it attests.");
                }
            }
            $concurrency = $workflow['concurrency'] ?? null;
            self::assertIsArray($concurrency);
            self::assertFalse($concurrency['cancel-in-progress'] ?? null, 'A second press never cancels a build halfway.');
        }
    }

    /** The window's tests compile in files from outside its folder. */
    public function testAChangeToAFileTheWindowCompilesInRunsItsTests(): void
    {
        $read = [];
        foreach (glob(self::ROOT . '/desktop/src/*.rs') ?: [] as $path) {
            preg_match_all('~include_(?:str|bytes)!\("\.\./\.\./([^"]+)"~', (string) file_get_contents($path), $matches);
            array_push($read, ...$matches[1]);
        }
        self::assertNotSame([], $read);

        $on = self::workflowProvider()['window.yml'][1]['on'] ?? null;
        self::assertIsArray($on);
        foreach (['pull_request', 'push'] as $event) {
            self::assertIsArray($on[$event]);
            self::assertIsArray($on[$event]['paths'] ?? null);
            foreach ($read as $path) {
                self::assertContains($path, $on[$event]['paths'], $event);
            }
        }
    }

    public function testTheContainerIsPinnedAndCarriesTheSqliteOfTheRuntime(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT . '/.github/ci/Dockerfile');
        preg_match_all('/^FROM (\S+)(?: AS (\S+))?/m', $dockerfile, $stages, PREG_SET_ORDER);
        $names = [];
        foreach ($stages as $stage) {
            if (!in_array($stage[1], $names, true)) {
                self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $stage[1]);
            }
            $names[] = $stage[2] ?? '';
        }
        self::assertSame(['node', 'php-base', 'javascript', 'php'], $names);

        $recipe = json_decode((string) file_get_contents(self::ROOT . '/deploy/linux/frankenphp-build.json'), true);
        self::assertIsArray($recipe);
        $sources = $recipe['sources'] ?? null;
        self::assertIsArray($sources);
        $sqlite = $sources['sqlite'] ?? null;
        self::assertIsArray($sqlite);
        foreach (['url', 'sha256', 'version'] as $key) {
            self::assertIsString($sqlite[$key]);
            self::assertStringContainsString($sqlite[$key], $dockerfile, "The checks build another SQLite than the app's runtime: $key.");
        }
    }

    public function testACommitNeedsTheSignOffOfItsOwnAuthor(): void
    {
        $repo = $this->createTemporaryDirectory('sign-off');
        $stream = self::commit(1, 'base', 'ada@example.invalid', 'base', '')
            . self::commit(2, 'signed', 'ada@example.invalid', "one\n\nSigned-off-by: Ada <Ada@example.invalid>\n", "from :1\n")
            . self::commit(3, 'signed', 'ada@example.invalid', "two\n\nWhy.\n\nCo-Authored-By: Tool <tool@example.invalid>\nSigned-off-by: Ada <ada@example.invalid>\n", "from :2\n")
            . self::commit(4, 'unsigned', 'ada@example.invalid', "three\n", "from :2\n")
            . self::commit(5, 'another', 'ada@example.invalid', "four\n\nSigned-off-by: Bob <bob@example.invalid>\n", "from :1\n")
            . self::commit(6, 'prose', 'ada@example.invalid', "Signed-off-by: Ada <ada@example.invalid> is what I should add\n\nLater.\n", "from :1\n")
            . self::commit(7, 'merged', 'ada@example.invalid', "Merge\n", "from :3\nmerge :1\n")
            . self::commit(8, 'bot', self::DEPENDABOT, "Bump\n\nSigned-off-by: dependabot[bot] <support@github.com>\n", "from :1\n");
        self::assertSame(0, $this->execute(['git', 'init', '-q'], $repo)[0]);
        [$code, , $err] = $this->execute(['git', 'fast-import', '--quiet'], $repo, $stream);
        self::assertSame(0, $code, $err);

        foreach (['signed' => true, 'merged' => true, 'bot' => true, 'unsigned' => false, 'another' => false, 'prose' => false] as $branch => $passes) {
            [$code, $out] = $this->checkSignOff($repo, $branch);
            self::assertSame($passes ? 0 : 1, $code, "$branch\n$out");
            self::assertStringContainsString($passes ? 'Every commit is signed off.' : 'No sign-off by its author:', $out);
        }
        [, $out] = $this->checkSignOff($repo, 'unsigned');
        self::assertStringContainsString(': three', $out);
        self::assertStringNotContainsString(': one', $out, 'A signed commit must not be named.');
        self::assertSame(128, $this->checkSignOff($repo, 'missing')[0], 'An answer about no commit is no pass.');
        $this->allowDeletion($repo);
    }

    /** @return array{int, string} */
    private function checkSignOff(string $repo, string $branch): array
    {
        // Git runs the alias with the shell that comes with it, so the test needs no bash on PATH.
        $script = strtr((string) realpath(self::ROOT . '/.github/ci/check-signoff.sh'), '\\', '/');
        [$code, $out] = $this->execute(['git', '-c', "alias.check=!bash '$script'", 'check', 'base', $branch], $repo);

        return [$code, $out];
    }

    private static function commit(int $mark, string $branch, string $email, string $message, string $parents): string
    {
        return "commit refs/heads/$branch\nmark :$mark\nauthor Ada <$email> " . (1700000000 + $mark) . " +0000\n"
            . 'committer Ada <ada@example.invalid> ' . (1700000000 + $mark) . " +0000\n"
            . 'data ' . strlen($message) . "\n$message\n" . $parents;
    }

    /** @param array<mixed> $workflow */
    private static function isBuild(array $workflow): bool
    {
        $on = $workflow['on'] ?? null;

        return is_array($on) && array_key_exists('workflow_dispatch', $on);
    }

    /**
     * @param array<mixed> $workflow
     * @return array<array<mixed>>
     */
    private static function jobs(array $workflow): array
    {
        $jobs = $workflow['jobs'] ?? null;
        self::assertIsArray($jobs);
        self::assertContainsOnlyArray($jobs);

        return $jobs;
    }

    /**
     * @param array<mixed> $job
     * @return array<array<mixed>>
     */
    private static function steps(array $job): array
    {
        $steps = $job['steps'] ?? null;
        self::assertIsArray($steps);
        self::assertContainsOnlyArray($steps);

        return $steps;
    }

    /** Git writes its objects read-only, and Windows refuses to unlink a read-only file. */
    private function allowDeletion(string $folder): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string} The exit code, stdout, and stderr.
     */
    private function execute(array $command, string $folder, string $input = ''): array
    {
        $files = $this->createTemporaryDirectory('sign-off-io');
        file_put_contents($files . '/in', $input);
        $environment = ProcessEnvironment::forChild([]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            $command,
            [0 => ['file', $files . '/in', 'r'], 1 => ['file', $files . '/out', 'w'], 2 => ['file', $files . '/err', 'w']],
            $pipes,
            $folder,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $code = proc_close($process);

        return [$code, (string) file_get_contents($files . '/out'), (string) file_get_contents($files . '/err')];
    }
}
