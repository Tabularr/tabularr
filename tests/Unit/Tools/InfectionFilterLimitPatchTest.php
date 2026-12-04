<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Infection\AbstractTestFramework\Coverage\TestLocation;
use Infection\AbstractTestFramework\TestFrameworkAdapter;
use Infection\Configuration\Configuration;
use Infection\Mutant\Mutant;
use Infection\Mutant\MutantExecutionResultFactory;
use Infection\Mutation\Mutation;
use Infection\Process\Factory\InitialTestsRunProcessFactory;
use Infection\Process\Factory\MutantProcessContainerFactory;
use Infection\TestFramework\PhpUnit\CommandLine\FilterBuilder;
use LengthException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionProperty;
use Symfony\Component\Process\Process;

/**
 * Guards the vendor patch that keeps Infection's kill counts valid on Windows.
 *
 * An unapplied patch turns process-launch failures into false kills. These tests inspect
 * Infection's loaded constant and the Composer wiring before mutation tests can run.
 */
final class InfectionFilterLimitPatchTest extends TestCase
{
    /** Infection's constant, as the patch sets it. */
    private const int PATCHED_LIMIT = 7_000;

    /**
     * The shortest argument at which Symfony Process delivered an EMPTY string through the
     * quoted (cmd.exe environment-variable) route. Bisected, not assumed.
     */
    private const int MEASURED_LOSS_BOUNDARY = 7_771;

    private const string PATCH_PATH = 'tools/patches/infection-windows-filter-limit.patch';

    /**
     *  The one that actually measures something: the constant Infection will run with.
     *
     * Read through reflection rather than by grepping the file, because the value the tool
     * obeys is the loaded one. A patch applied to a second copy of the package, or applied
     * and then overwritten by a later `composer install` that lost the config, leaves the text
     * right and the behavior wrong.
     */
    public function testInfectionRunsWithThePatchedWindowsFilterLimit(): void
    {
        $class = 'Infection\TestFramework\PhpUnit\CommandLine\FilterBuilder';

        if (!class_exists($class)) {
            self::markTestSkipped('infection/infection is not installed (a --no-dev tree); nothing to patch.');
        }

        $constant = new ReflectionClassConstant($class, 'WINDOWS_FILTER_LIMIT');

        self::assertSame(
            self::PATCHED_LIMIT,
            $constant->getValue(),
            "Infection's Windows --filter cap is not the patched value. Run `composer install`."
            . ' Unpatched (10,000) it scores a PHPUnit that never started as a KILL — 31% of one'
            . ' target\'s kills were that. See docs/TESTING.md "Mutation testing traps", trap 20.',
        );
    }

    /**
     * The cap sits under the measured argument-loss boundary and reserves space for Symfony's
     * cmd.exe wrapper. The complete command checks include the `|` separators between test names
     * and the generated `phpunitConfiguration.<hash>.infection.xml` path, which is ~175 characters by itself.
     */
    public function testTheCapLeavesHeadroomUnderTheMeasuredLossBoundary(): void
    {
        self::assertLessThan(
            self::MEASURED_LOSS_BOUNDARY,
            self::PATCHED_LIMIT,
            'a cap at or above the boundary is the bug the patch exists to fix',
        );

        self::assertGreaterThanOrEqual(
            500,
            self::MEASURED_LOSS_BOUNDARY - self::PATCHED_LIMIT,
            "Symfony's cmd.exe wrapper and output redirections need headroom above the complete command budget",
        );
    }

    public function testThePatchFileIsThereAndChangesTheConstant(): void
    {
        $patch = (string) file_get_contents(self::repoPath(self::PATCH_PATH));

        self::assertStringContainsString('-    private const int WINDOWS_FILTER_LIMIT = 10_000;', $patch);
        self::assertStringContainsString('+    private const int WINDOWS_FILTER_LIMIT = 7_000;', $patch);
        self::assertStringContainsString(
            'src/TestFramework/PhpUnit/CommandLine/FilterBuilder.php',
            $patch,
            'the patch must name the file relative to the PACKAGE root, since it is applied there',
        );
    }

