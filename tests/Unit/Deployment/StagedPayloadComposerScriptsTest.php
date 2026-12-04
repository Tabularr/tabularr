<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * A release build's `composer install` runs inside the STAGED payload, which has no `tools/`.
 *
 * Measured 2026-09-05, and it had broken every non-Docker build for three days without
 * anyone noticing. `composer.json` gained `post-install-cmd: @php tools/patches/apply-patches.php`
 * (commit 2659, 2026-09-02) so that a checkout with an existing `vendor/` still gets the
 * vendor patches. The right fix for a developer tree. But both staged builds copy an
 * ALLOWLIST of the repository into a temp directory and run `composer install --no-dev`
 * *there*, and `tools/` is not on either list, correctly: it is developer tooling that no
 * installed machine has any use for. So composer ran a post-install script whose file was
 * not in the tree:
 *
 * > @php tools/patches/apply-patches.php
 * Could not open input file: tools\patches\apply-patches.php
 * Script @php tools/patches/apply-patches.php handling the post-install-cmd event
 * returned with error code 1
 *
 * `composer install` exits 1, and both builders check that exit code, so `build.ps1
 * -Target windows` and `-Target deb|rpm` failed at the vendor step with a message that
 * names composer rather than the missing file. Nothing else went wrong; the newest `.deb`
 * in `dist/` was 271 commits stale and the newest installer 423, which is what "no shape
 * has been buildable since" looks like from the outside.
 *
 * The Dockerfile was the only one that survived, because it already passed `--no-scripts`
 * for its own reason (it installs vendor in a builder stage without the app tree). But
 * the flag is the same flag. This gate makes it the rule for all three.
 *
 * The contract is that a `composer install` running inside a staged payload passes
 * `--no-scripts`. A production install has nothing to patch anyway. The one patched package,
 * `infection/infection`, is a dev dependency that `--no-dev` never installs, so the script is
 * noise there even where it could run.
 *
 * Asserted against the build scripts' source. Running them for real needs WSL, Inno Setup
 * and a Docker daemon, and a gate that skips itself when a tool is absent is a gate that
 * reports clean while checking nothing.
 */
final class StagedPayloadComposerScriptsTest extends TestCase
{
    /** The three builders that run `composer install` inside a staged tree. */
    private const array BUILDERS = [
        'deploy/linux/stage-payload.sh',
        'deploy/windows/installer/build-installer.ps1',
        'deploy/docker/Dockerfile',
    ];

    /**
 * The composer events that fire during an ordinary `composer install`.
 *
 * `mutate` and `test` are named scripts, run only when someone types them, and are not
 * this test's business. Nothing in a build invokes them.
 */
    private const array INSTALL_EVENTS = [
        'pre-install-cmd',
        'post-install-cmd',
        'pre-update-cmd',
        'post-update-cmd',
        'pre-autoload-dump',
        'post-autoload-dump',
    ];

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The `composer install` command lines in a build script, comments and log strings out.
 *
 * Matched on `--no-interaction` rather than on the shell syntax around the word
 * `composer`, because all three spellings differ (`run_composer`, `& composer`,
 * `RUN composer`) while every real invocation is non-interactive and no prose mention
 * is. `build-installer.ps1` says "composer install --no-dev" in a `Write-Log` line and
 * again inside the `throw` that reports its exit code; both would otherwise read as
 * invocations, and one of them can never carry a flag.
 *
 * @return list<string>
 */
    private function installInvocations(string $source): array
    {
        $found = [];

        foreach (explode("\n", $source) as $line) {
            if (str_contains($line, 'composer install') && str_contains($line, '--no-interaction')) {
                $found[] = trim($line);
            }
        }

        return $found;
    }

    /**
 * Every staged `composer install` passes `--no-scripts`.
 */
    public function testEveryStagedComposerInstallSkipsScripts(): void
    {
        foreach (self::BUILDERS as $builder) {
            $invocations = $this->installInvocations($this->read($builder));

            self::assertNotSame(
                [],
                $invocations,
                "$builder no longer contains a recognizable `composer install` line, so this "
                . 'gate stopped checking it. Either the build moved or the invocation lost '
                . '`--no-interaction`, which is how this test finds one.',
            );

            foreach ($invocations as $invocation) {
                self::assertStringContainsString(
                    '--no-scripts',
                    $invocation,
                    "$builder runs composer install inside the staged payload without "
                    . '--no-scripts. The stage carries an allowlist of the repository and not '
                    . '`tools/`, so an install-time script in composer.json names a file that '
                    . "is not there and the build fails at the vendor step:\n  $invocation",
                );
            }
        }
    }

    /**
 * The reason for the flag is real: the install-time scripts live outside every payload.
 *
 * Without this half, the assertion above is a rule with no stated cause, and someone
 * who later adds `tools/` to a payload allowlist has no way to learn that the flag was
 * about that. If a script ever does live inside the staged tree, this fails and asks
 * for the decision to be made again rather than silently keeping a flag nobody needs.
 */
    public function testComposerInstallScriptsLiveOutsideEveryStagedPayload(): void
    {
        $composer = json_decode($this->read('composer.json'), true);
        self::assertIsArray($composer, 'composer.json is not readable JSON.');

        $staged = array_merge($this->windowsPayload(), $this->linuxPayload());
        self::assertNotSame([], $staged, 'Neither payload allowlist could be read.');

        $scripts = is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [];
        $checked = 0;

        foreach (self::INSTALL_EVENTS as $event) {
            foreach ((array) ($scripts[$event] ?? []) as $command) {
                if (!is_string($command) || preg_match('~([\w./-]+\.php)~', $command, $match) !== 1) {
                    continue;
                }

                ++$checked;
                $top = explode('/', $match[1])[0];

                self::assertNotContains(
                    $top,
                    $staged,
                    "composer.json's `$event` runs {$match[1]}, which IS staged into a release "
                    . 'payload. The --no-scripts rule above was adopted because these scripts '
                    . 'are absent from the stage; if that has changed, decide again whether the '
                    . 'flag should stay rather than leaving both in place.',
                );
            }
        }

        self::assertGreaterThan(
            0,
            $checked,
            'No install-time composer script names a PHP file any more. If composer.json has '
            . 'stopped running scripts on install, --no-scripts is no longer load-bearing and '
            . 'this pair of tests should be retired deliberately.',
        );
    }

    /**
 * The Windows installer's `$payload = @('src', 'bin', …)` allowlist.
 *
 * @return list<string>
 */
    private function windowsPayload(): array
    {
        $source = $this->read('deploy/windows/installer/build-installer.ps1');
        self::assertSame(
            1,
            preg_match('/\$payload\s*=\s*@\(([^)]*)\)/', $source, $match),
            'build-installer.ps1 no longer declares $payload as a single @(...) list.',
        );

        preg_match_all("/'([^']+)'/", $match[1] ?? '', $names);

        return $names[1];
    }

    /**
 * The Linux stage's `for item in src bin deploy … ; do` allowlist.
 *
 * @return list<string>
 */
    private function linuxPayload(): array
    {
        $source = $this->read('deploy/linux/stage-payload.sh');
        self::assertSame(
            1,
            preg_match('/for item in ([^;]+); do/', $source, $match),
            'stage-payload.sh no longer declares its payload as a single `for item in …` list.',
        );

        return array_values(array_filter(preg_split('/\s+/', trim($match[1] ?? '')) ?: []));
    }
}
