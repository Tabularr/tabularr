<?php

declare(strict_types=1);

namespace Tests\Unit\Visual;

use App\Core\Background\BackgroundSupervisor;
use PHPUnit\Framework\TestCase;

/**
 * The caps that keep a stalled visual run from becoming a silent half-hour, asserted
 * from outside the run.
 *
 * They cannot fence themselves. Removing any one of them leaves the suite passing: a
 * stack of long, silent waits, none of them modeled as an error, so nothing prints
 * while a run sits browserless for tens of minutes
 * (docs/TESTING.md "The visual suite"). One missing cap cost 744 seconds of
 * `Worker Cleanup` per stalled test, twice per test thanks to the retry.
 *
 * Read as text rather than executed. A `.mjs` module is not something PHP can run, and
 * `npm run test:visual` is a command nobody types while changing PHP. This suite runs
 * on every commit, which is where the fence has to be.
 */
final class PlaywrightConfigTest extends TestCase
{
    private function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relativePath): string
    {
        $source = file_get_contents($this->projectRoot() . '/' . $relativePath);
        self::assertIsString($source, "{$relativePath} is missing.");

        return $source;
    }

    /**
     * The integer assigned to $name, with JS numeric underscores removed.
     *
     * Three assignment spellings, because the config uses all three: `name: 15_000` in an
     * object, `name = 1` for a plain binding, and `process.env.NAME ??= "30000"` for the one
     * cap that has to travel through the environment.
     */
    private function numberAssignedTo(string $source, string $name): ?int
    {
        $pattern = '~\b' . preg_quote($name, '~') . '\s*(?:\?\?=|=|:)\s*"?([\d_ */+]+?)"?\s*[,;\n]~';
        if (preg_match($pattern, $source, $found) !== 1) {
            return null;
        }

        $expression = str_replace('_', '', trim($found[1]));
        if (preg_match('~^(\d+)$~', $expression, $single) === 1) {
            return (int) $single[1];
        }
        // `20 * 60000` and friends. The only arithmetic the config actually uses.
        if (preg_match('~^(\d+)\s*\*\s*(\d+)$~', $expression, $product) === 1) {
            return (int) $product[1] * (int) $product[2];
        }

        return null;
    }

    public function testAStalledNavigationFailsWellInsideTheTestTimeout(): void
    {
        $config = $this->read('playwright.config.mjs');

        $testTimeout = $this->numberAssignedTo($config, 'timeout');
        self::assertNotNull($testTimeout, 'The config declares no test timeout.');

        foreach (['navigationTimeout', 'actionTimeout'] as $cap) {
            $value = $this->numberAssignedTo($config, $cap);
            self::assertNotNull($value, "use.{$cap} is gone — a stalled page.goto is back to "
                . 'expiring the whole test, which tears down the uncapped worker fixture.');
            self::assertLessThan(
                $testTimeout,
                $value,
                "use.{$cap} must expire BEFORE the test does, or it never gets to be the "
                . 'failure and the reporter names the test instead of the URL.',
            );
        }
    }

    /**
     *  The single most expensive default in the suite. Playwright waits this long for a
     * worker that will not exit before force-killing it, and the stock value is five minutes.
     */
    public function testAWorkerThatWillNotExitIsForceKilledInUnderAMinute(): void
    {
        $config = $this->read('playwright.config.mjs');

        self::assertStringContainsString(
            'PWTEST_CHILD_PROCESS_TIMEOUT',
            $config,
            'Nothing overrides the 5-minute force-kill grace any more.',
        );

        $grace = $this->numberAssignedTo($config, 'PWTEST_CHILD_PROCESS_TIMEOUT');
        self::assertNotNull($grace, 'PWTEST_CHILD_PROCESS_TIMEOUT is named but not given a number.');
        self::assertLessThanOrEqual(60_000, $grace);
    }

    public function testTheWholeRunHasACeiling(): void
    {
        $globalTimeout = $this->numberAssignedTo($this->read('playwright.config.mjs'), 'globalTimeout');

        self::assertNotNull(
            $globalTimeout,
            'Without a globalTimeout the run has no upper bound at all, which is how a hang '
            . 'reaches 55 minutes without anything reporting a failure.',
        );
        self::assertLessThanOrEqual(60 * 60_000, $globalTimeout);
    }

    /**
     * The gate is named by its constant here so that renaming the constant without updating
     * the config fails in PHP, where the rename happens. Rather than in a Playwright run
     * nobody starts for weeks, as an unlink error on a database a runner still holds.
     */
    public function testTheFixtureServerIsToldNotToSpawnABackgroundRunner(): void
    {
        self::assertStringContainsString(
            BackgroundSupervisor::DISABLED_ENV,
            $this->read('playwright.config.mjs'),
            'The fixture web server will spawn a detached background runner that outlives the '
            . 'run holding the fixture database open.',
        );
    }

    /**
     * The fixture server sends no request outside the machine. Setup's step that looks for
     * services asked every usual port of the machine that runs the suite, and that machine's own
     * Sonarr, Plex, or Jellyfin answered, until the server was told not to.
     */
    public function testTheFixtureServerSendsNoRequestOutside(): void
    {
        self::assertMatchesRegularExpression(
            '~\bAPP_DISABLE_OUTBOUND_REQUESTS\s*:\s*"1"~',
            $this->read('playwright.config.mjs'),
            'The fixture web server may send requests to services on the machine that runs the suite.',
        );
    }

    /**
     * The fixture server runs PHP with the memory and the opcode cache of the app's own server.
     *
     * Under the development php.ini the built-in server has the 128 MB default and no opcode
     * cache for the command line, so every request compiled its classes again and peaked near
     * 120 MB, and a page that needed a little more ended in "Allowed memory size exhausted", which
     * failed pictures that had nothing to do with the page. A run in a worktree failed every
     * test that way. `.claude/launch.json` gives the preview 1 GB.
     */
    /** The fixture server's PHP arguments are tests/Visual/fixture-php.mjs's, which tests/js/visual-fixture-php.test.js runs. */
    public function testTheFixtureServerHasTheMemoryAndTheOpcodeCacheOfTheAppsServer(): void
    {
        $arguments = $this->read('tests/Visual/fixture-php.mjs');

        self::assertStringContainsString('fixturePhpArguments(port, documentRoot)', $this->read('tests/Visual/fixture-server.mjs'), 'The fixture server starts PHP with the arguments fixture-php.mjs gives.');
        self::assertMatchesRegularExpression('~"-d",\s*"memory_limit=(?:[5-9]\d\dM|[1-9]G)"~', $arguments, 'The fixture server runs PHP with the php.ini memory limit.');
        self::assertMatchesRegularExpression('~"-d",\s*"opcache\.enable_cli=1"~', $arguments, 'The fixture server compiles every class again on every request.');
        self::assertMatchesRegularExpression('~"-d",\s*"ffi\.enable=1"~', $arguments, 'Without FFI, a Windows fixture asks PowerShell for the memory on every request.');
    }

    public function testTheRunTidiesUpAfterItselfAtBothEnds(): void
    {
        $config = $this->read('playwright.config.mjs');

        foreach (['globalSetup', 'globalTeardown'] as $hook) {
            if (preg_match('~\b' . $hook . '\s*:\s*"([^"]+)"~', $config, $found) !== 1) {
                self::fail("The config declares no {$hook}.");
            }
            self::assertFileExists(
                $this->projectRoot() . '/' . ltrim($found[1], './'),
                "{$hook} points at a file that does not exist.",
            );
        }
    }

    /**
     * "ignore" is what left a refused bind indistinguishable from a slow start: the run sat at
     * the readiness poll for its full 120 seconds and said nothing. The wrapper the command now
     * runs is what makes "pipe" affordable, by keeping the per-request access log off the
     * reporter. So both halves are asserted, or piping would simply be reverted next time
     * somebody drowns in access lines.
     */
    public function testTheFixtureServersRealErrorsReachTheReporter(): void
    {
        $config = $this->read('playwright.config.mjs');

        self::assertMatchesRegularExpression('~\bstderr\s*:\s*"pipe"~', $config);
        self::assertStringContainsString('tests/Visual/fixture-server.mjs', $config);
    }

    /**
     *  The port has ONE owner, and PHP is told rather than asked to agree.
     *
     * The reaper kills a `php -S` on "the fixture port". While that port was a fixed 8833, two
     * worktrees running the suite at once. The ordinary state of this repository. Shared it,
     * and the second run's `pretest:visual` would have killed the first run's server mid-run. It
     * is derived from the checkout path now, and the derivation lives in one language: a second
     * implementation in PHP that drifted by one character would aim the reaper at somebody
     * else's server. So `pretest:visual` goes through Node, which decides the port and hands it
     * down in `VISUAL_PORT`, and no PHP file may carry a fallback of its own.
     */
    public function testTheFixturePortHasOneOwnerAndPhpIsToldIt(): void
    {
        self::assertStringContainsString(
            'visualPortFor(rootDir)',
            $this->read('tests/Visual/fixture-paths.mjs'),
            'The fixture port is no longer derived from the checkout, so two worktrees running '
            . 'the suite at once share one and the reaper kills the wrong server.',
        );

        $package = $this->read('package.json');
        self::assertMatchesRegularExpression(
            '~"pretest:visual"\s*:\s*"node tests/Visual/prepare\.mjs"~',
            $package,
            'pretest:visual no longer runs through the wrapper that hands PHP the port.',
        );

        foreach (['tests/Visual/prepare-fixture.php', 'tests/Visual/release-fixture-processes.php'] as $phpFile) {
            self::assertDoesNotMatchRegularExpression(
                '~VISUAL_PORT\'\s*\)\s*\?:~',
                $this->read($phpFile),
                "{$phpFile} invented a fallback port. There is no correct value for it to guess: "
                . 'a wrong one points the reaper at another checkout.',
            );
        }
    }

    /**
     * Each worker has its own fixture server and data root, and the counts must agree.
     *
     * `php -S` answers one request at a time and cannot fork on Windows, and a busy one
     * truncates the `/media` document, so workers sharing one server are slower and flakier than
     * one worker. Workers sharing one database see each other's writes in their screenshots.
     * Both halves therefore come from the same list in `fixture-paths.mjs`.
     */
    public function testEveryWorkerHasItsOwnFixtureServer(): void
    {
        $config = $this->read('playwright.config.mjs');

        self::assertMatchesRegularExpression(
            '~\bworkers\s*:\s*visualWorkerCount\b~',
            $config,
            'The worker count no longer comes from visualWorkerCount, so it can disagree with the '
            . 'number of fixture servers.',
        );
        self::assertMatchesRegularExpression(
            '~\bwebServer\s*:\s*visualSlots\.map\(~',
            $config,
            'The config no longer starts one fixture server per worker slot.',
        );
        self::assertMatchesRegularExpression(
            '~\bTABULARR_DATA_DIR\s*:\s*visualFixtureDirFor\(slot\)~',
            $config,
            'The fixture servers no longer each open their own data root.',
        );
        self::assertDoesNotMatchRegularExpression(
            '~^\s*baseURL\s*:~m',
            $config,
            'A config-wide baseURL sends every worker that misses tests/Visual/fixtures.js to one '
            . 'server, quietly. Without one, such a spec fails on its first navigation.',
        );
    }

    /**
     * A spec that imports Playwright's own `test` gets no per-worker `baseURL`, so every spec
     * imports the one in `tests/Visual/fixtures.js`.
     */
    public function testEverySpecImportsTheWorkerAwareTest(): void
    {
        $specs = glob($this->projectRoot() . '/tests/Visual/*.spec.js');
        self::assertIsArray($specs);
        self::assertNotEmpty($specs, 'No visual specs found.');

        foreach ($specs as $spec) {
            $source = file_get_contents($spec);
            self::assertIsString($source);
            $name = basename($spec);
            self::assertDoesNotMatchRegularExpression(
                '~\bfrom\s+"@playwright/test"~',
                $source,
                "{$name} imports from @playwright/test. Import test and expect from ./fixtures.js.",
            );
            self::assertMatchesRegularExpression(
                '~\bfrom\s+"\./fixtures\.js"~',
                $source,
                "{$name} does not import from ./fixtures.js.",
            );
        }
    }

    /**
     * The one cap that is not in the config file, because the wait it bounds takes no options.
     *
     * `browser.close()` deletes the throwaway Chrome profile with
     * `fs.promises.rm(dir, {maxRetries: 10})`, and Node retries per entry on a rising delay.
     * The host refuses those directories with no process holding them, so the retries cannot
     * win. 744,235 ms for one 170-entry profile, against 11 ms with the retries off, measured
     * 2026-09-16. That is the 744 s of `Worker Cleanup` that docs/TESTING.md "The visual
     * suite" names, and one failed test cost a run 102 of its 156 tests.
     *
     * It is asserted from outside the run for the reason every cap in this file is. Without it
     * the suite is still green, and a quarter of an hour slower per failed test.
     */
    public function testAnUndeletableBrowserProfileCannotEatTheRun(): void
    {
        $paths = $this->read('tests/Visual/fixture-paths.mjs');

        self::assertStringContainsString(
            'capBrowserProfileRemoval',
            $paths,
            "Nothing bounds Playwright's own deletion of the browser profile any more, so a "
            . 'profile the host refuses costs twelve minutes per failed test again.',
        );
        self::assertMatchesRegularExpression(
            '~capBrowserProfileRemoval\(\);~',
            $paths,
            'capBrowserProfileRemoval is defined but never called, and the module is the only '
            . 'thing every worker loads.',
        );

        $budget = $this->numberAssignedTo($paths, 'PROFILE_REMOVAL_BUDGET_MS');
        self::assertNotNull($budget, 'The profile removal has no deadline.');
        self::assertLessThanOrEqual(
            10_000,
            $budget,
            'A removal that cannot succeed is abandoned in seconds. What is left behind is '
            . 'what global-setup.mjs sweeps.',
        );

        self::assertStringContainsString(
            'maxRetries: 0',
            $paths,
            'The retries are back on, which is what turns a refusal into twelve minutes. '
            . 'Node retries per entry, and every entry of these trees is refused.',
        );
    }
}