    /** A short command preserves the exact covering cases and data-provider keys. */
    public function testAShortCommandKeepsItsFilter(): void
    {
        $tests = [TestLocation::forTestMethod('ExampleTest::testExample#named "case"')];
        $filters = FilterBuilder::createFilters($tests, '13.3.2', true);
        $command = [PHP_BINARY, 'phpunit', '--filter', '/' . implode('|', $filters) . '/'];

        self::assertSame($command, FilterBuilder::fitWindowsCommandLine($command, $tests, '13.3.2'));
    }

    /** Growing test paths consume the same budget as the quoted filter. */
    public function testTheCompleteCommandBudgetDropsDataProviderKeys(): void
    {
        $tests = [];
        $command = [PHP_BINARY, 'phpunit', '--configuration', str_repeat('c', 174), '--order-by=default'];

        for ($index = 0; $index < 40; ++$index) {
            $tests[] = TestLocation::forTestMethod(
                'ExampleTest::test' . $index . str_repeat('n', 55) . '#named "case" ' . str_repeat('d', 40),
            );
            $command[] = 'tests/Unit/Core/Database/Example' . $index . 'Test.php';
        }

        $baseCommand = $command;
        $filters = FilterBuilder::createFilters($tests, '13.3.2', true);
        $filter = '/' . implode('|', $filters) . '/';
        self::assertLessThan(self::PATCHED_LIMIT, strlen($filter));
        self::assertStringContainsString('with data set', $filter);
        $command[] = '--filter';
        $command[] = $filter;
        self::assertGreaterThan(self::PATCHED_LIMIT, strlen((new Process($command))->getCommandLine()));

        $fitted = FilterBuilder::fitWindowsCommandLine($command, $tests, '13.3.2');
        self::assertSame($baseCommand, array_slice($fitted, 0, count($baseCommand)));
        self::assertSame('--filter', $fitted[count($fitted) - 2]);
        self::assertStringNotContainsString('with data set', $fitted[count($fitted) - 1]);
        self::assertMatchesRegularExpression($fitted[count($fitted) - 1], 'ExampleTest::test0' . str_repeat('n', 55));
        self::assertLessThanOrEqual(self::PATCHED_LIMIT, strlen((new Process($fitted))->getCommandLine()));
    }

    /** Dropping class names preserves every covering method when the first optimization cannot fit. */
    public function testTheCompleteCommandBudgetDropsClassNames(): void
    {
        $tests = [];
        $command = [PHP_BINARY, 'phpunit', str_repeat('p', 5_800)];

        for ($index = 0; $index < 20; ++$index) {
            $tests[] = TestLocation::forTestMethod('Example' . str_repeat('c', 70) . 'Test::testCase' . $index);
        }

        $command[] = '--filter';
        $command[] = '/' . implode('|', FilterBuilder::createFilters($tests, '13.3.2', true)) . '/';
        self::assertGreaterThan(self::PATCHED_LIMIT, strlen((new Process($command))->getCommandLine()));

        $fitted = FilterBuilder::fitWindowsCommandLine($command, $tests, '13.3.2');
        self::assertStringNotContainsString('Example', $fitted[count($fitted) - 1]);
        self::assertStringContainsString('testCase0', $fitted[count($fitted) - 1]);
        self::assertLessThanOrEqual(self::PATCHED_LIMIT, strlen((new Process($fitted))->getCommandLine()));
    }

