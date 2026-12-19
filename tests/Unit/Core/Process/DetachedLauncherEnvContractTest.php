<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A cross-file contract gate over every class that spawns a DETACHED subprocess.
 *
 * A detached child's environment is whatever the launcher assembles for it. Today
 * {@see \App\Core\Process\DetachedProcess} merges the parent's `getenv()` underneath the
 * explicit extras, but that merge is an implementation detail this contract does not
 * lean on: several of these values (the Mercure public host, a per-run DB override) only
 * exist as *parameters*, and a value that matters must be forwarded explicitly rather
 * than trusted to be sitting in the parent's environment at spawn time. Omit the data
 * root and a child that misses it re-resolves from its own environment,
 * lands on `<app>/data`, creates its own empty database on first boot, and
 * then runs perfectly happily against the wrong library. No error, no crash, just work
 * disappearing into a database nobody reads.
 *
 * There are three of these launchers and they are a copy-paste lineage: WatcherLauncher
 * documents being copied from SchedulerLauncher, itself copied from TaskWorkerLauncher.
 * That lineage has already propagated one bug wholesale (a Windows spawn that never
 * detached). Per-class tests cannot catch a *fourth* launcher added later without the
 * data root, or one of the three quietly dropping a variable in a refactor. So this
 * gate discovers the launchers rather than listing them.
 *
 * It is a source-scanning gate, so it asserts its own floor first: a discovery step that
 * silently returns nothing would otherwise report "all launchers comply" while having
 * checked none of them.
 */
final class DetachedLauncherEnvContractTest extends TestCase
{
    /** Bumping this is fine; it exists so a collapsed scan cannot pass as compliance. */
    private const int KNOWN_LAUNCHER_COUNT = 4;

    /**
     * The markers that identify a detached-spawn site.
     *
     * Both entry points count. `DetachedProcess` routes to `NonInheritingSpawn` under the
     * dev server, but nothing stops a launcher calling the latter directly. And a child
     * spawned that way needs the environment just as much, so a gate that only knew the
     * one name would wave it straight through.
     */
    private const array SPAWN_MARKERS = [
        'DetachedProcess::spawnWindows',
        'NonInheritingSpawn::spawn',
    ];

    /**
     * Launchers that spawn an external binary rather than one of this app's own CLI
     * entry points, keyed by the reason.
     *
     * The contract below exists because a detached *PHP* child re-boots the app and has
     * to be told which data root and hub to use. ffmpeg boots nothing and reads neither,
     * so forwarding `TABULARR_DATA_DIR` or a Mercure JWT to it would be cargo cult. And worse,
     * it would teach the next reader that the list is ceremonial rather than load-bearing.
     *
     * {@see testAnExemptLauncherReallyDoesNotSpawnThisApp} keeps the exemption honest:
     * an entry here that starts spawning `bin/*.php` fails the build.
     */
    private const array EXTERNAL_BINARY_LAUNCHERS = [
        'src/Streaming/HlsProcessSupervisor.php' => 'spawns ffmpeg for an HLS transcode',
        // setup.exe. It is an Inno Setup installer, not a PHP entry point: it reads no
        // config.json, resolves no data root and publishes to no hub, so forwarding
        // TABULARR_DATA_DIR or a Mercure JWT to it would be cargo cult. And handing an installer's
        // environment a set of live signing keys for no reason is worse than useless.
        //
        // Its own environment concern runs the other way, and is handled where it belongs:
        // the installer is passed -DataDir explicitly on the command line by the wizard, so
        // nothing about where user data lives is left to be inherited.
        //
        // On the Mac app it starts deploy/macos/update-app.sh under bash, which boots no PHP
        // either: it checks the new app, swaps the two app folders, and opens the new app.
        'src/Updates/UpdateInstaller.php' => 'spawns the downloaded setup.exe, or the Mac app\'s update script, to update the app',
    ];

