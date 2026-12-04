<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\Deployment\ClaimCodeSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Linux package's first provisioning sees the claim code's switch where its service does: the
 * line `TABULARR_CLAIM_CODE=1` in /etc/default/tabularr or /etc/sysconfig/tabularr, the files
 * deploy/linux/tabularr.service reads its environment from, with the last line winning.
 *
 * The `.deb`'s postinst, the `.rpm`'s scriptlet, and the Arch package's install script each carry
 * the same reader, and each hands what it read to provisioning.
 */
final class PackageClaimCodeSwitchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The scripts that run provisioning on a first install. */
    private const array SCRIPTS = ['deploy/debian/postinst', 'deploy/rpm/tabularr.spec', 'deploy/arch/tabularr.install'];

    /** The environment files, in the order the unit reads them. */
    private const array FILES = ['/etc/default/tabularr', '/etc/sysconfig/tabularr'];

    public function testTheUnitReadsTheFilesTheScriptsRead(): void
    {
        $unit = (string) file_get_contents(self::REPO_ROOT . '/deploy/linux/tabularr.service');

        self::assertSame(1, preg_match_all('~^EnvironmentFile=-/etc/default/tabularr$~m', $unit));
        self::assertGreaterThan(
            strpos($unit, 'EnvironmentFile=-/etc/default/tabularr'),
            strpos($unit, 'EnvironmentFile=-/etc/sysconfig/tabularr'),
        );
    }

    public function testEachScriptCarriesTheSameReaderAndHandsItToProvisioning(): void
    {
        $readers = [];
        foreach (self::SCRIPTS as $script) {
            $source = (string) file_get_contents(self::REPO_ROOT . '/' . $script);
            $readers[$script] = self::reader($source, $script);
            self::assertStringContainsString('CLAIM_CODE_SWITCH="$(claim_code_switch)"', $source, $script);
            self::assertMatchesRegularExpression(
                '~as_account\(\) \{\n    runuser -u \S+ -- env TABULARR_DATA_DIR="\$DATA_ROOT" ' . ClaimCodeSwitch::ENV_VAR . '="\$\{CLAIM_CODE_SWITCH:-\}" "\$@"\n\}~',
                $source,
                $script,
            );
        }

        self::assertCount(1, array_unique($readers), 'The three scripts read the switch the same way.');
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function files(): iterable
    {
        yield 'no file' => [[], '', ''];
        yield 'the Debian file' => [['/etc/default/tabularr' => "TABULARR_CLAIM_CODE=1\n"], '', '1'];
        yield 'the Fedora file, quoted, with Windows line ends' => [['/etc/sysconfig/tabularr' => "# Tabularr\r\nTABULARR_CLAIM_CODE=\"1\"\r\n"], '', '1'];
        yield 'the later file wins, as in the unit' => [
            ['/etc/default/tabularr' => "TABULARR_CLAIM_CODE=1\n", '/etc/sysconfig/tabularr' => "TABULARR_CLAIM_CODE=0\n"], '', '0',
        ];
        yield 'the last line of a file wins' => [['/etc/default/tabularr' => "TABULARR_CLAIM_CODE=0\n  TABULARR_CLAIM_CODE=on\n"], '', 'on'];
        yield 'another variable is not read' => [['/etc/default/tabularr' => "OTHER_TABULARR_CLAIM_CODE=1\nTABULARR_DATA_DIR=/srv/t\n"], '', ''];
        yield 'the install command wins' => [['/etc/default/tabularr' => "TABULARR_CLAIM_CODE=0\n"], '1', '1'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('files')]
    public function testTheReaderFindsTheSwitch(array $files, string $given, string $expected): void
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the package scripts with.');
        }
        $etc = $this->createTemporaryDirectory('package-claim-switch');
        $reader = self::reader((string) file_get_contents(self::REPO_ROOT . '/' . self::SCRIPTS[0]), self::SCRIPTS[0]);
        foreach (self::FILES as $index => $file) {
            $stand = ContainerEntrypointRefusalTest::posixPath($etc) . '/env' . $index;
            $reader = str_replace($file, $stand, $reader);
            if (isset($files[$file])) {
                file_put_contents($etc . '/env' . $index, $files[$file]);
            }
        }

        $process = new Process([$bash, '-c', $reader . "\nclaim_code_switch"], null, [ClaimCodeSwitch::ENV_VAR => $given]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame($expected, trim($process->getOutput()));
    }

    /** The reader's function in a script. */
    private static function reader(string $source, string $script): string
    {
        self::assertSame(1, preg_match('~^claim_code_switch\(\) \{\n.*?^\}$~ms', $source, $match), $script);

        return $match[0] ?? '';
    }
}
