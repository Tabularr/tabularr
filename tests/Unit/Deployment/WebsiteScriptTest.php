<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/website.ps1` and `deploy/website.cmd`, which build and upload the three websites.
 *
 * Each run copies both files into a throwaway git repository and puts a stand-in `php.cmd` first on
 * the PATH. The stand-in writes the folder it ran in and its arguments into a record file, and runs
 * nothing, so no choice can connect to a host here. A choice is right when the record holds exactly
 * the command the README names for it, and an upload or a rollback is right when the record stays
 * empty for every answer but yes.
 */
final class WebsiteScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    private string $record = '';

    private string $bin = '';

    /**
     * Git writes its objects read-only, which the temporary folder's cleanup cannot delete on Windows.
     */
    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    /**
     * The wrapper runs `website.ps1` with the execution policy bypassed, passes every argument it was
     * given straight through, and pauses at the end, as `build.cmd` does for `build.ps1`.
     */
    public function testTheCommandFileRunsTheScriptWithItsArgumentsAndPauses(): void
    {
        $lines = array_values(array_filter(
            explode("\n", str_replace("\r", '', (string) file_get_contents($this->repository() . '/deploy/website.cmd'))),
            static fn(string $line): bool => $line !== '' && !preg_match('/^(@echo off|REM\b)/i', $line),
        ));

        self::assertSame(
            ['powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0website.ps1" %*', 'echo.', 'pause'],
            $lines,
        );
    }

    /**
     * The script starts no program of its own but `php` and `git`, so every command it can run is a
     * php command the choices name, and it never chooses the hosts' file itself.
     */
    public function testTheScriptStartsNoProgramButPhpAndGit(): void
    {
        $code = $this->codeLines((string) file_get_contents($this->repository() . '/deploy/website.ps1'));

        $calls = [];
        foreach ($code as $line) {
            if (preg_match_all('/(?<![\w&])&\s+(\S+)/', $line, $found) > 0) {
                array_push($calls, ...$found[1]);
            }
            self::assertDoesNotMatchRegularExpression(
                '/\b(Start-Process|Invoke-Expression|iex|Invoke-WebRequest|Invoke-RestMethod|ssh|scp|sftp|cmd(\.exe)?)\b|--config|TABULARR_UPLOAD_CONFIG\s*=/i',
                $line,
                'The script runs something other than php and git, or names the hosts\' file itself.',
            );
        }
        sort($calls);

        self::assertSame(['$script:php', 'git', 'git'], $calls);
    }

    /**
     * Each of the six choices of the menu runs the one command that does what its sentence says.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function menuChoices(): iterable
    {
        yield 'build tabularr.com as a preview' => ["1\n1\n1\n", '~^site/bin/build-release\.php --out=site/build/site-\d{8}-\d{6} --preview$~'];
        yield 'build presets.tabularr.com as a release' => ["2\n1\n2\n", '~^presets/bin/build\.php --out=site/build/presets-\d{8}-\d{6}$~'];
        yield 'build feedback.tabularr.com as a preview' => ["3\n1\n\n", '~^feedback/bin/build\.php --out=site/build/feedback-\d{8}-\d{6} --preview$~'];
        yield 'show what an upload would do' => ["3\n2\n", '~^tools/upload-website\.php feedback --dry-run$~'];
        yield 'upload and make it live' => ["1\n3\nyes\n", '~^tools/upload-website\.php site$~'];
        yield 'show which upload is live' => ["2\n4\n", '~^tools/upload-website\.php presets status$~'];
        yield 'check the live website' => ["3\n5\n", '~^tools/upload-website\.php feedback check$~'];
        yield 'go back to the upload before' => ["1\n6\nyes\n", '~^tools/upload-website\.php site rollback$~'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('menuChoices')]
    public function testEachMenuChoiceRunsItsCommandFromTheRepositoryRoot(string $answers, string $command): void
    {
        $this->requireWindows();
        $run = $this->runScript([], $answers);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertCount(1, $run['record'], $run['output']);
        [$folder, $arguments] = $run['record'][0];
        self::assertSame(strtolower($this->root), strtolower($folder));
        self::assertMatchesRegularExpression($command, $arguments);
        $title = ['1' => 'tabularr.com', '2' => 'presets.tabularr.com', '3' => 'feedback.tabularr.com'][$answers[0]];
        self::assertStringContainsString("What would you like to do with {$title}?", $run['output']);
        self::assertStringContainsString('php ' . $arguments, $run['output']);
        self::assertStringNotContainsString('refuses a release', $run['output'], 'A clean checkout on master was shown as changed.');
        self::assertStringNotContainsString('built only from master', $run['output'], 'A checkout on master was shown as on another branch.');
        self::assertLessThan(strpos($run['output'], 'STAND-IN PHP RAN'), strpos($run['output'], 'php ' . $arguments), 'The command is shown only after it ran.');
    }

    /**
     * From a terminal the website and the choice are arguments, `-DryRun` adds `--dry-run` to an
     * upload command, and a build without `-Release` is a preview.
     */
    public function testEveryActionFromATerminalRunsItsCommand(): void
    {
        $this->requireWindows();
        $expected = [];
        $runs = [];
        foreach (['site' => 'site/bin/build-release.php', 'presets' => 'presets/bin/build.php', 'feedback' => 'feedback/bin/build.php'] as $site => $builder) {
            $runs[] = "-Website $site -Action build";
            $expected[] = "~^{$builder} --out=site/build/{$site}-\\d{8}-\\d{6} --preview$~";
            $runs[] = "-Website $site -Action build -Release";
            $expected[] = "~^{$builder} --out=site/build/{$site}-\\d{8}-\\d{6}$~";
            foreach (['dry-run' => ' --dry-run', 'upload' => '', 'status' => ' status', 'check' => ' check', 'rollback' => ' rollback'] as $action => $tail) {
                $runs[] = "-Website $site -Action $action";
                $expected[] = '~^' . preg_quote("tools/upload-website.php {$site}{$tail}", '~') . '$~';
                $runs[] = "-Website $site -Action $action -DryRun";
                $expected[] = '~^' . preg_quote('tools/upload-website.php ' . $site . ($tail === ' --dry-run' ? $tail : $tail . ' --dry-run'), '~') . '$~';
            }
        }

        $answers = str_repeat("yes\n", 12);
        $run = $this->driver($runs, $answers);

        self::assertCount(count($expected), $run['record'], $run['output']);
        foreach ($expected as $index => $pattern) {
            self::assertMatchesRegularExpression($pattern, $run['record'][$index][1], $runs[$index]);
        }
    }

    /**
     * An upload and a rollback run nothing on any answer but yes, and an empty answer or the end of
     * the input is no answer.
     */
    public function testUploadAndRollbackRunNothingWithoutYes(): void
    {
        $this->requireWindows();
        $refusals = ['no', '', 'y', 'ye', 'yes please', 'yess', 'ok', 'Y'];
        $runs = [];
        foreach (['upload', 'rollback'] as $action) {
            foreach ($refusals as $_) {
                $runs[] = "-Website presets -Action $action";
                $runs[] = "-Website site -Action $action -DryRun";
            }
        }
        $answers = '';
        foreach ([1, 2] as $_) {
            foreach ($refusals as $answer) {
                $answers .= "$answer\n$answer\n";
            }
        }

        $run = $this->driver($runs, $answers);

        self::assertSame([], $run['record'], $run['output']);
        self::assertStringContainsString('Nothing was uploaded', $run['output']);
        self::assertStringContainsString('Nothing was changed', $run['output']);

        $menu = $this->runScript([], "2\n3\nno\n");
        self::assertSame([], $menu['record'], $menu['output']);
        $menu = $this->runScript([], "1\n6\n");
        self::assertSame([], $menu['record'], $menu['output']);

        $yes = $this->driver(['-Website feedback -Action upload', '-Website feedback -Action rollback'], "  YES \nyes\n");
        self::assertCount(2, $yes['record'], $yes['output']);
    }

    /**
     * `website.cmd`, started with arguments as a terminal starts it, hands them to the script.
     */
    public function testTheCommandFilePassesItsArgumentsThrough(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Website', 'feedback', '-Action', 'status'], '', true);

        self::assertCount(1, $run['record'], $run['output']);
        self::assertSame('tools/upload-website.php feedback status', $run['record'][0][1]);
        self::assertStringContainsString('Press any key', $run['output']);
    }

    /**
     * The exit code of the php command is the script's own, and a failure says so in a sentence.
     */
    public function testTheCommandsExitCodeIsTheScripts(): void
    {
        $this->requireWindows();
        $run = $this->runScript(['-Website', 'site', '-Action', 'check'], '', false, 3);

        self::assertSame(3, $run['exit'], $run['output']);
        self::assertStringContainsString('exit code 3', $run['output']);
    }

    /**
     * Before an upload or a release build from a checkout with changed files, the script shows
     * `git status --short` and says the build refuses it, and a preview build says nothing of it.
     */
    public function testAReleaseFromAChangedCheckoutShowsTheChanges(): void
    {
        $this->requireWindows();
        file_put_contents($this->checkout() . '/stray-notes.txt', "x\n");

        $upload = $this->runScript(['-Website', 'site', '-Action', 'upload'], "no\n");
        self::assertStringContainsString('?? stray-notes.txt', $upload['output']);
        self::assertStringContainsString('refuses a release from a checkout with changed files', $upload['output']);

        $release = $this->runScript(['-Website', 'presets', '-Action', 'build', '-Release'], '');
        self::assertStringContainsString('?? stray-notes.txt', $release['output']);

        $preview = $this->runScript(['-Website', 'presets', '-Action', 'build'], '');
        self::assertStringNotContainsString('stray-notes.txt', $preview['output']);
        self::assertStringNotContainsString('refuses a release', $preview['output']);
    }

    /**
     * Without php on the PATH the script names what to install and runs nothing.
     */
    public function testWithoutPhpItNamesWhatToInstall(): void
    {
        $this->requireWindows();
        $windows = (string) getenv('SystemRoot');
        $run = $this->runScript(['-Website', 'site', '-Action', 'status'], '', false, 0, $windows . '\\System32;' . $windows . '\\System32\\WindowsPowerShell\\v1.0');

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertSame([], $run['record']);
        self::assertStringContainsString('php was not found on the PATH', $run['output']);
        self::assertStringContainsString('https://windows.php.net/download', $run['output']);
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

    /**
     * A git repository on master with one commit, holding the two files under `deploy/`.
     */
    private function checkout(): string
    {
        if ($this->root !== '') {
            return $this->root;
        }
        $scratch = $this->createTemporaryDirectory('website-script');
        $this->root = str_replace('/', '\\', $scratch . '/repo');
        $this->bin = str_replace('/', '\\', $scratch . '/bin');
        $this->record = $scratch . '/record.txt';
        mkdir($this->root . '/deploy', 0o777, true);
        mkdir($this->bin);
        foreach (['website.ps1', 'website.cmd'] as $file) {
            copy($this->repository() . '/deploy/' . $file, $this->root . '/deploy/' . $file);
        }
        mkdir($scratch . '/.tabularr');
        file_put_contents($scratch . '/.tabularr/website-upload.json', "{}\n");
        file_put_contents(
            $this->bin . '/php.cmd',
            "@echo off\r\n>>\"%WEBSITE_TEST_RECORD%\" echo(%CD%^|%*\r\necho STAND-IN PHP RAN\r\nexit /b %WEBSITE_TEST_EXIT%\r\n",
        );
        foreach ([['init', '-q', '-b', 'master'], ['add', '-A'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-q', '-m', 'Start']] as $arguments) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $code);
            self::assertSame(0, $code, implode("\n", $output));
        }

        return $this->root;
    }

    /**
     * Runs the copied script, or the copied `.cmd` with `$viaCmd`, with `$answers` as its input.
     *
     * @param list<string> $arguments
     * @return array{exit: int, output: string, record: list<array{string, string}>}
     */
    private function runScript(array $arguments, string $answers, bool $viaCmd = false, int $phpExit = 0, ?string $path = null): array
    {
        $root = $this->checkout();
        $command = $viaCmd
            ? ['cmd.exe', '/d', '/c', $root . '\\deploy\\website.cmd', ...$arguments]
            : ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $root . '\\deploy\\website.ps1', ...$arguments];

        return $this->spawn($command, $answers, $phpExit, $path);
    }

    /**
     * Runs the copied script once for each argument line inside one PowerShell, which reads the
     * answers in order, so many runs cost one start of PowerShell.
     *
     * @param list<string> $runs
     * @return array{exit: int, output: string, record: list<array{string, string}>}
     */
    private function driver(array $runs, string $answers): array
    {
        $root = $this->checkout();
        $body = '';
        foreach ($runs as $line) {
            $body .= "& '{$root}\\deploy\\website.ps1' {$line}\n";
        }
        $driver = dirname($this->record) . '/driver.ps1';
        file_put_contents($driver, $body);

        return $this->spawn(['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $driver], $answers, 0, null);
    }

    /**
     * @param list<string> $command
     * @return array{exit: int, output: string, record: list<array{string, string}>}
     */
    private function spawn(array $command, string $answers, int $phpExit, ?string $path): array
    {
        @unlink($this->record);
        $input = dirname($this->record) . '/answers.txt';
        $output = dirname($this->record) . '/output.txt';
        file_put_contents($input, $answers);
        file_put_contents($output, '');

        $inherited = ProcessEnvironment::shapeForChild(getenv());
        $inheritedPath = $inherited['PATH'] ?? $inherited['Path'] ?? '';
        unset($inherited['Path'], $inherited['TABULARR_UPLOAD_CONFIG']);
        $environment = ProcessEnvironment::spawnable(array_replace($inherited, [
            'PATH' => $path ?? ($this->bin . ';' . $inheritedPath),
            'WEBSITE_TEST_RECORD' => str_replace('/', '\\', $this->record),
            'WEBSITE_TEST_EXIT' => (string) $phpExit,
            'USERPROFILE' => str_replace('/', '\\', dirname($this->record)),
        ]));
        self::assertTrue($environment->isSuccess(), $environment->getMessage());

        $process = proc_open($command, [0 => ['file', $input, 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']], $pipes, dirname($this->record), $environment->getValue());
        self::assertIsResource($process);
        $exit = proc_close($process);

        $record = [];
        if (is_file($this->record)) {
            foreach (explode("\n", str_replace("\r", '', (string) file_get_contents($this->record))) as $line) {
                if ($line !== '') {
                    [$folder, $arguments] = explode('|', $line, 2);
                    $record[] = [$folder, trim($arguments)];
                }
            }
        }

        return ['exit' => $exit, 'output' => str_replace("\r", '', (string) file_get_contents($output)), 'record' => $record];
    }

    /**
     * The lines of a PowerShell script that are code, with comments and comment blocks taken out.
     *
     * @return list<string>
     */
    private function codeLines(string $script): array
    {
        $script = (string) preg_replace('/<#.*?#>/s', '', str_replace("\r", '', $script));
        $lines = [];
        foreach (explode("\n", $script) as $line) {
            $line = (string) preg_replace('/^\s*#.*$/', '', $line);
            if (trim($line) !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