    /**
     * Every variable a detached child cannot resolve for itself.
     *
     * `ConsoleOutput::ENV_VAR` is never read from the parent at all, only set to a literal. It belongs here because it is precisely the
     * kind of thing a launcher forgets on one of its two platform branches. And the
     * failure is silent, because a flooding log is not an error. It got
     * `runtime/worker-bootstrap.log` to 321 MB once already.
     */
    private const array REQUIRED_FORWARDS = [
        'AppDataRoot::ENV_VAR',
        'ConsoleOutput::ENV_VAR',
        'TABULARR_DB_PATH',
        'MERCURE_HUB_URL',
        'MERCURE_JWT',
        'MERCURE_PUBLISHER_JWT_KEY',
    ];

    /**
     * The floor. Without it, a broken discovery step makes every assertion below
     * vacuously true and the gate reports success having inspected nothing.
     */
    public function testTheScanFindsTheKnownDetachedLaunchers(): void
    {
        $launchers = $this->detachedLaunchers();

        self::assertGreaterThanOrEqual(
            self::KNOWN_LAUNCHER_COUNT,
            count($launchers),
            sprintf(
                'Found only %d detached launcher(s); at least %d are known to exist. The scan '
                . 'has collapsed, so this gate is not checking anything.',
                count($launchers),
                self::KNOWN_LAUNCHER_COUNT,
            ),
        );
    }

    /**
     * The contract itself. A launcher that spawns detached must forward every variable
     * the child cannot work out on its own.
     */
    public function testEveryDetachedLauncherForwardsTheFullEnvironment(): void
    {
        $missing = [];
        foreach ($this->detachedLaunchers() as $relativePath => $source) {
            if (array_key_exists($relativePath, self::EXTERNAL_BINARY_LAUNCHERS)) {
                continue;
            }
            foreach (self::REQUIRED_FORWARDS as $needle) {
                if (!str_contains($source, $needle)) {
                    $missing[] = $relativePath . ' → ' . $needle;
                }
            }
        }

        self::assertSame([], $missing, implode("\n", array_merge(
            ['A detached launcher does not forward a variable its child cannot resolve alone:'],
            $missing,
            ['', 'Without these the child silently resolves a different data root / hub and keeps running.'],
        )));
    }

    /**
     * The exemption above must stay narrow. An "external binary" launcher that starts
     * invoking one of this app's CLI entry points is a PHP child by any other name, and
     * would then need the full environment. So catch that here rather than discovering
     * it as an empty database months later.
     */
    public function testAnExemptLauncherReallyDoesNotSpawnThisApp(): void
    {
        $launchers = $this->detachedLaunchers();

        foreach (self::EXTERNAL_BINARY_LAUNCHERS as $relativePath => $reason) {
            self::assertArrayHasKey(
                $relativePath,
                $launchers,
                sprintf('%s is exempted but no longer spawns detached — drop the entry.', $relativePath),
            );

            $code = $this->codeWithoutComments($launchers[$relativePath]);
            foreach (['bin/', 'PHP_BINARY', 'run.php'] as $phpChildMarker) {
                self::assertStringNotContainsString(
                    $phpChildMarker,
                    $code,
                    sprintf(
                        '%s is exempted from the environment contract because it %s, but it now '
                        . 'references "%s" — if it spawns this app, it must forward the full '
                        . 'environment like every other launcher.',
                        $relativePath,
                        $reason,
                        $phpChildMarker,
                    ),
                );
            }
        }
    }

    /**
     * The detector has to still detect. If `REQUIRED_FORWARDS` were emptied, or the
     * `str_contains` check inverted, the test above would pass on any source at all.
     * so run the same check against a launcher that is deliberately missing one.
     */
    public function testTheContractCheckActuallyRejectsAnIncompleteLauncher(): void
    {
        $incomplete = <<<'PHP'
        <?php
        // Forwards everything except the data root.
        $env[ConsoleOutput::ENV_VAR] = '1';
        $env['TABULARR_DB_PATH'] = getenv('TABULARR_DB_PATH');
        $env['MERCURE_HUB_URL'] = getenv('MERCURE_HUB_URL');
        $env['MERCURE_JWT'] = getenv('MERCURE_JWT');
        $env['MERCURE_PUBLISHER_JWT_KEY'] = getenv('MERCURE_PUBLISHER_JWT_KEY');
        DetachedProcess::spawnWindows($command, $logFile, $env);
        PHP;

        $missing = [];
        foreach (self::REQUIRED_FORWARDS as $needle) {
            if (!str_contains($incomplete, $needle)) {
                $missing[] = $needle;
            }
        }

        self::assertSame(
            ['AppDataRoot::ENV_VAR'],
            $missing,
            'The check must name the one missing forward, and only that one.',
        );
    }

