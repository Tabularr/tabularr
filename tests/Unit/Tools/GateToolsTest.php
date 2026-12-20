<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * What the gate asks the JavaScript tools and PHPStan, and how it reads their answers.
 */
final class GateToolsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tree = '';

    protected function setUp(): void
    {
        $this->tree = str_replace('\\', '/', $this->createTemporaryDirectory('gate-tools'));
        foreach ([
            'tests/js/menu.test.js' => "import {menu} from 'app/menu.js';\nimport './helper.js';",
            'tests/js/helper.js' => "export * from '../../web/assets/js/app/deep.js';",
            'tests/js/reads.test.js' => "import {readdirSync} from 'node:fs';",
            'tests/js/names.test.js' => "import {readFileSync} from 'fs'; readFileSync('web/page.php');",
            'tests/js/mocked.test.js' => "vi.mock('app/api.js', () => ({}));",
            'tests/js/lazy.test.js' => "const x = await import('../../web/assets/js/app/lazy.js');",
            'web/assets/js/app/menu.js' => "import {icon} from './icons/icon.js';",
            'web/assets/js/app/icons/icon.js' => 'export const icon = 1;',
            'web/assets/js/app/deep.js' => '',
            'web/assets/js/app/api.js' => '',
            'web/assets/js/app/lazy.js' => '',
        ] as $path => $text) {
            @mkdir(dirname($this->tree . '/' . $path), 0o777, true);
            file_put_contents($this->tree . '/' . $path, $text);
        }
    }

    /** Git marks its objects read-only, and Windows then refuses to delete them. */
    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tree, \FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    /**
     * The tests of the package-php group run a second time with each child under the Linux
     * package's PHP when the machine names it, and a machine that names none says so in the report,
     * because a run that did not happen must not read as one that passed. A test that only writes the
     * attribute in a text is not of the group, because a run of it alone would find no test to run,
     * while one that names the group by its value, as ChildPhp's docblock writes it, or names it
     * after another attribute in the same list, is of the group.
     */
    public function testThePackagePhpGroupRunsWhenTheMachineNamesThePackagesPhp(): void
    {
        foreach (['tests/Unit/AFatalTest.php' => "#[Group(ChildPhp::GROUP)]\nfinal class AFatalTest {}", 'tests/Unit/PlainTest.php' => 'final class PlainTest {}', 'tests/Unit/AboutFatalTest.php' => 'final class AboutFatalTest { const string WRITES = "#[Group(ChildPhp::GROUP)]"; }', 'tests/Unit/NamedFatalTest.php' => "#[Group('package-php')]\nfinal class NamedFatalTest {}", 'tests/Unit/ListedFatalTest.php' => "#[CoversNothing, Group(ChildPhp::GROUP)]\nfinal class ListedFatalTest {}"] as $path => $text) {
            @mkdir(dirname($this->tree . '/' . $path), 0o777, true);
            file_put_contents($this->tree . '/' . $path, $text);
        }
        $files = ['tests/Unit/AFatalTest.php', 'tests/Unit/PlainTest.php', 'tests/Unit/AboutFatalTest.php', 'tests/Unit/NamedFatalTest.php', 'tests/Unit/ListedFatalTest.php'];
        $runtime = $this->tree . '/frankenphp-linux-x86_64';
        file_put_contents($runtime, '');
        $base = new \ReflectionProperty(\GateEnvironment::class, 'base');
        $kept = $base->getValue();
        try {
            $base->setValue(null, ['PATH' => (string) getenv('PATH')]);
            $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');
            self::assertNull($tools->packagePhp($files));
            self::assertSame(['The 3 test files of the package-php group did not run their children under the Linux package\'s PHP, because GATE_PACKAGE_PHP is not set on this machine.'], $tools->notSetUp($files));

            $base->setValue(null, ['PATH' => (string) getenv('PATH'), 'GATE_PACKAGE_PHP' => $runtime, 'GATE_PACKAGE_PHP_WSL' => 'Debian']);
            $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');
            $unit = $tools->packagePhp($files);

            self::assertNotNull($unit);
            self::assertSame(\GateTools::PACKAGE_PHP, $unit->name);
            self::assertSame(['tests/Unit/AFatalTest.php', 'tests/Unit/NamedFatalTest.php', 'tests/Unit/ListedFatalTest.php'], $unit->files);
            self::assertContains('package-php', $unit->command);
            self::assertSame([$runtime, 'Debian'], [$unit->environment['TABULARR_TEST_CHILD_PHP'], $unit->environment['TABULARR_TEST_CHILD_PHP_WSL']]);
            self::assertSame([], $tools->notSetUp($files));
            self::assertTrue(\GateTools::runsUnderAnotherPhp($unit->name));

            $base->setValue(null, ['GATE_PACKAGE_PHP' => $this->tree . '/missing']);
            $this->expectException(\GateRefusal::class);
            (new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state'))->packagePhp($files);
        } finally {
            $base->setValue(null, $kept);
        }
    }

    public function testACheckRunsTheToolsOnTheChangedFilesTheyRead(): void
    {
        file_put_contents($this->tree . '/phpstan.neon', "parameters:\n    paths:\n        - src\n        # A comment.\n        - site/src\n    excludePaths:\n        - src/data/*\n    parallel:\n        maximumNumberOfProcesses: 8\n");
        $changes = [];
        foreach (['src/A.php', 'src/data/B.php', 'site/src/C.php', 'tools/D.php', 'src/Web/Views/e.php', 'web/assets/css/f.css', 'web/assets/js/app/menu.js', 'docs/g.md'] as $path) {
            @mkdir(dirname($this->tree . '/' . $path), 0o777, true);
            file_put_contents($this->tree . '/' . $path, (string) @file_get_contents($this->tree . '/' . $path));
            $changes[$path] = 'M';
        }
        $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');
        mkdir($this->tree . '/work');
        $of = [];
        foreach ($tools->onChanged($changes + ['src/Gone.php' => 'D']) as $unit) {
            self::assertLessThanOrEqual(2, $unit->slots);
            $of[$unit->name][] = array_values(array_intersect($unit->command, array_keys($changes)));
        }

        self::assertSame([['src/A.php', 'site/src/C.php', 'src/Web/Views/e.php']], $of[\GateTools::PHPSTAN] ?? null);
        self::assertSame([['src/A.php', 'src/data/B.php', 'site/src/C.php', 'tools/D.php'], ['src/Web/Views/e.php']], $of[\GateTools::STYLE] ?? null);
        self::assertSame([['web/assets/js/app/menu.js']], $of[\GateTools::ESLINT] ?? null);
        self::assertSame([['web/assets/css/f.css']], $of[\GateTools::STYLELINT] ?? null);
        self::assertArrayHasKey(\GateTools::VITEST, $of);
        self::assertSame([], $tools->onChanged(['docs/g.md' => 'M']));
        self::assertStringContainsString('maximumNumberOfProcesses: 1', (string) file_get_contents($this->tree . '/work/phpstan.neon'));
    }

    /**
     * A branch that moves a dependency, or changes what PHPStan is told, can break a file it does
     * not touch, so the check runs PHPStan on the whole tree, as a landing does. Moving
     * nikic/php-parser to 5.9 passed a check that read only the changed files, and the landing
     * found two rules whose argument lists the new parser widened.
     *
     * @return iterable<string, array{string}>
     */
    public static function wholeTreeChanges(): iterable
    {
        yield 'the lock file' => ['composer.lock'];
        yield 'the package list' => ['composer.json'];
        yield 'the configuration' => ['phpstan.neon'];
        yield 'the baseline' => ['phpstan-baseline.neon'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wholeTreeChanges')]
    public function testACheckOfABranchThatMovesADependencyRunsPhpstanOnTheWholeTree(string $changed): void
    {
        file_put_contents($this->tree . '/phpstan.neon', "parameters:\n    paths:\n        - src\n");
        @mkdir($this->tree . '/src');
        file_put_contents($this->tree . '/src/A.php', "<?php\n");
        if (!is_file($this->tree . '/' . $changed)) {
            file_put_contents($this->tree . '/' . $changed, "{}\n");
        }
        mkdir($this->tree . '/work');
        $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');

        $phpstan = array_values(array_filter($tools->onChanged([$changed => 'M', 'src/A.php' => 'M']), static fn(\GateUnit $unit): bool => $unit->name === \GateTools::PHPSTAN));

        self::assertCount(1, $phpstan);
        self::assertNotContains('-c', $phpstan[0]->command, 'The whole tree runs with the repository\'s own configuration.');
        self::assertNotContains('src/A.php', $phpstan[0]->command, 'and no list of files.');
        self::assertTrue(\GateTools::analyzesTheWholeTree([$changed => 'M']));
    }

    public function testACheckOfOtherFilesRunsPhpstanOnTheChangedFilesOnly(): void
    {
        self::assertFalse(\GateTools::analyzesTheWholeTree(['src/A.php' => 'M', 'docs/composer.lock' => 'M', 'tools/lint/package-lock.json' => 'M']));
    }

    public function testACheckOfABranchThatAddsAConnectionTypeAnalyzesTheFilesThatNameIt(): void
    {
        $module = static fn(string $name, string $type): string => "<?php\nnamespace App\\Connections\\{$name};\nfinal class {$name}Module\n{\n    public static function descriptors(): array\n    {\n        return [(object) ['type' => '{$type}']];\n    }\n}\n";
        $definitions = static fn(string ...$modules): string => "<?php\nnamespace App\\Kernel\\Definitions;\nfinal class ConnectionsDefinitions\n{\n    public const array MODULES = [" . implode(', ', array_map(static fn(string $name): string => "\\App\\Connections\\{$name}\\{$name}Module::class", $modules)) . "];\n}\n";
        $files = [
            'phpstan.neon' => "parameters:\n    paths:\n        - src\n    excludePaths:\n        - src/data/*\n",
            'vendor/autoload.php' => "<?php\nspl_autoload_register(static function (string \$class): void {\n    \$file = __DIR__ . '/../src/' . strtr(substr(\$class, 4), '\\\\', '/') . '.php';\n    if (str_starts_with(\$class, 'App\\\\') && is_file(\$file)) {\n        require \$file;\n    }\n});\n",
            'src/Kernel/Definitions/ConnectionsDefinitions.php' => $definitions('Alpha'),
            'src/Connections/Alpha/AlphaModule.php' => $module('Alpha', 'alpha'),
            'src/Tasks/Trigger.php' => "<?php\nconst SOURCE = 'beta';\n",
            'src/Web/Label.php' => "<?php\nconst LABEL = \"beta\";\n",
            'src/Web/Longer.php' => "<?php\nconst LONGER = 'betamax';\n",
            'src/Web/Old.php' => "<?php\nconst OLD = 'alpha';\n",
            'src/data/Kept.php' => "<?php\nconst KEPT = 'beta';\n",
        ];
        foreach ($files as $path => $text) {
            @mkdir(dirname($this->tree . '/' . $path), 0o777, true);
            file_put_contents($this->tree . '/' . $path, $text);
        }
        $git = fn(string ...$args): string => \GateGit::out($this->tree, ['-c', 'user.name=Gate', '-c', 'user.email=gate@example.com', ...array_values($args)]);
        $git('init', '-q', '-b', 'master');
        $git('add', '-A');
        $git('commit', '-q', '-m', 'base');
        $base = $git('rev-parse', 'HEAD');
        mkdir($this->tree . '/work');
        $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');

        self::assertSame(['types' => [], 'files' => [], 'unread' => null], $tools->namingAddedTypes($base, ['src/Web/Label.php' => 'M']), 'A branch that adds no type is given no more files.');

        mkdir($this->tree . '/src/Connections/Beta');
        file_put_contents($this->tree . '/src/Connections/Beta/BetaModule.php', $module('Beta', 'beta'));
        file_put_contents($this->tree . '/src/Kernel/Definitions/ConnectionsDefinitions.php', $definitions('Alpha', 'Beta'));
        $changes = ['src/Connections/Beta/BetaModule.php' => 'A', 'src/Kernel/Definitions/ConnectionsDefinitions.php' => 'M'];

        self::assertSame(['types' => [], 'files' => [], 'unread' => null], $tools->namingAddedTypes($base, ['docs/g.md' => 'M']), 'A change with no PHP file under src/ is not asked.');
        $naming = $tools->namingAddedTypes($base, $changes);
        self::assertSame(['types' => ['beta'], 'files' => ['src/Connections/Beta/BetaModule.php', 'src/Tasks/Trigger.php', 'src/Web/Label.php'], 'unread' => null], $naming);

        $analyzed = [];
        foreach ($tools->onChanged($changes, $naming['files']) as $unit) {
            if ($unit->name === \GateTools::PHPSTAN) {
                $analyzed = [...$analyzed, ...array_values(array_filter($unit->command, static fn(string $part): bool => str_starts_with($part, 'src/')))];
            }
        }
        sort($analyzed);
        self::assertSame(['src/Connections/Beta/BetaModule.php', 'src/Kernel/Definitions/ConnectionsDefinitions.php', 'src/Tasks/Trigger.php', 'src/Web/Label.php'], $analyzed);

        unlink($this->tree . '/vendor/autoload.php');
        $unread = $tools->namingAddedTypes($base, $changes);
        self::assertSame([], $unread['files']);
        self::assertStringContainsString('vendor/autoload.php', (string) $unread['unread'], 'A side whose types cannot be read is said, never passed over in silence.');
    }

    /** @return iterable<string, array{string, list<string>|null}> */
    public static function changes(): iterable
    {
        $always = ['tests/js/reads.test.js'];
        yield 'nothing a module imports' => ['src/A.php', $always];
        yield 'a module two imports away' => ['web/assets/js/app/icons/icon.js', ['tests/js/menu.test.js', ...$always]];
        yield 'a module a helper exports' => ['web/assets/js/app/deep.js', ['tests/js/menu.test.js', ...$always]];
        yield 'a mocked module' => ['web/assets/js/app/api.js', ['tests/js/mocked.test.js', ...$always]];
        yield 'a module imported at run time' => ['web/assets/js/app/lazy.js', ['tests/js/lazy.test.js', ...$always]];
        yield 'a file a test reads' => ['src/Views/page.php', ['tests/js/names.test.js', ...$always]];
        yield 'a test itself' => ['tests/js/lazy.test.js', ['tests/js/lazy.test.js', ...$always]];
        yield 'the configuration' => ['vitest.config.js', null];
        yield 'the lockfile' => ['package-lock.json', null];
    }

    /** @param list<string>|null $expected */
    #[DataProvider('changes')]
    public function testVitestRunsTheTestsAChangeReaches(string $changed, ?array $expected): void
    {
        self::assertSame($expected, \GateTools::vitestFiles($this->tree, [$changed => 'M']));
    }

    /** @return iterable<string, array{string, string, int, array<string,int>, bool}> */
    public static function answers(): iterable
    {
        $stan = '{"files":{"%s/src/A.php":{"messages":[{"message":"Bad.","identifier":"x.y","line":3},{"message":"Bad.","identifier":"x.y","line":9}]}},"errors":[]}';
        yield 'PHPStan finds nothing' => [\GateTools::PHPSTAN, '{"files":[],"errors":[]}', 0, [], false];
        yield 'PHPStan finds one problem twice' => [\GateTools::PHPSTAN, $stan, 1, ['src/A.php: Bad. [x.y]' => 2], false];
        yield 'PHPStan crashes' => [\GateTools::PHPSTAN, 'Fatal error', 255, [], true];
        yield 'PHPStan fails and names nothing' => [\GateTools::PHPSTAN, '{"files":[],"errors":[]}', 1, [], true];
        yield 'ESLint finds nothing' => [\GateTools::ESLINT, '[{"filePath":"%s/a.js","messages":[]}]', 0, [], false];
        yield 'ESLint finds a problem' => [\GateTools::ESLINT, '[{"filePath":"%s/a.js","messages":[{"ruleId":"no-var","message":"No."}]}]', 1, ['a.js: No. [no-var]' => 1], false];
        yield 'ESLint lints nothing' => [\GateTools::ESLINT, '[]', 0, [], true];
        yield 'Stylelint finds a problem' => [\GateTools::STYLELINT, '[{"source":"%s/a.css","warnings":[{"rule":"r","text":"No."}]}]', 2, ['a.css: No. [r]' => 1], false];
    }

    /** @param array<string,int> $problems */
    #[DataProvider('answers')]
    public function testAToolsAnswerIsItsProblemsOrThatItBroke(string $tool, string $output, int $exit, array $problems, bool $broken): void
    {
        $unit = new \GateUnit($tool, [], $this->tree . '/work', splitOutput: true);
        mkdir($unit->work);
        file_put_contents($unit->output(), str_replace('%s', $this->tree, $output));
        $unit->exit = $exit;

        $findings = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->findings($unit);

        self::assertSame($problems, $findings->problems);
        self::assertSame($broken, $findings->broken !== null);
    }

    public function testVitestsAnswerIsItsFailedTests(): void
    {
        $unit = new \GateUnit(\GateTools::VITEST, [], $this->tree . '/work');
        mkdir($unit->work);
        $file = fn(string $name, string $status, array $tests): array => ['name' => $this->tree . '/tests/js/' . $name, 'status' => $status, 'assertionResults' => $tests];
        \GateFile::write($unit->work . '/vitest.json', ['testResults' => [
            $file('a.test.js', 'failed', [['fullName' => 'a passes', 'status' => 'passed'], ['fullName' => 'a fails', 'status' => 'failed']]),
            $file('b.test.js', 'failed', []),
            $file('c.test.js', 'passed', [['fullName' => 'c', 'status' => 'skipped']]),
        ]]);
        $unit->exit = 1;

        $findings = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->findings($unit);

        self::assertSame(['tests/js/a.test.js > a fails' => 1, 'tests/js/b.test.js > (the file itself failed)' => 1], $findings->problems);
        self::assertNull($findings->broken);
        self::assertSame('tests/js/a.test.js', \GateTools::vitestFileOf('tests/js/a.test.js > a fails'));
    }

    public function testAVitestProblemThatIsOnlyATimeLimitIsLate(): void
    {
        $unit = new \GateUnit(\GateTools::VITEST, [], $this->tree . '/work');
        mkdir($unit->work);
        $test = static fn(string $name, string ...$messages): array => ['fullName' => $name, 'status' => 'failed', 'failureMessages' => $messages];
        \GateFile::write($unit->work . '/vitest.json', ['testResults' => [[
            'name' => $this->tree . '/tests/js/a.test.js', 'status' => 'failed', 'assertionResults' => [
                $test('late', "Error: Test timed out in 120000ms.\nIf this is a long-running test"),
                $test('late hook', 'Error: Hook timed out in 120000ms.'),
                $test('wrong', 'AssertionError: expected 1 to be 2'),
                $test('both', 'Error: Test timed out in 120000ms.', 'AssertionError: expected 1 to be 2'),
            ],
        ]]]);
        $unit->exit = 1;

        $findings = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->findings($unit);

        self::assertSame(['tests/js/a.test.js > late', 'tests/js/a.test.js > late hook'], array_keys($findings->late));
        self::assertCount(4, $findings->problems);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function runsThatHideSomething(): iterable
    {
        yield 'an error outside a test' => [" Test Files  1 failed (1)\n      Tests  1 failed (1)\n     Errors  1 error\n", ['tests/js/a.test.js'], 'an error outside a test'];
        yield 'a file that did not run' => [" Test Files  1 failed (1)\n", ['tests/js/a.test.js', 'tests/js/b.test.js'], 'did not run tests/js/b.test.js'];
    }

    /** @param list<string> $scripts */
    #[DataProvider('runsThatHideSomething')]
    public function testAFailedTestHidesNothingElseVitestDid(string $output, array $scripts, string $broken): void
    {
        $unit = new \GateUnit(\GateTools::VITEST, [], $this->tree . '/work', scripts: $scripts);
        mkdir($unit->work);
        file_put_contents($unit->output(), $output);
        \GateFile::write($unit->work . '/vitest.json', ['testResults' => [
            ['name' => $this->tree . '/tests/js/a.test.js', 'status' => 'failed', 'assertionResults' => [['fullName' => 'a fails', 'status' => 'failed']]],
        ]]);
        $unit->exit = 1;

        $findings = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->findings($unit);

        self::assertSame(['tests/js/a.test.js > a fails' => 1], $findings->problems);
        self::assertStringContainsString($broken, (string) $findings->broken);
        self::assertTrue($findings->answered);
    }

    /** @return iterable<string, array{string, int}> */
    public static function configurations(): iterable
    {
        yield 'the number it names' => ["parameters:\n    parallel:\n        maximumNumberOfProcesses: 6\n", 6];
        yield 'none' => ["parameters:\n    level: max\n", min(20, \GateCheck::processors())];
    }

    #[DataProvider('configurations')]
    public function testPhpstanCountsAsTheProcessesItsConfigurationLetsItStart(string $configuration, int $processes): void
    {
        file_put_contents($this->tree . '/phpstan.neon', $configuration);

        self::assertSame(intdiv($processes + 1, 2), new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->phpstan()->slots);
    }

    public function testTheRepositorysPhpstanNamesHowManyProcessesItStarts(): void
    {
        copy(dirname(__DIR__, 3) . '/phpstan.neon', $this->tree . '/phpstan.neon');

        self::assertSame(4, new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->phpstan()->slots);
        self::assertSame(1, preg_match('/^parameters:\R(?:.*\R)*?    parallel:\R        maximumNumberOfProcesses: 8\R/m', (string) file_get_contents($this->tree . '/phpstan.neon')));
    }

    /**
     * Loading the result cache of master fad84f9a6, 333 MB, took 2,174 MB on 2026-11-30, and the cache
     * grows with the tree, so the limit holds that much and half of it again.
     */
    public function testTheWholeTreeRunHasTheMemoryItsResultCacheNeedsWithRoomToGrow(): void
    {
        $command = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state')->phpstan()->command;
        $limits = [];
        foreach ($command as $argument) {
            if (is_string($argument) && preg_match('/^--memory-limit=(\d+)M$/', $argument, $match) === 1) {
                $limits[] = (int) $match[1];
            }
        }

        self::assertCount(1, $limits);
        self::assertGreaterThanOrEqual(intdiv(3 * 2174, 2), $limits[0]);
        self::assertSame(\GateTools::PHPSTAN_MEMORY, $limits[0] * 1024 * 1024);
        // Verbose, so it says how much memory it used.
        self::assertContains('-v', $command);
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function peaks(): iterable
    {
        yield 'beside its workers' => ["Elapsed time: 1 minute 2 seconds\nPeak memory: 2.12 GB (main process), 756.3 MB (largest of 8 spawned workers)\n", (int) round(2.12 * 1024 ** 3)];
        yield 'alone' => ["Peak memory: 980.5 MB\n", (int) round(980.5 * 1024 ** 2)];
        yield 'nothing said' => ["Note: Using configuration file phpstan.neon.\n", null];
    }

    #[DataProvider('peaks')]
    public function testPhpstansPeakIsReadFromWhatItSays(string $said, ?int $bytes): void
    {
        self::assertSame($bytes, \GateTools::peakMemory($said));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function landedPeaks(): iterable
    {
        yield 'most of what it is given' => ['3.2 GB', true];
        yield 'half of it' => ['2.12 GB', false];
    }

    #[DataProvider('landedPeaks')]
    public function testALandingKeepsWhatPhpstanUsedAndWarnsWhenItNeedsMostOfItsMemory(string $peak, bool $warns): void
    {
        $tools = new \GateTools($this->tree, $this->tree . '/work', $this->tree . '/state');
        mkdir($this->tree . '/state');
        mkdir($this->tree . '/var/local/phpstan-tmp/phpstan', 0o777, true);
        file_put_contents($this->tree . '/var/local/phpstan-tmp/phpstan/resultCache.php', '<?php return [];');
        $unit = $tools->phpstan();
        mkdir($unit->work, 0o777, true);
        file_put_contents($unit->work . '/errors.txt', 'Peak memory: ' . $peak . " (main process), 700 MB (largest of 8 spawned workers)\n");
        $unit->exit = 0;
        $other = new \GateUnit(\GateTools::VITEST, [], $this->tree . '/work/vitest', splitOutput: true);

        $warning = $tools->keepPhpstanCache([$other, $unit]);
        $note = \GateTools::memoryNote($this->tree . '/state');

        self::assertFileExists($this->tree . '/var/local/phpstan-landed/phpstan/resultCache.php');
        self::assertSame($warns, $warning !== null);
        self::assertNotNull($note);
        self::assertStringContainsString($peak . ' of the 4 GB', $note);
        self::assertSame($warns, str_contains($note, 'tools/gate/tools.php'));
        if ($warning !== null) {
            self::assertStringContainsString($peak . ' of the 4 GB', $warning);
        }
    }

    public function testNoNoteIsMadeBeforeALandingSaidWhatPhpstanUsed(): void
    {
        self::assertNull(\GateTools::memoryNote($this->tree . '/state'));
    }

    public function testAProblemCountsOncePerOccurrence(): void
    {
        $before = new \GateFindings(['one' => 1, 'two' => 2]);

        self::assertSame([], new \GateFindings(['one' => 1, 'two' => 1])->beyond($before));
        self::assertSame(['two (3 times)', 'new'], new \GateFindings(['one' => 1, 'two' => 3, 'new' => 1])->beyond($before));
    }
}
