<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The Windows install harness's row "runtime validates a real TLS certificate" says it was
 * skipped, and why, on a computer where mediaarea.net does not resolve, and still fails on one
 * where the name resolves and the connection or the certificate fails.
 *
 * A sealed lab guest resolves no outside name, so the row failed on every sealed Windows clone,
 * while the certificate check it exists for never ran. The probe is the PHP file the harness
 * writes and runs under the bundled runtime. This test runs that same text under the PHP running
 * the tests, with the address changed to one that cannot resolve and to one that refuses the
 * connection.
 */
final class VerifyInstallTlsProbeTest extends TestCase
{
    private const string HARNESS = 'deploy/windows/installer/verify-install.ps1';

    private const string PROBE_ADDRESS = 'https://mediaarea.net/';

    #[RequiresPhpExtension('curl')]
    public function testAHostThatDoesNotResolveIsASkipThatSaysWhy(): void
    {
        [$exitCode, $output] = $this->runProbeAgainst('https://tabularr-verify-probe.invalid/');

        self::assertSame(3, $exitCode, 'A name that does not resolve must be a skip, not a failure: ' . $output);
        self::assertStringStartsWith('SKIP ', $output);
        self::assertStringContainsString('does not resolve on this computer', $output, 'The skip must say why the certificate was not checked.');
    }

    #[RequiresPhpExtension('curl')]
    public function testAConnectionThatFailsAfterTheNameResolvesStillFails(): void
    {
        [$exitCode, $output] = $this->runProbeAgainst('https://127.0.0.1:9/');

        self::assertSame(1, $exitCode, 'A failure after the name resolved must stay a failure: ' . $output);
        self::assertStringStartsWith('FAIL ', $output);
    }

    public function testTheHarnessPrintsASkipRowForTheProbesSkip(): void
    {
        $harness = $this->harness();
        $call = (int) strpos($harness, '$tlsOutput = & $bundledPhp php-cli $tlsProbe');
        self::assertGreaterThan(0, $call, 'The harness no longer runs the probe as this test expects.');
        $after = substr($harness, $call, 600);

        self::assertMatchesRegularExpression(
            '/if \(\$LASTEXITCODE -eq 3\) \{\s+Skip \'runtime validates a real TLS certificate\' "\$tlsOutput"\s+\} else \{\s+Check \'runtime validates a real TLS certificate\' \(\$LASTEXITCODE -eq 0\) "\$tlsOutput"/',
            $after,
            'The probe\'s skip must print a skip row, and every other answer the check it was.',
        );
        self::assertMatchesRegularExpression(
            '/function Skip\(\[string\] \$name, \[string\] \$why\) \{\s+Write-Host \("\[SKIP\] \{0\}  \(\{1\}\)" -f \$name, \$why\)\s+\}/',
            $harness,
            'A skip row names the row and why, and counts as no failure.',
        );
    }

    /**
     * The probe's exit code and output when it asks `$address` rather than mediaarea.net.
     *
     * @return array{int, string}
     */
    private function runProbeAgainst(string $address): array
    {
        $probe = $this->probe();
        self::assertSame(1, substr_count($probe, "'" . self::PROBE_ADDRESS . "'"), 'The probe asks another address than this test replaces.');
        $file = tempnam(sys_get_temp_dir(), 'tls-probe-');
        self::assertIsString($file);
        try {
            file_put_contents($file, str_replace("'" . self::PROBE_ADDRESS . "'", var_export($address, true), $probe));
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file);
            $output = [];
            exec($command, $output, $exitCode);

            return [$exitCode, trim(implode("\n", $output))];
        } finally {
            @unlink($file);
        }
    }

    /** The PHP text the harness writes to its probe file. */
    private function probe(): string
    {
        $harness = $this->harness();
        $start = strpos($harness, "\$tlsProbe -Encoding ascii -Value @'\n");
        self::assertIsInt($start, 'The harness no longer writes its probe as this test expects.');
        $start += strlen("\$tlsProbe -Encoding ascii -Value @'\n");
        $end = strpos($harness, "\n'@", $start);
        self::assertIsInt($end);

        return substr($harness, $start, $end - $start);
    }

    private function harness(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::HARNESS;
        self::assertFileExists($path, self::HARNESS . ' has moved, so this test checks nothing.');

        return str_replace("\r\n", "\n", (string) file_get_contents($path));
    }
}