    /** A filter that cannot fit falls back to the complete selected test-file set. */
    public function testAnOversizedMethodFilterKeepsAllTestArguments(): void
    {
        $tests = [];
        $baseCommand = [PHP_BINARY, 'phpunit', str_repeat('p', 5_800)];

        for ($index = 0; $index < 20; ++$index) {
            $tests[] = TestLocation::forTestMethod('ExampleTest::testCase' . $index . str_repeat('m', 100));
        }

        $command = [...$baseCommand, '--filter', '/' . implode('|', FilterBuilder::createFilters($tests, '13.3.2', true)) . '/'];
        self::assertGreaterThan(self::PATCHED_LIMIT, strlen((new Process($command))->getCommandLine()));
        self::assertSame($baseCommand, FilterBuilder::fitWindowsCommandLine($command, $tests, '13.3.2'));
    }

    /** Initial coverage commands fail before launch when their test arguments exhaust the budget. */
    public function testAnOversizedCommandWithoutAFilterIsRefused(): void
    {
        $command = [PHP_BINARY, 'phpunit', str_repeat('p', self::PATCHED_LIMIT)];
        $this->expectException(LengthException::class);
        $this->expectExceptionMessage('exceeds 7000 bytes');

        FilterBuilder::assertWindowsCommandLineFits($command);
    }

    /** A mutant cannot bypass the budget after every filter optimization is exhausted. */
    public function testAnOversizedBaseCommandWithAFilterIsRefused(): void
    {
        $tests = [TestLocation::forTestMethod('ExampleTest::testExample')];
        $command = [PHP_BINARY, 'phpunit', str_repeat('p', self::PATCHED_LIMIT), '--filter', '/ExampleTest::testExample/'];
        $this->expectException(LengthException::class);

        FilterBuilder::fitWindowsCommandLine($command, $tests, '13.3.2');
    }

    /** The initial command guard accepts a complete command within its budget. */
    public function testAShortInitialCommandIsPreserved(): void
    {
        $command = [PHP_BINARY, 'phpunit', '--configuration', 'phpunit.xml.dist'];

        self::assertSame($command, FilterBuilder::assertWindowsCommandLineFits($command));
    }

