<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `.deb`'s maintainer scripts start, restart, and stop the service through
 * `deb-systemd-invoke`, which asks `/usr/sbin/policy-rc.d` first.
 *
 * A chroot, an image build, or a container that installs the package puts a policy-rc.d in place
 * that refuses every start, and Debian asks every maintainer script to honor it. A plain
 * `systemctl start` does not ask, so the install started Tabularr where nothing may run. The
 * package depends on init-system-helpers, which installs `deb-systemd-invoke`, so the scripts call
 * it directly, as debhelper's own scripts do.
 */
final class DebianServiceActionsAskPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function scripts(): iterable
    {
        yield 'postinst' => ['deploy/debian/postinst', ['start', 'try-restart']];
        yield 'prerm' => ['deploy/debian/prerm', ['stop']];
    }

    /** @param list<string> $actions */
    #[DataProvider('scripts')]
    public function testEveryServiceActionGoesThroughDebSystemdInvoke(string $relative, array $actions): void
    {
        $script = $this->commands($relative);

        self::assertDoesNotMatchRegularExpression(
            '/^\s*systemctl (?:start|stop|restart|try-restart|reload)\b/m',
            $script,
            "{$relative} runs systemctl on the unit, which does not ask policy-rc.d.",
        );

        foreach ($actions as $action) {
            self::assertMatchesRegularExpression(
                '/^\s*(?:deb-systemd-invoke ' . preg_quote($action, '/') . ' tabularr\.service|service_action ' . preg_quote($action, '/') . ')\b/m',
                $script,
                "{$relative} no longer runs {$action} through deb-systemd-invoke.",
            );
        }
    }

    /** postinst's helper hands its action to deb-systemd-invoke. */
    public function testThePostinstHelperAsksPolicyFirst(): void
    {
        $script = $this->commands('deploy/debian/postinst');

        self::assertMatchesRegularExpression(
            '/^service_action\(\) \{\n\s+deb-systemd-invoke "\$1" tabularr\.service\n\}$/m',
            $script,
        );
    }

    /**
     * The report asks the policy-rc.d deb-systemd-invoke asks, and reads its 101 as
     * deb-systemd-invoke does. {@see DebianReportFollowsPolicyTest} runs the report with it.
     */
    public function testTheReportAsksThePolicyDebSystemdInvokeAsks(): void
    {
        foreach (['deploy/debian/postinst', 'deploy/debian/postrm'] as $relative) {
            $script = $this->commands($relative);

            self::assertMatchesRegularExpression('/^POLICY=\/usr\/sbin\/policy-rc\.d$/m', $script, $relative);
            self::assertMatchesRegularExpression('/^\s+"\$POLICY" tabularr\.service "?\$?\w[\w-]*"? >\/dev\/null 2>&1 \|\| status=\$\?$/m', $script, $relative);
            self::assertMatchesRegularExpression('/^\s+(?:\[ "\$status" = 101 \]|if \[ "\$status" = 101 \]; then)$/m', $script, $relative);
        }
    }

    /** The helper comes with init-system-helpers, which the package must keep depending on. */
    public function testThePackageDependsOnTheHelpersPackage(): void
    {
        $control = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/debian/control');

        self::assertMatchesRegularExpression('/^Depends:[^\n]*\binit-system-helpers\b/m', $control);
    }

    /** The script without its comment lines. */
    private function commands(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved, so this test checks nothing.");
        $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));

        return implode("\n", array_filter($lines, static fn(string $line): bool => !str_starts_with(ltrim($line), '#')));
    }
}
