<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` falls back to the previous Caddyfile after a failed render only while
 * that file serves this install's web folder, as `deploy/run-app.sh` does.
 *
 * The behavioral half runs the script's own `Get-ForeignCaddyfileRoot` under Windows
 * PowerShell, cut out of the file so the supervisor itself does not start. The wiring half reads
 * `Prepare-Caddyfile`, because the refusal has to come before the line that uses the file.
 */
final class RunAppPowerShellCaddyfileFallbackTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function caddyfiles(): iterable
    {
        $own = 'C:/Program Files/Tabularr/web';

        yield 'this install, in the renderer\'s spelling' => [
            "\troot * \"{$own}\"\n\tphp_server {\n\t\troot \"{$own}\"\n\t}\n",
            '',
        ];
        yield 'this install, in another case and with a trailing slash' => [
            "\troot * \"c:\\program files\\tabularr\\web\\\"\n",
            '',
        ];
        yield 'another install' => [
            "\troot * \"C:/Users/lab/scripts/web\"\n\t\troot \"C:/Users/lab/scripts/web\"\n",
            'C:/Users/lab/scripts/web',
        ];
        yield 'this install and an unquoted other folder' => [
            "\troot * \"{$own}\"\n\t\troot /srv/other/web\n",
            '/srv/other/web',
        ];
        yield 'this install, handing off files' => [
            "	root * \"{$own}\"
	intercept {
		handle_response {
			file_server {
				root {resp.header.X-Tabularr-File-Root}
			}
		}
	}
	php_server {
		root \"{$own}\"
	}
",
            '',
        ];
        yield 'no root directive' => [
            "{\n\tadmin 127.0.0.1:2019\n}\n",
            'no folder, because ',
        ];
    }

    #[DataProvider('caddyfiles')]
    public function testOnlyACaddyfileServingThisInstallIsAFallback(string $caddyfile, string $expected): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('run-app-ps1-fallback');
        file_put_contents($dir . '/Caddyfile', $caddyfile);
        file_put_contents($dir . '/functions.ps1', $this->rootCheckFunctions());
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$appRoot = "C:\\Program Files\\Tabularr"',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            '[Console]::Out.Write((Get-ForeignCaddyfileRoot (Join-Path $PSScriptRoot "Caddyfile")))',
            '',
        ]));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '/probe.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        if ($expected === '') {
            self::assertSame('', $process->getOutput(), 'This install\'s own Caddyfile must stay a fallback.');

            return;
        }
        self::assertStringStartsWith($expected, $process->getOutput());
    }

    public function testARenderFailureRefusesAForeignCaddyfileBeforeUsingIt(): void
    {
        $prepare = $this->prepareCaddyfile();

        $checkAt = strpos($prepare, '$foreignRoot = Get-ForeignCaddyfileRoot $Caddyfile');
        $refuseAt = strpos($prepare, 'Exit-RefusedStart $refusal');
        $useAt = strpos($prepare, 'Using the existing Caddyfile at $Caddyfile');
        self::assertIsInt($checkAt, 'Prepare-Caddyfile no longer checks which folder the previous Caddyfile serves.');
        self::assertIsInt($refuseAt, 'A foreign previous Caddyfile must stop the start.');
        self::assertIsInt($useAt);
        self::assertLessThan($refuseAt, $checkAt);
        self::assertLessThan($useAt, $refuseAt, 'The refusal has to come before the fallback is taken.');

        self::assertMatchesRegularExpression(
            '/\$refusal = "Tabularr could not make its web server\'s settings, and the previous ones at \$Caddyfile serve \$foreignRoot '
            . 'rather than this install\'s \$ownWeb, so it was not started: \$renderError Fix that, then start Tabularr again\."/',
            $prepare,
            'The refusal must name both folders and the render error.',
        );
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        self::assertIsString($source);

        return $source;
    }

    private function rootCheckFunctions(): string
    {
        $source = $this->source();
        $start = strpos($source, 'function ConvertTo-ComparablePath');
        $end = strpos($source, 'function Prepare-Caddyfile');
        self::assertIsInt($start, 'run-app.ps1 no longer defines ConvertTo-ComparablePath.');
        self::assertIsInt($end);
        self::assertStringContainsString('function Get-ForeignCaddyfileRoot', substr($source, $start, $end - $start));

        return substr($source, $start, $end - $start);
    }

    private function prepareCaddyfile(): string
    {
        $source = $this->source();
        $start = strpos($source, 'function Prepare-Caddyfile');
        self::assertIsInt($start);
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start);
    }
}
