<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use DesktopCrateAudit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/audit-desktop-crates-core.php';

/**
 * `composer security` is one command over three package managers, and it stays out of the gate.
 *
 * An audit nobody runs is the state this replaced: three npm advisories, two of them high,
 * sat in `package-lock.json` because neither `composer audit` nor `npm audit` ran anywhere.
 * A single documented command is what makes running them a habit rather than a decision.
 *
 * It is deliberately not in `tools/gate.php`. Both audits fetch an advisory database, and on
 * a machine with no network they report nothing found, which is indistinguishable from a
 * clean result. A gate that answers clean while checking nothing is worse than no gate,
 * because the answer is then trusted.
 */
final class DependencyAuditCommandTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CHECKED = "    Fetching advisory database from `https://github.com/RustSec/advisory-db.git`\n"
        . "      Loaded 1566 security advisories (from /home/me/.cargo/advisory-db)\n"
        . "    Updating crates.io index\n"
        . "    Scanning /app/desktop/Cargo.lock for vulnerabilities (497 crate dependencies)\n"
        . "warning: 10 allowed warnings found\n";

    /**
     * @return array<mixed>
     */
    private function composer(): array
    {
        $path = dirname(__DIR__, 3) . '/composer.json';
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, $relative . ' has moved; this gate is now checking nothing.');

        return (string) file_get_contents($path);
    }

    public function testTheSecurityScriptRunsEveryAudit(): void
    {
        $composer = $this->composer();
        self::assertArrayHasKey('scripts', $composer);
        self::assertIsArray($composer['scripts']);
        self::assertArrayHasKey(
            'security',
            $composer['scripts'],
            'composer.json no longer declares the "security" script, so the documented command '
            . 'for auditing dependencies does not exist and neither audit runs anywhere.',
        );

        $steps = $composer['scripts']['security'];
        self::assertIsArray($steps);

        $joined = '';
        foreach ($steps as $step) {
            self::assertIsString($step, 'Every step of the security script is a command line.');
            $joined .= $step . "\n";
        }

        self::assertStringContainsString(
            'composer audit',
            $joined,
            'The security script no longer audits the PHP dependencies.',
        );
        self::assertStringContainsString(
            'npm audit --audit-level=high',
            $joined,
            'The security script no longer audits the JS dependencies at high. Without the '
            . 'threshold the command exits non-zero on every moderate advisory in dev tooling, '
            . 'and a command that is always red is a command that gets ignored.',
        );
        self::assertStringContainsString(
            'npm audit --prefix tools/lint --audit-level=high',
            $joined,
            'The security script no longer audits tools/lint, the lint toolchain with its own '
            . 'lockfile, which the root `npm audit` does not read.',
        );
        self::assertStringContainsString(
            '@php tools/audit-desktop-crates.php',
            $joined,
            'The security script no longer audits desktop/Cargo.lock, the desktop window\'s crates.',
        );
    }

    /** A crate that is vulnerable, unsound, or yanked fails the audit, and each exception is one a reading named. */
    public function testTheCrateAuditFailsOnMoreThanAVulnerability(): void
    {
        $audit = $this->read('tools/audit-desktop-crates.php');

        self::assertStringContainsString("'cargo', 'audit', '--file', \$lockfile, '--deny', 'unsound', '--deny', 'yanked'", $audit);
        self::assertSame(1, preg_match_all("/^    'RUSTSEC-/m", $audit), 'A new exception needs its reason beside it, and this count with it.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function uncheckedAudits(): iterable
    {
        yield 'no fetch' => ['/ +Fetching .*\n/', '', 'The advisories were not fetched.'];
        yield 'an empty list' => ['/1566/', '0', 'The advisories were not fetched.'];
        yield 'other crates' => ['/497/', '496', 'were not all read'];
        yield 'no lockfile' => ['/ +Scanning .*\n/', '', 'were not all read'];
        yield 'yanks turned off' => ['/ +Updating .*\n/', '', 'crates.io was not asked'];
        yield 'an index that could not be updated' => ['/warning: 10/', "warning: couldn't update crates.io index: timeout\nwarning: 10", 'crates.io was not asked'];
        yield 'an index that could not be opened' => ['/warning: 10/', "warning: couldn't open crates.io index: locked\nwarning: 10", 'crates.io was not asked'];
        yield 'one crate not looked up' => ['/warning: 10/', "error: couldn't check if the package is yanked: timeout\nwarning: 10", 'crates.io was not asked'];
    }

    /** cargo-audit exits 0 in each of these, and the audit must not. */
    #[DataProvider('uncheckedAudits')]
    public function testTheCrateAuditFailsWhenCargoAuditDidNotCheck(string $line, string $instead, string $said): void
    {
        $output = (string) preg_replace($line, $instead, self::CHECKED);

        self::assertNotSame(self::CHECKED, $output);
        self::assertStringContainsString($said, implode(' ', DesktopCrateAudit::unchecked($output, 497)));
        self::assertSame([], DesktopCrateAudit::unchecked(self::CHECKED, 497));
        self::assertSame([], DesktopCrateAudit::unchecked(str_replace("\n", "\r\n", self::CHECKED), 497));
    }

    /**
     * The window's lockfile holds the fix of every advisory cargo-audit cannot report, because
     * Tauri published it only in its own repositories.
     */
    public function testTheWindowsCratesHoldEveryFixRustSecDoesNotCarry(): void
    {
        self::assertSame([], DesktopCrateAudit::belowFixes($this->read('desktop/Cargo.lock')));
        self::assertStringContainsString(
            'DesktopCrateAudit::belowFixes($lock)',
            $this->read('tools/audit-desktop-crates.php'),
            'composer security no longer holds the lockfile to the fixes RustSec does not carry.',
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function lockfilesAgainstTheirFixes(): iterable
    {
        $lock = static fn(string ...$crates): string => implode('', array_map(
            static fn(string $crate): string => "[[package]]\nname = \"" . strtok($crate, ' ') . '"' . "\nversion = \"" . strtok(' ') . "\"\nsource = \"registry\"\n\n",
            $crates,
        ));

        $noTauri = 'The lockfile names no tauri crate, so the fix for GHSA-w28w-mhc8-qvjv could not be checked.';
        $noPlugin = 'The lockfile names no tauri-plugin-fs crate, so the fix for GHSA-9g54-6x48-9vpw could not be checked.';

        yield 'the release before the fix' => [$lock('serde 1.0.0', 'tauri 2.11.5', 'tauri-plugin-fs 2.5.2'), ['tauri 2.11.5 is older than 2.11.6, the first release with the fix for GHSA-w28w-mhc8-qvjv.']];
        yield 'the release with the fix' => [$lock('tauri 2.11.6', 'tauri-plugin-fs 2.5.2'), []];
        yield 'a later minor release' => [$lock('tauri 2.12.0', 'tauri-plugin-fs 2.6.0'), []];
        yield 'a two-digit patch read as a number' => [$lock('tauri 2.11.10', 'tauri-plugin-fs 2.5.10'), []];
        yield 'an old major release' => [$lock('tauri 1.8.3', 'tauri-plugin-fs 2.5.2'), ['tauri 1.8.3 is older than 2.11.6, the first release with the fix for GHSA-w28w-mhc8-qvjv.']];
        yield 'the file plugin' => [$lock('tauri 2.11.6', 'tauri-plugin-fs 2.5.1'), ['tauri-plugin-fs 2.5.1 is older than 2.5.2, the first release with the fix for GHSA-9g54-6x48-9vpw.']];
        yield 'a lockfile that names neither watched crate' => [$lock('serde 1.0.0'), [$noTauri, $noPlugin]];
        yield 'a lockfile without the file plugin' => [$lock('tauri 2.11.6'), [$noPlugin]];
        yield 'a crate whose name only starts the same' => [$lock('tauri-utils 2.9.3', 'tauri-plugin-fs-extra 2.5.2'), [$noTauri, $noPlugin]];
        yield 'two copies, one old' => [$lock('tauri 2.11.6', 'tauri 2.10.0', 'tauri-plugin-fs 2.5.2'), ['tauri 2.10.0 is older than 2.11.6, the first release with the fix for GHSA-w28w-mhc8-qvjv.']];
        yield 'Windows line ends' => [str_replace("\n", "\r\n", $lock('tauri 2.11.5', 'tauri-plugin-fs 2.5.2')), ['tauri 2.11.5 is older than 2.11.6, the first release with the fix for GHSA-w28w-mhc8-qvjv.']];
        yield 'an empty file' => ['', ['The lockfile names no crate, so no fix could be checked.']];
    }

    /**
     * @param list<string> $said
     */
    #[DataProvider('lockfilesAgainstTheirFixes')]
    public function testTheCrateAuditFailsBelowAFixRustSecDoesNotCarry(string $lockfile, array $said): void
    {
        self::assertSame($said, DesktopCrateAudit::belowFixes($lockfile));
    }

    /** A configuration on the machine can ignore an advisory nobody read. */
    public function testTheCrateAuditFailsWithAConfiguration(): void
    {
        $home = $this->createTemporaryDirectory('cargo-home');
        self::assertSame([], DesktopCrateAudit::configurations($home, $home));
        file_put_contents($home . '/audit.toml', "[yanked]\nenabled = false\n");
        self::assertSame([$home . '/audit.toml'], DesktopCrateAudit::configurations($home, $home));

        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/tools/audit-desktop-crates.php'], null, ['CARGO_HOME' => $home]);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('can turn off a check', $process->getErrorOutput());
        self::assertSame([], DesktopCrateAudit::configurations(dirname(__DIR__, 3) . '/desktop', $this->createTemporaryDirectory('cargo-home')));
    }

    /** A lockfile nothing read never reads as a clean one. */
    public function testTheCrateAuditFailsWithoutCargoAudit(): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/tools/audit-desktop-crates.php'], null, ['PATH' => '', 'Path' => '']);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('desktop/Cargo.lock was not checked', $process->getErrorOutput());
    }

    /**
     * A command nobody can find is a command nobody runs.
     */
    public function testTheCommandsTableNamesIt(): void
    {
        self::assertStringContainsString(
            '`composer security`',
            $this->read('AGENTS.md'),
            'AGENTS.md\'s commands table no longer names `composer security`, which is the only '
            . 'place a reader is told the audits exist.',
        );
    }

    /**
     * The gate must not grow a step that answers clean without a network.
     */
    public function testTheGateDoesNotRunTheAudits(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/tools/gate/*.php');
        self::assertIsArray($files);
        self::assertGreaterThan(5, count($files), 'tools/gate/ holds almost no code, so the read has collapsed.');
        $files[] = dirname(__DIR__, 3) . '/tools/gate.php';

        foreach ($files as $file) {
            $gate = (string) file_get_contents($file);
            self::assertNotSame('', $gate, $file);
            // The gate spells a command as an argv list, so the audit's own word is the sign.
            self::assertDoesNotMatchRegularExpression(
                "/'audit'|\b(?:composer|npm) audit\b|\bcomposer security\b|'security'/",
                $gate,
                basename($file) . ' runs a dependency audit. Both audits fetch an advisory database, so '
                . 'offline they report nothing found, and the gate then passes having checked nothing. '
                . 'Run it as its own step before a release instead.',
            );
        }
    }
}
