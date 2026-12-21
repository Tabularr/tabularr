<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The menu, the targets, and the release check of `deploy/build.ps1`, which `deploy/build.cmd` runs
 * when the maintainer double-clicks it.
 *
 * Each run copies the script into a throwaway git repository with the few files its check reads, and
 * passes `-CheckOnly`, so the script checks and says what it would build but builds nothing. A driver
 * script defines a stand-in `wsl.exe` function, which PowerShell finds before the real program, so no
 * run reaches a WSL distribution and every Linux tool reads as installed there.
 */
final class BuildScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** What the release builds on a PC that has no arm64 runtime. */
    private const string RELEASE_WITHOUT_ARM64 = 'the sources of the Windows and macOS runtimes, the Windows installer, the Debian package, '
        . 'the RPM package, the Arch package, the macOS server tarball, and the amd64 container image';

    private string $root = '';

    private string $scratch = '';

    /**
     * Git writes its objects read-only, which the temporary folder's cleanup cannot delete on Windows.
     */
    protected function tearDown(): void
    {
        if ($this->scratch === '') {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->scratch, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    /**
     * Each choice of the menu, the answer to the question about a test package, and what the run
     * then builds. The release asks no question, because a release carries the keys.
     *
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function menuChoices(): iterable
    {
        yield 'Windows installer, Enter' => ["1\n\n", 'the Windows installer', true, false];
        yield 'Debian package, no' => ["2\nno\n", 'the Debian package', true, false];
        yield 'RPM package, yes' => ["3\nyes\n", 'the RPM package', true, true];
        yield 'Arch package, Y' => ["4\nY\n", 'the Arch package', true, true];
        yield 'all four, Enter' => ["5\n\n", 'the Windows installer, the Debian package, the RPM package, and the Arch package', true, false];
        yield 'all four, yes' => ["5\nyes\n", 'the Windows installer, the Debian package, the RPM package, and the Arch package', true, true];
        yield 'amd64 image' => ["6\n\n", 'the amd64 container image', true, false];
        yield 'arm64 image' => ["7\nn\n", 'the arm64 container image', true, false];
        yield 'both images' => ["8\ny\n", 'the amd64 and arm64 container images', true, true];
        yield 'macOS server tarball' => ["9\n\n", 'the macOS server tarball', true, false];
        yield 'everything a release needs' => ["10\n", self::RELEASE_WITHOUT_ARM64, false, false];
    }

    #[DataProvider('menuChoices')]
    public function testEachMenuChoiceBuildsWhatItsLineSays(string $answers, string $builds, bool $asked, bool $testPackage): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-CheckOnly'], $answers);

        self::assertStringContainsString('Tabularr - what would you like to build?', $run['output']);
        self::assertStringContainsString("[build] this run builds {$builds}.", $run['output']);
        self::assertSame($asked, str_contains($run['output'], 'Build a test package without the TMDB and TheTVDB project keys?'), $run['output']);
        self::assertSame($testPackage, str_contains($run['output'], '[build] a test package, without the TMDB and TheTVDB project keys'), $run['output']);
        if ($asked) {
            self::assertStringContainsString('connections work only with a key the person enters', $run['output'], 'The question does not say what a test package lacks.');
        }
        self::assertStringNotContainsString('[build] built ', $run['output'], 'A check built something.');
    }

    /**
     * An answer that is neither yes nor no is asked again, and the end of the input is no.
     */
    public function testAnAnswerThatIsNeitherYesNorNoIsAskedAgain(): void
    {
        $this->requireWindows();
        $again = $this->runScript(['-CheckOnly'], "2\nmaybe\nyes\n");
        self::assertStringContainsString("'maybe' is not yes or no.", $again['output']);
        self::assertStringContainsString('[build] a test package, without the TMDB and TheTVDB project keys', $again['output']);

        $ended = $this->runScript(['-CheckOnly'], "2\n");
        self::assertStringContainsString('[build] this run builds the Debian package.', $ended['output']);
        self::assertStringNotContainsString('[build] a test package', $ended['output']);
    }

    /**
     * A choice the menu does not offer stops the script before it checks anything.
     */
    public function testAChoiceTheMenuDoesNotOfferBuildsNothing(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-CheckOnly'], "11\n");

        self::assertSame(2, $run['exit'], $run['output']);
        self::assertStringContainsString("'11' is not one of the choices.", $run['output']);
        self::assertStringNotContainsString('this run builds', $run['output']);
    }

    /**
     * Without the arm64 runtime, the release's check says in one sentence that the arm64 image and
     * its runtime's sources need a Mac with Apple silicon, before anything is built, and the run builds the
     * rest. It names the Mac app and its disk image, which only a Mac makes, as still missing.
     */
    public function testTheReleaseSaysWhatThisPcCannotBuildBeforeItBuilds(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Target', 'release', '-CheckOnly'], '');

        $sentence = $this->lineWith($run['output'], 'frankenphp-linux-aarch64');
        self::assertStringContainsString('a Mac with Apple silicon builds in an arm64 Linux virtual machine', $sentence);
        self::assertStringEndsWith('.', $sentence);
        self::assertSame(0, substr_count(rtrim($sentence, '.'), '. '), 'The arm64 runtime is named in more than one sentence: ' . $sentence);
        self::assertLessThan(
            strpos($run['output'], '[build] this run builds'),
            strpos($run['output'], $sentence),
            'The check named the arm64 runtime only after the plan.',
        );
        self::assertStringContainsString('[build] this run builds ' . self::RELEASE_WITHOUT_ARM64 . '.', $run['output']);
        self::assertStringNotContainsString('Cannot build yet', $this->section($run['output'], $sentence), 'The missing arm64 runtime stopped the release.');
        self::assertStringContainsString('deploy/macos/assemble-app.sh', $run['output']);
        // The scratch repository counts one commit, so the build number is 1 whatever the release is.
        self::assertStringContainsString('Tabularr-' . AppVersion::VERSION . '.1-' . AppVersion::CHANNEL . '.dmg', $run['output']);
        self::assertStringContainsString('deploy\\repository\\repository.ps1 sign -Version ' . AppVersion::VERSION . '.1~' . AppVersion::CHANNEL, $run['output']);
        self::assertStringContainsString('php tools/prepare-release.php --release=' . AppVersion::VERSION . '-' . AppVersion::CHANNEL . ' --from=deploy', $run['output']);
    }

    /**
     * With the arm64 runtime and its sources copied in, the release builds both images and says
     * nothing about the Mac that builds the arm64 runtime.
     */
    public function testWithTheArm64RuntimeTheReleaseBuildsBothImages(): void
    {
        $this->requireWindows();
        $root = $this->checkout();
        mkdir($root . '/deploy/linux/dist', 0o777, true);
        file_put_contents($root . '/deploy/linux/dist/frankenphp-linux-aarch64', 'stand-in');
        file_put_contents($root . '/deploy/linux/dist/frankenphp-linux-aarch64-sources.tar', 'stand-in');

        $run = $this->runScript(['-Target', 'release', '-CheckOnly'], '');

        self::assertStringContainsString(
            '[build] this run builds the sources of the Windows and macOS runtimes, the Windows installer, the Debian package, '
            . 'the RPM package, the Arch package, the macOS server tarball, and the amd64 and arm64 container images.',
            $run['output'],
        );
        self::assertStringNotContainsString('in an arm64 Linux virtual machine', $run['output']);
    }

    /**
     * The release carries the provider keys and is built from committed files, and its check
     * refuses a test package and a changed checkout before anything is built.
     */
    public function testTheReleaseRefusesATestPackageAndAChangedCheckout(): void
    {
        $this->requireWindows();
        $test = $this->runScript(['-Target', 'release', '-WithoutProviderKeys', '-CheckOnly'], '');
        self::assertSame(1, $test['exit'], $test['output']);
        self::assertStringContainsString('-Target release builds the files of a release, which carry the TMDB and TheTVDB project keys.', $test['output']);

        file_put_contents($this->checkout() . '/stray-notes.txt', "x\n");
        $changed = $this->runScript(['-Target', 'release', '-CheckOnly'], '');
        self::assertSame(1, $changed['exit'], $changed['output']);
        self::assertStringContainsString('The checkout has uncommitted changes', $changed['output']);
        self::assertStringContainsString('Cannot build yet', $changed['output']);
    }

    /**
     * The release builds every file from the pinned runtimes, so it takes none of the options that
     * swap one in or reuse an earlier stage, and it picks the image architectures itself.
     */
    public function testTheReleaseRefusesTheOptionsThatChangeWhatItBuilds(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Target', 'release', '-SkipComposer', '-Arch', 'amd64', '-CheckOnly'], '');

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('-Target release builds every file from the pinned runtimes', $run['output']);
    }

    /**
     * "All four of the above" may be a test package now, because "Everything a release needs" is
     * what builds a release.
     */
    public function testAllFourPackagesMayBeATestPackage(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Target', 'all', '-WithoutProviderKeys', '-CheckOnly'], '');

        self::assertStringNotContainsString('-Target all', $run['output']);
        self::assertStringContainsString('[build] a test package, without the TMDB and TheTVDB project keys', $run['output']);
    }

    /**
     * An image for arm64 alone, or both images, needs the arm64 runtime, so its check stops on this
     * PC and names where the runtime is built.
     */
    public function testAnArm64ImageAloneStopsWithoutTheRuntime(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Target', 'docker', '-Arch', 'both', '-CheckOnly'], '');

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('Cannot build yet', $run['output']);
        $sentence = $this->lineWith($run['output'], 'frankenphp-linux-aarch64');
        self::assertStringContainsString('a Mac with Apple silicon builds in an arm64 Linux virtual machine', $sentence);
        self::assertSame(0, substr_count(rtrim($sentence, '.'), '. '), 'The arm64 runtime is named in more than one sentence: ' . $sentence);
        self::assertCount(1, preg_grep('/frankenphp-linux-aarch64/', explode("\n", $run['output'])) ?: [], 'The arm64 runtime is named on more than one line.');
    }

    /**
     * A missing key file names the menu's answer as well as the option, for whoever started the
     * script by double-clicking it.
     */
    public function testAMissingKeyFileNamesTheMenusTestPackage(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-CheckOnly'], "2\n\n", $this->scratch() . '/no-such-keys.json');

        self::assertStringContainsString('There is no provider key file at', $run['output']);
        self::assertStringContainsString('answer yes when the menu asks whether to build a test package', $run['output']);
    }

    /**
     * The help names every target, and the macOS server tarball and the release among them.
     */
    public function testTheHelpNamesEveryTarget(): void
    {
        $script = $this->script();
        preg_match("/\\[ValidateSet\\(([^)]*)\\)\\]\\s*\\[string\\]\\s*\\\$Target/", $script, $set);
        $targets = array_map(static fn(string $one): string => trim($one, " '"), explode(',', $set[1] ?? ''));
        preg_match('/\.SYNOPSIS(.*?)\.DESCRIPTION/s', $script, $synopsis);
        preg_match('/\.PARAMETER Target(.*?)\.PARAMETER/s', $script, $help);

        self::assertSame(['windows', 'deb', 'rpm', 'arch', 'all', 'docker', 'macos', 'release'], $targets);
        foreach ($targets as $target) {
            self::assertMatchesRegularExpression('/(?<![\w-])' . $target . '(?![\w-])/', $help[1] ?? '', "The help of -Target does not name {$target}.");
        }
        self::assertStringContainsString('macOS server tarball', $synopsis[1] ?? '');
        self::assertStringContainsString('everything a release needs', strtolower(preg_replace('/\s+/', ' ', $synopsis[1] ?? '') ?? ''));
    }

    /**
     * docs/PACKAGING.md has one row for each choice of the menu, with its words and the target it
     * builds, so the page describes the menu as it is.
     */
    public function testThePackagingPageDescribesEveryChoiceOfTheMenu(): void
    {
        preg_match_all("/@\\{ Choice = '(\\d+)'; Target = '(\\w+)'; Arch = '(\\w*)'; Label = '([^']+)' \\}/", $this->script(), $choices, PREG_SET_ORDER);
        $page = (string) file_get_contents($this->repository() . '/docs/PACKAGING.md');

        self::assertCount(10, $choices);
        foreach ($choices as [, $choice, $target, $arch, $label]) {
            $command = '`-Target ' . $target . ($arch === '' ? '' : ' -Arch ' . $arch) . '`';
            self::assertStringContainsString("| {$choice} | {$label} | {$command} |", $page, "docs/PACKAGING.md has no row for choice {$choice}.");
        }
    }

    private function requireWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The script runs under Windows PowerShell.');
        }
    }

    private function repository(): string
    {
        return dirname(__DIR__, 3);
    }

    private function script(): string
    {
        return str_replace("\r", '', (string) file_get_contents($this->repository() . '/deploy/build.ps1'));
    }

    private function scratch(): string
    {
        if ($this->scratch === '') {
            $this->scratch = str_replace('/', '\\', $this->createTemporaryDirectory('build-script'));
        }

        return $this->scratch;
    }

    /**
     * A git repository with one commit, holding the script and the files its check reads: the
     * version, the build-number base, two made-up update keys, and stand-ins for the checks of the
     * Windows SQLite build and of the C++ runtime.
     */
    private function checkout(): string
    {
        if ($this->root !== '') {
            return $this->root;
        }
        $this->root = $this->scratch() . '\\repo';
        foreach (['deploy/windows/sqlite', 'deploy/windows/installer', 'src/Core', 'src/Updates'] as $folder) {
            mkdir($this->root . '/' . $folder, 0o777, true);
        }
        copy($this->repository() . '/deploy/build.ps1', $this->root . '/deploy/build.ps1');
        copy($this->repository() . '/src/Core/AppVersion.php', $this->root . '/src/Core/AppVersion.php');
        file_put_contents($this->root . '/deploy/build-number-base', "0\n");
        file_put_contents($this->root . '/deploy/windows/sqlite/build-sqlite.ps1', "param([switch] \$CheckOnly)\n");
        // The C++ runtime check answers nothing missing, as the SQLite one does; VcRuntimeCheckTest holds it.
        file_put_contents($this->root . '/deploy/windows/installer/vc-runtime.ps1', "function Get-VcRedistRoots { @() }\nfunction Find-VcRedistDir([string[]] \$roots) { }\nfunction Get-VcRuntimeProblem([string] \$redistDir, [version] \$toolset) { }\n");
        file_put_contents($this->root . '/deploy/windows/frankenphp-files.json', "{\"vc_toolset\": \"14.52\"}\n");
        file_put_contents($this->root . '/src/Updates/release-signing-keys.txt', "ssh-ed25519 AAAAmadeupone one\nssh-ed25519 AAAAmadeuptwo two\n");
        file_put_contents($this->root . '/.gitignore', "deploy/linux/dist/\n");
        foreach ([['init', '-q', '-b', 'master'], ['add', '-A'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-q', '-m', 'Start']] as $arguments) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $code);
            self::assertSame(0, $code, implode("\n", $output));
        }

        return $this->root;
    }

    /**
     * Runs the copied script through a driver that defines the stand-in `wsl.exe`, with `$answers`
     * as its input and a key file of made-up keys unless `$keys` names another.
     *
     * @param list<string> $arguments
     * @return array{exit: int, output: string}
     */
    private function runScript(array $arguments, string $answers, ?string $keys = null): array
    {
        $root = $this->checkout();
        $scratch = $this->scratch();
        if ($keys === null) {
            $keys = $scratch . '\\made-up-keys.json';
            file_put_contents($keys, '{"themoviedb": "madeUpTmdbKey0123456789", "thetvdb": "madeUpTvdbKey0123456789"}');
        }
        // A name such as -CheckOnly goes in bare, because a quoted one is a positional value.
        $quoted = implode(' ', array_map(
            static fn(string $one): string => preg_match('/^-\w+$/D', $one) === 1 ? $one : "'" . str_replace("'", "''", $one) . "'",
            $arguments,
        ));
        $driver = $scratch . '\\driver.ps1';
        file_put_contents($driver, implode("\n", [
            'function wsl.exe {',
            '    $global:LASTEXITCODE = 0',
            "    if (\$args -contains '-l') { 'Debian' } elseif (\$args -contains 'wslpath') { '/mnt/stand-in' }",
            '}',
            "try { & '{$root}\\deploy\\build.ps1' {$quoted}; exit \$LASTEXITCODE } catch { \$_; exit 99 }",
            '',
        ]));
        $input = $scratch . '\\answers.txt';
        $output = $scratch . '\\output.txt';
        file_put_contents($input, $answers);
        file_put_contents($output, '');

        $inherited = ProcessEnvironment::shapeForChild(getenv());
        unset($inherited['TABULARR_PROVIDER_KEYS']);
        $environment = ProcessEnvironment::spawnable(array_replace($inherited, ['TABULARR_PROVIDER_KEYS' => $keys]));
        self::assertTrue($environment->isSuccess(), $environment->getMessage());

        $process = proc_open(
            ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $driver],
            [0 => ['file', $input, 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $pipes,
            $scratch,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $exit = proc_close($process);

        return ['exit' => $exit, 'output' => str_replace("\r", '', (string) file_get_contents($output))];
    }

    private function lineWith(string $output, string $needle): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, $needle)) {
                return trim($line, " -\t");
            }
        }
        self::fail("No line names {$needle}:\n{$output}");
    }

    /** The output from the line holding `$needle` to the next blank line. */
    private function section(string $output, string $needle): string
    {
        $start = (int) strrpos(substr($output, 0, (int) strpos($output, $needle)), "\n\n");

        return substr($output, $start, (int) strpos($output . "\n\n", "\n\n", (int) strpos($output, $needle)) - $start);
    }
}
