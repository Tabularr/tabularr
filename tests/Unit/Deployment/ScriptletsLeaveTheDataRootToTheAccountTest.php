<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Root writes nothing below the data root in any package's install script.
 *
 * The service account owns everything under `/var/lib/tabularr`, so it can replace any entry
 * there with a link to a file elsewhere. A root write, chown or chmod through that path would
 * hand the link's target to the account at the next upgrade. Provisioning and the Caddyfile
 * render therefore run as the account, every chown and chmod inside the data root runs as the
 * account, and the root port check writes no log file.
 */
final class ScriptletsLeaveTheDataRootToTheAccountTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield 'deb postinst' => ['deploy/debian/postinst'];
        yield 'rpm spec' => ['deploy/rpm/tabularr.spec'];
        yield 'arch install' => ['deploy/arch/tabularr.install'];
    }

    /**
     * The script's lines with its comments removed, each joined to its continuation lines.
     *
     * @return list<string>
     */
    private function commands(string $relative): array
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");
        $source = str_replace("\\\n", ' ', (string) file_get_contents($path));

        $commands = [];
        foreach (explode("\n", $source) as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                $commands[] = (string) preg_replace('/\s+/', ' ', $trimmed);
            }
        }

        return $commands;
    }

    #[DataProvider('scripts')]
    public function testTheAccountHelperRunsAsTheServiceAccount(string $relative): void
    {
        $commands = $this->commands($relative);
        $helper = array_search('as_account() {', $commands, true);

        self::assertIsInt($helper, "{$relative} no longer defines as_account().");
        self::assertMatchesRegularExpression(
            // The claim code's switch rides along, because provisioning reads it before config.json exists.
            '/^runuser -u (tabularr|"\$USER") -- env TABULARR_DATA_DIR="\$DATA_ROOT" TABULARR_CLAIM_CODE="\$\{CLAIM_CODE_SWITCH:-\}" "\$@"$/',
            $commands[$helper + 1] ?? '',
            "{$relative}'s as_account() no longer runs its command as the service account.",
        );
        if (str_contains($commands[$helper + 1] ?? '', '"$USER"')) {
            self::assertContains('USER=tabularr', $commands, "{$relative} names the account through \$USER, which no longer says tabularr.");
        }
    }

    #[DataProvider('scripts')]
    public function testProvisioningAndTheRenderRunAsTheAccount(string $relative): void
    {
        $runs = array_values(array_filter(
            $this->commands($relative),
            static fn(string $command): bool => preg_match('/php-cli "?(\$PROVISION|\$RENDER|\$APP_DIR\/bin\/(provision|render-caddyfile)\.php)"?/', $command) === 1,
        ));

        self::assertCount(2, $runs, "{$relative} no longer runs provision.php and render-caddyfile.php once each.");
        foreach ($runs as $run) {
            self::assertStringContainsString('as_account "$FRANKENPHP" php-cli ', $run, "{$relative} runs this as root: {$run}");
        }
    }

    /** The data root itself is the one path root may set, because /var/lib above it is root's. */
    #[DataProvider('scripts')]
    public function testRootChangesNothingInsideTheDataRoot(string $relative): void
    {
        foreach ($this->commands($relative) as $command) {
            if (preg_match('/\b(chown|chmod|install -d|mkdir|touch|find)\b/', $command) !== 1
                || preg_match('/\$(DATA_ROOT|CONFIG|CADDYFILE)\b/', $command) !== 1) {
                continue;
            }
            if ($command === 'install -d -o "$USER" -g "$USER" -m 0750 "$DATA_ROOT"'
                || $command === 'install -d -o tabularr -g tabularr -m 0750 "$DATA_ROOT"') {
                continue;
            }
            self::assertStringStartsWith('as_account ', $command, "{$relative} changes a path inside the data root as root: {$command}");
        }
    }

    /** The check runs as root, because only root can name another account's process. */
    #[DataProvider('scripts')]
    public function testThePortCheckWritesNoLogFile(string $relative): void
    {
        foreach ($this->commands($relative) as $command) {
            if (str_contains($command, 'bin/check-port.php')) {
                self::assertStringContainsString(' --no-log', $command, "{$relative} runs the port check as root with its log files on.");
            }
        }
    }
}