    /**
     * Detached spawning is centralised. A launcher hand-rolling `proc_open` or
     * `cmd /C start` instead would reintroduce the bug this lineage already shipped
     * once. A Windows spawn that inherits the caller's stdout handle and therefore
     * never actually detaches, holding the caller for the child's entire lifetime.
     */
    public function testDetachedSpawningGoesThroughTheOneHelper(): void
    {
        $offenders = [];
        foreach ($this->detachedLaunchers() as $relativePath => $source) {
            // Comments are stripped first. Both launchers *document* the old
            // `cmd /C start "" /B` spawn in a comment explaining why it was replaced,
            // and a plain str_contains() flags that historical note as a live call.
            // a detector that reads documentation instead of code.
            if (str_contains($this->codeWithoutComments($source), 'cmd /C start')) {
                $offenders[] = $relativePath;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'A hand-rolled `cmd /C start` spawn does not detach — use DetachedProcess.',
        );
    }

    /** The same detector, proved against a real call rather than a comment about one. */
    public function testTheHandRolledSpawnDetectorIgnoresCommentsButCatchesCalls(): void
    {
        // Comment-only, which is exactly the shape both real launchers carry.
        $documented = <<<'PHP'
        <?php
        // Was exec() over 'cmd /C start "" /B …', which does not detach.
        DetachedProcess::spawnWindows($command, $logFile, $env);
        PHP;
        $offending = <<<'PHP'
        <?php
        exec('cmd /C start "" /B ' . $command);
        PHP;

        self::assertStringNotContainsString(
            'cmd /C start',
            $this->codeWithoutComments($documented),
            'A comment (and only a comment) mentioning the old spawn must not be flagged.',
        );
        self::assertStringContainsString(
            'cmd /C start',
            $this->codeWithoutComments($offending),
            'A real call must still be caught, or this gate polices nothing.',
        );
    }

    /** Whether the given text names any detached-spawn entry point. */
    private function mentionsASpawn(string $text): bool
    {
        foreach (self::SPAWN_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** The source with every comment and docblock removed. */
    private function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /**
     * Every launcher's source, keyed by repo-relative path.
     *
     * @return array<string, string>
     */
    private function detachedLaunchers(): array
    {
        $appDir = dirname(__DIR__, 4) . '/src';
        $found = [];

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($appDir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                continue;
            }
            $source = @file_get_contents($entry->getPathname());
            // Cheap prefilter: only the handful of files that mention a marker at all are
            // worth tokenising.
            if ($source === false || !$this->mentionsASpawn($source)) {
                continue;
            }
            // Then confirm against code, not prose. Infrastructure around the spawn refers to
            // `DetachedProcess::spawnWindows` in its docblocks to explain how the pieces relate;
            // counting those as launchers would demand they forward a data root they never pass
            // to anything, which teaches the next reader that this list is ceremonial. Same
            // reasoning as testDetachedSpawningGoesThroughTheOneHelper(). A detector that reads
            // documentation instead of code polices the wrong thing.
            $code = $this->codeWithoutComments($source);
            if (!$this->mentionsASpawn($code)) {
                continue;
            }
            // The helpers themselves define and route between the markers; neither is a launcher.
            if (str_contains($code, 'function spawnWindows') || str_contains($code, 'function spawn(')) {
                continue;
            }
            $relative = str_replace('\\', '/', $entry->getPathname());
            $found[substr($relative, strpos($relative, '/src/') + 1)] = $source;
        }

        ksort($found);

        return $found;
    }
}
