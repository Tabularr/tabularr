<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Ci;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Ci\FailuresAsTheyHappenExtension;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A test that failed is on record before the next one runs, so a job cut off later has named it. */
final class FailuresAsTheyHappenExtensionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The last test passes only when the failures before it are already in the file. */
    private const string PROBE = <<<'PHP'
        <?php
        final class ProbeTest extends PHPUnit\Framework\TestCase
        {
            public function testPasses(): void { self::assertSame(1, 1); }
            public function testFails(): void { self::assertSame(1, 2, 'one is not two'); }
            public function testStops(): void { throw new RuntimeException('it broke'); }
            public function testWarns(): void { trigger_error('look here', E_USER_WARNING); self::assertSame(1, 1); }
            public function testTheFileHoldsWhatFailedSoFar(): void
            {
                $text = (string) file_get_contents((string) getenv('PROBE_FILE'));
                self::assertStringContainsString('ProbeTest::testFails', $text);
                self::assertStringContainsString('ProbeTest::testStops', $text);
            }
        }
        PHP;

    public function testAFailureIsWrittenBeforeTheNextTestStarts(): void
    {
        $folder = $this->createTemporaryDirectory('failures');
        $root = dirname(__DIR__, 4);
        $file = $folder . '/failures.txt';
        file_put_contents($folder . '/ProbeTest.php', self::PROBE);
        file_put_contents($folder . '/phpunit.xml', '<phpunit bootstrap="' . $root . '/vendor/autoload.php"><extensions><bootstrap class="' . FailuresAsTheyHappenExtension::class . '"/></extensions>'
            . '<testsuites><testsuite name="probe"><file>' . $folder . '/ProbeTest.php</file></testsuite></testsuites></phpunit>');
        $environment = ProcessEnvironment::forChild([FailuresAsTheyHappenExtension::FILE => $file, 'PROBE_FILE' => $file]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, $root . '/vendor/bin/phpunit', '--configuration', $folder . '/phpunit.xml', '--do-not-cache-result'],
            [1 => ['file', $folder . '/out.txt', 'w'], 2 => ['file', $folder . '/out.txt', 'a']],
            $pipes,
            $folder,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        proc_close($process);

        $out = (string) file_get_contents($folder . '/out.txt');
        self::assertStringContainsString('Tests: 5, Assertions: ', $out);
        self::assertStringContainsString('Failures: 1', $out, 'Only the test that means to fails, so the last one found the names.' . "\n" . $out);
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        self::assertStringContainsString("\nFAILED ProbeTest::testFails\none is not two\nFailed asserting that 2 is identical to 1.\n", $text);
        self::assertStringContainsString("\nERROR ProbeTest::testStops\nit broke\n", $text);
        self::assertStringContainsString("\nWARNING ProbeTest::testWarns\nlook here\n", $text);
        self::assertStringNotContainsString('testPasses', $text);
    }
}
