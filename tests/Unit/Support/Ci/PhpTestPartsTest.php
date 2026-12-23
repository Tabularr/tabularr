<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Ci;

use PHPUnit\Framework\TestCase;
use PHPUnit\TextUI\XmlConfiguration\Loader;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Ci\FailuresAsTheyHappenExtension;
use Tests\Support\Ci\PhpTestParts;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The jobs on GitHub run every PHP test in exactly one of their parts, and the parts are even. */
final class PhpTestPartsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../../..';

    public function testTheJobsRunEveryTestFileInExactlyOnePart(): void
    {
        $workflow = Yaml::parse((string) file_get_contents(self::ROOT . '/.github/workflows/checks.yml'));
        self::assertIsArray($workflow);
        self::assertIsArray($workflow['jobs']);
        $job = $workflow['jobs']['php-tests'];
        self::assertIsArray($job);
        self::assertIsArray($job['strategy']);
        self::assertFalse($job['strategy']['fail-fast'] ?? null, 'A part that fails ends no other part.');
        self::assertSame(['part'], array_keys((array) $job['strategy']['matrix']), 'Nothing is left out of the matrix or added to it.');
        $matrix = ((array) $job['strategy']['matrix'])['part'];
        self::assertIsArray($matrix);
        $steps = array_values(array_filter((array) $job['steps'], static fn(mixed $step): bool => is_array($step) && ($step['name'] ?? null) === 'PHPUnit'));
        self::assertCount(1, $steps);
        self::assertSame(['PART' => '${{ matrix.part }}'], $steps[0]['env'] ?? null);
        self::assertIsString($steps[0]['run']);
        self::assertSame(1, preg_match('~^bash \.github/ci/run\.sh php php \.github/ci/php-tests\.php "\$PART" (\d+)$~', $steps[0]['run'], $count));
        $parts = (int) ($count[1] ?? 0);
        self::assertSame(range(1, $parts), $matrix);
        self::assertIsString($job['name']);
        self::assertStringEndsWith("of $parts", $job['name']);

        $suite = new PhpTestParts($this->root());
        $run = [];
        foreach ($matrix as $part) {
            array_push($run, ...$suite->part($part, $parts));
        }
        sort($run);
        self::assertSame($suite->files(), $run, 'Each test file is in one part, and in no second one.');
        self::assertSame(self::filesOfPhpunit(), $run, 'The parts hold the files phpunit.xml.dist runs.');
    }

    public function testASlowFileIsSharedOutFirstAndANewFileHasAPart(): void
    {
        $root = $this->createTemporaryDirectory('parts');
        mkdir($root . '/tests/Unit', recursive: true);
        mkdir($root . '/.github/ci', recursive: true);
        foreach (['A', 'B', 'C', 'D', 'New'] as $name) {
            touch($root . "/tests/Unit/{$name}Test.php");
        }
        touch($root . '/tests/Unit/Helper.php');
        file_put_contents($root . '/phpunit.xml.dist', '<phpunit><testsuites><testsuite name="unit"><directory>tests/Unit</directory></testsuite></testsuites></phpunit>');
        file_put_contents($root . '/' . PhpTestParts::SECONDS_FILE, json_encode([
            'tests/Unit/ATest.php' => 5, 'tests/Unit/BTest.php' => 30.5, 'tests/Unit/CTest.php' => 20, 'tests/Unit/DTest.php' => 12, 'tests/Unit/GoneTest.php' => 90,
        ]));
        $parts = new PhpTestParts(strtr($root, '\\', '/'));

        self::assertSame(['tests/Unit/BTest.php', 'tests/Unit/ATest.php'], $parts->part(1, 2));
        self::assertSame(['tests/Unit/CTest.php', 'tests/Unit/DTest.php', 'tests/Unit/NewTest.php'], $parts->part(2, 2));
        self::assertSame(30.5, $parts->expectedSeconds(1, 2, 4), 'One file runs in one process.');
        self::assertEqualsWithDelta(17.75, $parts->expectedSeconds(1, 2, 2) - 12.75, 0.001);

        $junit = '<testsuites><testsuite><testcase name="a" file="/checkout/tests/Unit/ATest.php" time="0.7"/><testcase name="b" file="/checkout/tests/Unit/ATest.php" time="0.64"/>'
            . '<testcase name="c" file="/checkout/tests/Unit/BTest.php" time="0.2"/></testsuite></testsuites>';
        self::assertSame(['tests/Unit/ATest.php' => 1.3], json_decode($parts->secondsFromJunit($junit), true));
    }

    public function testAPartRunsUnderTheConfigurationOfTheWholeSuite(): void
    {
        $root = $this->root();
        $parts = new PhpTestParts($root);
        $path = $this->createTemporaryDirectory('part-configuration') . '/phpunit.xml';
        file_put_contents($path, $parts->configurationFor(['tests/Unit/Support/Ci/PhpTestPartsTest.php']));

        $part = (new Loader())->load($path);
        $whole = (new Loader())->load($root . '/phpunit.xml.dist');

        self::assertFalse($part->hasValidationErrors(), $part->validationErrors());
        $files = [];
        foreach ($part->testSuite() as $suite) {
            foreach ($suite->files() as $file) {
                $files[] = $file->path();
            }
        }
        self::assertSame([$root . '/tests/Unit/Support/Ci/PhpTestPartsTest.php'], $files);
        $extensions = static fn(\PHPUnit\TextUI\XmlConfiguration\Configuration $configuration): array => array_map(static fn(\PHPUnit\TextUI\Configuration\ExtensionBootstrap $extension): string => $extension->className(), $configuration->extensions()->asArray());
        self::assertSame([...$extensions($whole), FailuresAsTheyHappenExtension::class], $extensions($part));
        self::assertSame(realpath($whole->phpunit()->bootstrap()), realpath($part->phpunit()->bootstrap()));
        self::assertTrue($part->phpunit()->failOnWarning());
        self::assertTrue($part->phpunit()->failOnPhpunitNotice());
    }

    /**
     * The files PHPUnit's own reading of phpunit.xml.dist finds.
     *
     * @return list<string>
     */
    private static function filesOfPhpunit(): array
    {
        $root = strtr((string) realpath(self::ROOT), '\\', '/');
        $found = [];
        foreach ((new Loader())->load($root . '/phpunit.xml.dist')->testSuite() as $suite) {
            self::assertCount(0, $suite->files());
            self::assertCount(0, $suite->exclude());
            foreach ($suite->directories() as $directory) {
                foreach ((new \SebastianBergmann\FileIterator\Facade())->getFilesAsArray($directory->path(), $directory->suffix(), $directory->prefix()) as $file) {
                    $found[] = substr(strtr($file, '\\', '/'), strlen($root) + 1);
                }
            }
        }
        sort($found);

        return $found;
    }

    private function root(): string
    {
        return strtr((string) realpath(self::ROOT), '\\', '/');
    }
}
