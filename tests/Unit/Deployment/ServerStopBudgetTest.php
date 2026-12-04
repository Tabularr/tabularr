<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Each stop window fits inside the next one, so a stop with browser tabs open ends on its own.
 *
 * A Mercure subscription never ends on its own. Without the Caddyfile's `grace_period` every
 * stop with a tab open waited for the supervisor's SIGKILL after 30 s, which a lab sweep
 * measured at 30.08 s. The grace period has to end before the window of the
 * supervisor that waits for it, and that window before the service manager's.
 */
final class ServerStopBudgetTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testTheTemplateRendersTheGracePeriodInTheGlobalBlock(): void
    {
        $template = $this->read('Caddyfile.template');
        $globalBlock = substr($template, 0, (int) strpos($template, "\n}\n"));

        self::assertMatchesRegularExpression(
            '/^\tgrace_period \{\{SHUTDOWN_GRACE_SECONDS\}\}s$/m',
            $globalBlock,
            'Without a global grace_period a stop with a Mercure subscriber connected never ends on its own.',
        );
    }

    public function testEachStopWindowFitsInsideTheNextOne(): void
    {
        $grace = SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS;

        $windowsSeconds = intdiv(
            self::number('/\[int\] \$GracefulStopMilliseconds = (\d+),/', $this->read('deploy/run-app.ps1')),
            1000,
        );
        $posixSeconds = self::number('/STOP_TIMEOUT_SECONDS="\$\{APP_LIFECYCLE_STOP_TIMEOUT:-(\d+)\}"/', $this->read('deploy/run-app.sh'));
        $unitSeconds = self::number('/^TimeoutStopSec=(\d+)s$/m', $this->read('deploy/linux/tabularr.service'));

        self::assertGreaterThan(0, $grace);
        // A second of margin, for the PHP requests that finish before the grace starts.
        self::assertLessThan($windowsSeconds - 1, $grace, 'run-app.ps1 forces the stop before the grace period ends.');
        self::assertLessThan($posixSeconds, $windowsSeconds);
        self::assertLessThan($unitSeconds, $posixSeconds, 'systemd kills the cgroup before run-app.sh is done waiting.');
    }

    private static function number(string $pattern, string $text): int
    {
        self::assertSame(1, preg_match($pattern, $text, $match), 'Nothing matches ' . $pattern . ', so this gate reads nothing.');

        return (int) ($match[1] ?? 0);
    }
}