    /** The initial factory checks the command returned by the real adapter interface. */
    public function testTheInitialFactoryRefusesAnOversizedPhpunitCommandOnWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The command budget applies to Windows.');
        }

        $adapter = self::createStub(TestFrameworkAdapter::class);
        $adapter->method('getName')->willReturn('PHPUnit');
        $adapter->method('getInitialTestRunCommandLine')->willReturn([PHP_BINARY, 'phpunit', str_repeat('p', self::PATCHED_LIMIT)]);
        $factory = new InitialTestsRunProcessFactory($adapter);
        $this->expectException(LengthException::class);

        $factory->createProcess('', [], false);
    }

    /** The mutant factory fits the complete adapter command and preserves its timeout. */
    public function testTheMutantFactoryFitsTheCompletePhpunitCommandOnWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The command budget applies to Windows.');
        }

        $tests = [];
        for ($index = 0; $index < 20; ++$index) {
            $tests[] = TestLocation::forTestMethod('ExampleTest::testCase' . $index . str_repeat('m', 100));
        }
        $baseCommand = [PHP_BINARY, 'phpunit', str_repeat('p', 5_800)];
        $command = [...$baseCommand, '--filter', '/' . implode('|', FilterBuilder::createFilters($tests, '13.3.2', true)) . '/'];
        self::assertGreaterThan(self::PATCHED_LIMIT, strlen((new Process($command))->getCommandLine()));
        $adapter = self::createStub(TestFrameworkAdapter::class);
        $adapter->method('getName')->willReturn('PHPUnit');
        $adapter->method('getVersion')->willReturn('13.3.2');
        $adapter->method('getMutantCommandLine')->willReturn($command);
        $mutation = self::createStub(Mutation::class);
        $mutation->method('getNominalTestExecutionTime')->willReturn(0.5);
        $mutant = self::createStub(Mutant::class);
        $mutant->method('getMutation')->willReturn($mutation);
        $mutant->method('getTests')->willReturn($tests);
        $configuration = (new ReflectionClass(Configuration::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Configuration::class, 'isDryRun'))->setValue($configuration, false);
        $factory = new MutantProcessContainerFactory(
            $adapter,
            60,
            self::createStub(MutantExecutionResultFactory::class),
            [],
            $configuration,
        );

        $process = $factory->create($mutant)->getCurrent()->getProcess();
        self::assertSame((new Process($baseCommand))->getCommandLine(), $process->getCommandLine());
        self::assertSame(7.5, $process->getTimeout());
    }

    /** Composer and the existing-tree helper use one locked patch definition. */
    public function testComposerAndTheHelperUseTheSameLockedPatch(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);
        $lock = json_decode((string) file_get_contents(self::repoPath('patches.lock.json')), true);

        self::assertIsArray($composer);
        self::assertIsArray($lock);

        $allowed = self::section($composer, 'config', 'allow-plugins');

        self::assertArrayHasKey(
            'cweagans/composer-patches',
            $allowed,
            'a plugin absent from allow-plugins is silently not run',
        );
        self::assertTrue($allowed['cweagans/composer-patches']);

        $requireDev = $composer['require-dev'] ?? null;
        self::assertIsArray($requireDev);
        self::assertSame('^2.0', $requireDev['cweagans/composer-patches'] ?? null);

        $defined = self::section($composer, 'extra', 'patches', 'infection/infection');
        $locked = self::section($lock, 'patches', 'infection/infection');

        self::assertCount(1, $defined);
        self::assertCount(1, $locked);

        $description = array_key_first($defined);
        self::assertIsString($description);
        self::assertSame(self::PATCH_PATH, $defined[$description]);

        $entry = $locked[0];
        self::assertIsArray($entry);
        self::assertSame('infection/infection', $entry['package'] ?? null);
        self::assertSame($description, $entry['description'] ?? null);
        self::assertSame(self::PATCH_PATH, $entry['url'] ?? null);
        self::assertSame(1, $entry['depth'] ?? null);
        self::assertSame(hash_file('sha256', self::repoPath(self::PATCH_PATH)), $entry['sha256'] ?? null);

        $collection = ['patches' => $lock['patches']];
        $collectionJson = json_encode($collection, JSON_THROW_ON_ERROR);
        self::assertSame($lock['_hash'] ?? null, hash('sha256', $collectionJson));
    }

    /** Existing packages receive the locked patch after every Composer install or update. */
    public function testAnAlreadyInstalledTreeIsBroughtUpToDateAfterEveryInstall(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);

        self::assertIsArray($composer);

        $scripts = self::section($composer, 'scripts');

        foreach (['post-install-cmd', 'post-update-cmd'] as $hook) {
            self::assertArrayHasKey($hook, $scripts, "composer.json has no $hook");
            self::assertIsString($scripts[$hook]);
            self::assertStringContainsString('tools/patches/apply-patches.php', $scripts[$hook]);
        }

        self::assertFileExists(self::repoPath('tools/patches/apply-patches.php'));

        $helper = (string) file_get_contents(self::repoPath('tools/patches/apply-patches.php'));
        self::assertStringContainsString("'/patches.lock.json'", $helper);
        self::assertStringContainsString("hash_file('sha256', \$patch)", $helper);
    }

    /**
     * One nested array of the decoded `composer.json`, asserted to be there and to be an array
     * at every step. A missing level is the failure this file exists to catch, not a type error
     * to route around.
     *
     * @param  array<mixed> $decoded
     * @return array<mixed>
     */
    private static function section(array $decoded, string ...$keys): array
    {
        $node = $decoded;
        $walked = [];

        foreach ($keys as $key) {
            $walked[] = $key;

            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node, 'composer.json has no "' . implode('.', $walked) . '"');

            $node = $node[$key];
        }

        self::assertIsArray($node);

        return $node;
    }

    private static function repoPath(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        self::assertFileExists($path);

        return $path;
    }
}
