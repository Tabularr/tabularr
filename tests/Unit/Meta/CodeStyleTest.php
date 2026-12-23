<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * PHP source follows PER Coding Style 3.0, as `.php-cs-fixer.dist.php` defines it.
 *
 * View templates follow the reduced set the same file selects for them. The fixer's result
 * cache lives under `var/cache/`, one file per set, so a run after the first checks only the
 * files that changed. A cached verdict is keyed by the file's content and the rule set, so a
 * stale cache cannot pass a file that drifted.
 */
final class CodeStyleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The fewest source files the fixer may report scanning before this test stops meaning anything.
     *
     * A finder that matches nothing checks nothing and passes. The count is 3,196 today.
     */
    private const int MINIMUM_FILES = 2500;

    /** The fewest view templates the fixer may report scanning. The count is 214 today. */
    private const int MINIMUM_TEMPLATES = 180;

    private const string CONFIG = '.php-cs-fixer.dist.php';

    /**
     * A template the full rule set rewrites in ways the reduced set must not.
     *
     * The full set pulls the closing tag and the split statement to the loop's PHP depth, and
     * breaks the one-line block in two. The cast is the one change the reduced set makes.
     */
    private const string PROBE_TEMPLATE = <<<'PHP'
        <div>
            <ul>
                <?php foreach ([1, 2] as $n): ?>
                    <li>
                        <?php
                        $m = (int)$n;
                        ?>
                        <?php $m++; echo $m; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        PHP;

    public function testTheFixerScansTheSourceTree(): void
    {
        [$exit, $stdout, $stderr] = self::runFixer(['list-files'], ['CODE_STYLE_SCOPE' => 'source']);

        self::assertSame(0, $exit, $stderr);
        self::assertGreaterThanOrEqual(
            self::MINIMUM_FILES,
            count(self::lines($stdout)),
            'php-cs-fixer lists too few files, so the source Finder in .php-cs-fixer.dist.php stopped matching the source tree.',
        );
    }

    /**
     * PHP's default limit of 128 MB ended `composer cs` on GitHub before it checked one file, so the
     * config file, which every run and every parallel worker loads, raises the limit itself.
     */
    #[DataProvider('memoryLimits')]
    public function testTheConfigGivesTheFixerItsMemoryWhereverItRuns(string $before, string $after): void
    {
        $root = dirname(__DIR__, 3);
        $code = 'require "vendor/autoload.php"; require "' . self::CONFIG . '"; echo ini_get("memory_limit");';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=' . $before, '-r', $code], [1 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($process);
        $limit = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertSame($after, $limit);
    }

    /** @return iterable<string, array{string, string}> */
    public static function memoryLimits(): iterable
    {
        yield 'the default of PHP' => ['128M', '2G'];
        yield 'a higher limit stays' => ['4G', '4G'];
        yield 'no limit stays' => ['-1', '-1'];
    }

    public function testEveryFileFollowsPerCodingStyle(): void
    {
        [$exit, $stdout, $stderr] = self::runFixer(
            ['check', '--format=json', '--show-progress=none'],
            ['CODE_STYLE_SCOPE' => 'source'],
        );

        self::assertSame([], self::reportedFiles($exit, $stdout, $stderr), 'These files do not follow PER Coding Style 3.0. Run `composer cs:fix` and commit the result.');
        self::assertSame(0, $exit, $stderr);
    }

    public function testTheFixerScansTheViewTemplates(): void
    {
        [$exit, $stdout, $stderr] = self::runFixer(['list-files'], ['CODE_STYLE_SCOPE' => 'views']);

        self::assertSame(0, $exit, $stderr);
        $files = self::lines($stdout);
        self::assertGreaterThanOrEqual(
            self::MINIMUM_TEMPLATES,
            count($files),
            'php-cs-fixer lists too few templates, so the views Finder in .php-cs-fixer.dist.php stopped matching src/Web/Views.',
        );
        foreach ($files as $file) {
            self::assertStringContainsString('src/Web/Views/', str_replace('\\', '/', $file));
        }
    }

    /** The run walks the templates with no cache, so its parallel workers apply the set every time. */
    public function testEveryTemplateFollowsTheTemplateRuleSet(): void
    {
        [$exit, $stdout, $stderr] = self::runFixer(
            ['check', '--format=json', '--show-progress=none', '--using-cache=no', '--path-mode=intersection', 'src/Web/Views'],
            ['CODE_STYLE_SCOPE' => 'source'],
        );

        self::assertSame([], self::reportedFiles($exit, $stdout, $stderr), 'These templates do not follow the reduced PER Coding Style set. Run `composer cs:fix` and commit the result.');
        self::assertSame(0, $exit, $stderr);
    }

    /** PhpStorm's Reformat Code names one file on the command line, which bypasses the Finder. */
    public function testOneTemplateNamedOnTheCommandLineGetsOnlyTemplateSafeFixes(): void
    {
        $root = $this->scratchRepository();
        $probe = $root . '/src/Web/Views/probe.php';
        $arguments = ['check', '-v', '--format=json', '--show-progress=none', '--using-cache=no', $probe];

        [$exit, $stdout, $stderr] = self::runFixer($arguments, ['CODE_STYLE_SCOPE' => 'source'], $root);
        self::assertSame(['cast_spaces'], self::appliedFixers($exit, $stdout, $stderr));

        // The full set rewrites the probe in the ways the reduced set leaves alone. This run reads
        // no config file, so it says itself what the config says: run on a PHP newer than PHP CS
        // Fixer knows, such as the PHP 8.6 of the Windows and macOS runtimes.
        [$exit, $stdout, $stderr] = self::runFixer(
            [...$arguments, '--rules=@PER-CS3x0', '--allow-unsupported-php-version=yes'],
            ['CODE_STYLE_SCOPE' => 'source'],
            dirname($root),
            config: null,
        );
        $applied = self::appliedFixers($exit, $stdout, $stderr);
        self::assertContains('statement_indentation', $applied);
        self::assertContains('no_multiple_statements_per_line', $applied);
    }

    public function testARunMixingTemplatesWithOtherPhpStops(): void
    {
        $root = $this->scratchRepository();

        [$exit, $stdout, $stderr] = self::runFixer(
            ['check', '--using-cache=no', $root . '/src/Web/Views/probe.php', $root . '/src/Plain.php'],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );

        self::assertNotSame(0, $exit);
        self::assertStringContainsString('mix view templates with other PHP', $stdout . $stderr);
    }

    public function testTemplateImportsAreFixedWithoutChangingMarkupOrComments(): void
    {
        $root = $this->scratchRepository();
        $probe = $root . '/src/Web/Views/probe.php';
        file_put_contents($probe, <<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Web\Presenters\SearchField;
            use App\Core\Utils\Cast;
            use App\Web\Config\Icon;
            use App\Web\Presenters\Badge;

            /** @var \App\Core\Utils\Cast $Cast */
            $Cast = 'value';
            ?>
            <div>
                <?= \App\Core\Utils\Cast::toString($Cast) ?>
                <?= \App\Web\Presenters\SettingsUnitChip::html('minutes') ?>
                <?= Icon::Save->classes() ?>
                <?= SearchField::close() ?>
            </div>

            PHP);

        [$exit, $stdout, $stderr] = self::runFixer(
            ['check', '-v', '--format=json', '--show-progress=none', '--using-cache=no', $probe],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );
        self::assertSame(8, $exit, $stdout . $stderr);
        $applied = self::appliedFixers($exit, $stdout, $stderr);
        self::assertContains('fully_qualified_strict_types', $applied);
        self::assertContains('ordered_imports', $applied);
        self::assertContains('no_unused_imports', $applied);

        [$exit, $stdout, $stderr] = self::runFixer(
            ['fix', '--using-cache=no', $probe],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );
        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertSame(<<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Core\Utils\Cast;
            use App\Web\Config\Icon;
            use App\Web\Presenters\SearchField;
            use App\Web\Presenters\SettingsUnitChip;

            /** @var \App\Core\Utils\Cast $Cast */
            $Cast = 'value';
            ?>
            <div>
                <?= Cast::toString($Cast) ?>
                <?= SettingsUnitChip::html('minutes') ?>
                <?= Icon::Save->classes() ?>
                <?= SearchField::close() ?>
            </div>

            PHP, file_get_contents($probe));

        [$exit, $stdout, $stderr] = self::runFixer(
            ['check', '--using-cache=no', $probe],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );
        self::assertSame(0, $exit, $stdout . $stderr);
    }

    public function testTemplateImportsKeepAliasesWhenShortNamesClash(): void
    {
        $root = $this->scratchRepository();
        $probe = $root . '/src/Web/Views/probe.php';
        file_put_contents($probe, <<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Core\Utils\Cast as ValueCast;
            use App\Web\Config\Icon as Cast;

            echo ValueCast::toString('before:');
            echo \App\Core\Utils\Cast::toString(Cast::Save->name);

            PHP);

        [$exit, $stdout, $stderr] = self::runFixer(
            ['fix', '--using-cache=no', $probe],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );
        self::assertSame(0, $exit, $stdout . $stderr);
        $fixed = file_get_contents($probe);
        self::assertIsString($fixed);
        self::assertStringContainsString('use App\Core\Utils\Cast as ValueCast;', $fixed);
        self::assertStringContainsString('use App\Web\Config\Icon as Cast;', $fixed);
        self::assertStringContainsString("echo ValueCast::toString(Cast::Save->name);", $fixed);
        self::assertSame('before:Save', (new CheckedViewRenderer($root . '/src/Web/Views'))->render('probe.php'));
    }

    public function testIncludedTemplatesResolveTheirOwnImports(): void
    {
        $root = $this->scratchRepository();
        $views = $root . '/src/Web/Views';
        file_put_contents($views . '/probe.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Core\Utils\Cast as ViewValue;

            $ViewValue = 'parent:';
            echo \App\Core\Utils\Cast::toString($ViewValue);
            require __DIR__ . '/child.php';
            echo ViewValue::toString('after');

            PHP);
        file_put_contents($views . '/child.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Web\Config\Icon as ViewValue;

            echo \App\Web\Config\Icon::Save->name;
            echo ViewValue::Save->name;
            echo ':';

            PHP);

        [$exit, $stdout, $stderr] = self::runFixer(
            ['fix', '--using-cache=no', $views],
            ['CODE_STYLE_SCOPE' => 'source'],
            $root,
        );
        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertSame('parent:SaveSave:after', (new CheckedViewRenderer($views))->render('probe.php'));
    }

    /** A copy of the config beside one probe template and one plain class, in a scratch directory. */
    private function scratchRepository(): string
    {
        $root = $this->createTemporaryDirectory('code-style') . '/repository';
        self::assertTrue(mkdir($root . '/src/Web/Views', 0777, true));
        self::assertTrue(copy(dirname(__DIR__, 3) . '/' . self::CONFIG, $root . '/' . self::CONFIG));
        file_put_contents($root . '/src/Web/Views/probe.php', self::PROBE_TEMPLATE);
        file_put_contents($root . '/src/Plain.php', "<?php\n\ndeclare(strict_types=1);\n\n\$a = 1;\n");

        return str_replace('\\', '/', (string) realpath($root));
    }

    /** @return list<string> */
    private static function lines(string $stdout): array
    {
        return array_values(array_filter(explode("\n", trim($stdout)), static fn(string $line): bool => $line !== ''));
    }

    /** @return list<string> */
    private static function reportedFiles(int $exit, string $stdout, string $stderr): array
    {
        return array_map(
            static fn(array $file): string => is_string($file['name'] ?? null) ? $file['name'] : '?',
            self::report($exit, $stdout, $stderr),
        );
    }

    /** @return list<string> The fixers a verbose report names for its single file. */
    private static function appliedFixers(int $exit, string $stdout, string $stderr): array
    {
        $files = self::report($exit, $stdout, $stderr);
        self::assertCount(1, $files, $stdout . $stderr);
        $applied = $files[0]['appliedFixers'] ?? null;
        self::assertIsArray($applied);

        return array_values(array_map(static fn(mixed $name): string => is_string($name) ? $name : '?', $applied));
    }

    /** @return list<array<mixed>> */
    private static function report(int $exit, string $stdout, string $stderr): array
    {
        $report = json_decode($stdout, true);
        self::assertIsArray($report, "php-cs-fixer printed no JSON report (exit $exit).\n" . $stdout . $stderr);
        self::assertIsArray($report['files'] ?? null);

        return array_values(array_filter($report['files'], is_array(...)));
    }

    /**
     * Runs PHP CS Fixer with the repository's config, or with the copy in `$cwd` when one is given.
     *
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private static function runFixer(array $arguments, array $environment, ?string $cwd = null, ?string $config = self::CONFIG): array
    {
        $root = dirname(__DIR__, 3);
        $cwd ??= $root;
        $configArgument = $config === null ? [] : ['--config=' . $cwd . '/' . $config];
        $stderrPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'code-style-test-' . bin2hex(random_bytes(6)) . '.err';
        $childEnvironment = ProcessEnvironment::forChild($environment);
        self::assertTrue($childEnvironment->isSuccess(), $childEnvironment->getMessage());
        $process = proc_open(
            [PHP_BINARY, $root . '/vendor/bin/php-cs-fixer', ...$arguments, ...$configArgument],
            [1 => ['pipe', 'w'], 2 => ['file', $stderrPath, 'w']],
            $pipes,
            $cwd,
            $childEnvironment->getValue(),
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $stderr = (string) @file_get_contents($stderrPath);
        @unlink($stderrPath);

        return [$exit, $stdout, $stderr];
    }
}
