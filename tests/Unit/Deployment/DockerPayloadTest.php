<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * What the container image is allowed to carry under `deploy/`.
 *
 * The third copy of a decision that already has two gates. `build-installer.ps1` stages an
 * allowlist and {@see InstallerPayloadTest} checks it; `stage-payload.sh` trims a list and
 * {@see DebianPayloadTest} checks that; the Dockerfile trims its own list and. Until
 * 2026-08-18. Nothing checked it at all.
 *
 * It had drifted, and it shipped. `build.ps1`, `build.cmd`, `git-hooks/` and
 * `render-php-ini.ps1` were all absent from the Dockerfile's `rm -rf`, so every image built
 * since each of those files was added carried it: this repository's own build tooling and
 * its git hooks, inside a container distributed to users. The `.deb` never carried them,
 * because the list *it* uses did name them. Which is exactly the point. Two copies of one
 * decision drift, and the copy without a test is the one that drifts silently.
 *
 * It was found by `deploy/linux/verify-install.sh`'s artifact-hygiene row the first time
 * that harness was ever pointed at the image. This test exists so the next one is found
 * before a build rather than after it.
 *
 * The contract: an image needs `run-app.sh`, `php.posix.ini`, `check-runtime-extensions.php`,
 * and `deploy/docker/`. The entrypoint and the healthcheck this shape runs. Everything else
 * under `deploy/` is build-time material or another platform's.
 *
 * Asserted against the Dockerfile's source rather than a built image, deliberately:
 * building one needs a daemon, and a gate that skips itself when a tool is absent is a gate
 * that reports clean while checking nothing.
 */
final class DockerPayloadTest extends TestCase
{
    /**
 * What an image legitimately keeps.
 *
 * `docker` is here and is not in {@see DebianPayloadTest::SHIPS}. The image genuinely
 * runs `deploy/docker/entrypoint.sh` as its entrypoint and `healthcheck.php` from its
 * HEALTHCHECK, where a Debian install runs neither. `notify-status.php` is here because
 * `run-app.sh` names it, although the supervisor runs it only under a systemd unit.
 */
    private const array SHIPS = ['run-app.sh', 'php.posix.ini', 'check-runtime-extensions.php', 'notify-status.php', 'docker'];

    /** A reference that names an image by digest. */
    private const string DIGEST = '/@sha256:[0-9a-f]{64}$/';

    /** The base each architecture's runtime stage starts from, by the ARG that names it. */
    private const array RUNTIME_BASES = ['amd64' => 'DEBIAN_IMAGE', 'arm64' => 'DEBIAN_IMAGE'];

    /** The trimmed runtime each architecture's stage copies, as deploy/linux/build-frankenphp.sh names it. */
    private const array RUNTIME_FILES = ['amd64' => 'frankenphp-linux-x86_64', 'arm64' => 'frankenphp-linux-aarch64'];

    /** Build contexts `deploy/build.ps1` passes by name, which `COPY --from=` reads without pulling. */
    private const array BUILD_CONTEXTS = ['runtime'];

    private function dockerfile(): string
    {
        $path = dirname(__DIR__, 3) . '/deploy/docker/Dockerfile';
        self::assertFileExists($path, 'The Dockerfile has moved; this gate is now checking nothing.');

        return (string) file_get_contents($path);
    }

    /**
 * Every `./deploy/...` path the image removes.
 *
 * Scoped to `RUN rm -rf` and its line continuations, for the same reason
 * {@see DebianPayloadTest::trimmed()} is scoped to its own block: the file names paths
 * under `deploy/` for other reasons. `COPY deploy ./deploy` and the `chmod` on
 * `run-app.sh` among them. And a whole-file match reads a thing that must SHIP as a
 * thing that is removed.
 *
 * @return list<string>
 */
    private function trimmed(): array
    {
        $paths = [];
        $inBlock = false;

        foreach (explode("\n", $this->dockerfile()) as $line) {
            $trimmedLine = trim($line);

            if (!$inBlock) {
                $inBlock = preg_match('/^RUN\s+rm\s+-rf/', $trimmedLine) === 1;
                if (!$inBlock) {
                    continue;
                }
            }

            if (preg_match_all('#\./deploy/([^\s\\\\]+)#', $trimmedLine, $matches) > 0) {
                foreach ($matches[1] as $match) {
                    $paths[] = rtrim($match, '/');
                }
            }

            if (!str_ends_with($trimmedLine, '\\')) {
                $inBlock = false;
            }
        }

        return $paths;
    }

    public function testTheTrimListIsActuallyBeingRead(): void
    {
        // Without this, a restructured RUN line would make every assertion below iterate an
        // empty list and pass while checking nothing.
        self::assertGreaterThanOrEqual(
            5,
            count($this->trimmed()),
            'The Dockerfile yielded almost no "./deploy/..." removals. Either the rm -rf was '
            . 'restructured or it has been dropped, and this gate can no longer see what the '
            . 'image ships.',
        );
    }

    public function testEveryDeployEntryEitherShipsInTheImageOrIsTrimmed(): void
    {
        $trimmed = $this->trimmed();

        $entries = scandir(dirname(__DIR__, 3) . '/deploy');
        self::assertNotFalse($entries, 'deploy/ could not be read; this gate is now checking nothing.');

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, self::SHIPS, true)) {
                continue;
            }

            self::assertContains(
                $entry,
                $trimmed,
                sprintf(
                    'deploy/%s would ship inside the container image. The Dockerfile COPYs deploy/ '
                    . 'wholesale and trims it back, so anything new lands in the image by default — '
                    . 'which is how this repository\'s build scripts and git hooks came to be '
                    . 'distributed inside it. Add it to the Dockerfile\'s rm -rf, or to this test\'s '
                    . 'SHIPS list if the image genuinely runs it.',
                    $entry,
                ),
            );
        }
    }

    /**
     * Every file under `deploy/` that a script in the image runs or reads stays in the image. The
     * entrypoint, the supervisor, the health check, and the Dockerfile's own HEALTHCHECK and
     * ENTRYPOINT name them through `$APP_DIR/deploy/`, `$APP_ROOT/deploy/`, or `/app/deploy/`, and a
     * name the Dockerfile's `rm -rf` removes fails only in a running container, where nothing
     * reports it. The supervisor's `deploy/macos/server-bundle` is left out, because only a macOS
     * install runs that line. {@see DebianPayloadTest} holds the Linux packages to the same rule.
     */
    public function testEveryDeployFileAScriptInTheImageNamesIsInTheImage(): void
    {
        $root = dirname(__DIR__, 3) . '/deploy/';
        $named = [];
        foreach (['run-app.sh', 'docker/entrypoint.sh', 'docker/healthcheck.php', 'docker/holds-data.php', 'docker/Dockerfile'] as $script) {
            self::assertFileExists($root . $script, "deploy/{$script} has moved, so this test no longer reads the files it names.");
            preg_match_all('#(?:\$\{?APP_(?:ROOT|DIR)\}?|/app)/deploy/([A-Za-z0-9._/-]+)#', (string) file_get_contents($root . $script), $found);
            foreach ($found[1] as $path) {
                if (!str_starts_with($path, 'macos/')) {
                    $named[$path] = $script;
                }
            }
        }
        self::assertArrayHasKey('docker/healthcheck.php', $named, 'The scripts no longer name the health check, so this test reads nothing.');

        $trimmed = $this->trimmed();
        foreach ($named as $path => $script) {
            self::assertFileExists($root . $path, sprintf('deploy/%s names deploy/%s, which does not exist.', $script, $path));
            foreach ($trimmed as $removed) {
                self::assertFalse(
                    $path === $removed || str_starts_with($path, $removed . '/'),
                    sprintf('deploy/%s names deploy/%s, which the Dockerfile removes from the image.', $script, $path),
                );
            }
        }
    }

    public function testTheThingsTheImageRunsAreNotTrimmed(): void
    {
        $trimmed = $this->trimmed();

        foreach (self::SHIPS as $required) {
            self::assertNotContains(
                $required,
                $trimmed,
                sprintf(
                    'The Dockerfile removes deploy/%s from the image, but the image runs it. The '
                    . 'container would build and then fail to start.',
                    $required,
                ),
            );
        }
    }

    /**
 * The image's own build output does not go inside the image.
 *
 * `deploy/docker/dist/` is where `docker save` writes an archive of this very image.
 * Measured at 1.2 GB. `deploy/docker` is in {@see SHIPS}, so the directory-level rule
 * above would happily let its `dist/` subdirectory through, and each build would then
 * carry the previous image inside the new one. That is the bug that tripled setup.exe
 * (see {@see InstallerPayloadTest}), with a much worse constant.
 */
    public function testTheSavedImageArchiveIsNotCopiedIntoTheImage(): void
    {
        self::assertContains(
            'docker/dist',
            $this->trimmed(),
            'The Dockerfile no longer removes deploy/docker/dist. That is where a `docker save` '
            . 'archive of this image lands, so leaving it in place makes every build embed the '
            . 'previous image and roughly double in size, with nothing to warn you but the number.',
        );
    }

    /**
 * And a build-output directory must be excluded from the CONTEXT, not merely
 * deleted in the Dockerfile.
 *
 * This is the assertion the other three in this file could not make, and the
 * distinction is not academic. It shipped. `RUN rm -rf ./deploy/docker/dist` was
 * present, correct, and completely ineffective: the Dockerfile does
 * `COPY deploy ./deploy` first, an image is a *stack of layers*, and deleting a file in
 * a later layer removes it from the filesystem view while leaving every byte in the
 * image. Measured 2026-08-18: the `COPY deploy ./deploy` layer came out at 1.32 GB
 * and the image went 1.2 GB to 2.53 GB, one build after a `docker save` archive first
 * landed in that directory. `docker history` shows it; a `ls /app/deploy` inside the
 * running container looks immaculate, and so did {@see
 * testTheSavedImageArchiveIsNotCopiedIntoTheImage} above.
 *
 * So build output has to be kept out of the build context entirely, which is
 * `.dockerignore`'s job and nothing else's.
 */
    public function testEveryBuildOutputDirectoryIsExcludedFromTheBuildContext(): void
    {
        $directives = $this->dockerignoreDirectives();

        // Every place a build writes an artifact. Each is tens or hundreds of megabytes,
        // and `deploy/docker/dist` is the one that contains a copy of this very image.
        $outputs = [
            'deploy/debian/dist/',
            'deploy/rpm/dist/',
            'deploy/docker/dist/',
            'deploy/linux/dist/',
            'deploy/macos/build-cache/',
            'deploy/notices/dist/',
            'deploy/windows/installer/build-cache/',
            'deploy/windows/installer/dist/',
        ];

        foreach ($outputs as $output) {
            self::assertContains(
                $output,
                $directives,
                sprintf(
                    '%s is not an active directive in .dockerignore, so it enters the build context '
                    . 'and lands in the COPY layer. Removing it later in the Dockerfile does NOT '
                    . 'undo that — layers are additive, and the bytes stay in the image. This exact '
                    . 'omission took the image from 1.2 GB to 2.53 GB with every other check green.',
                    $output,
                ),
            );
        }
    }

    /**
 * The image carries no `docs/`, as the Windows installer and the Linux packages carry none.
 *
 * The folder is kept out of the build context rather than left uncopied, so no later
 * `COPY` can bring it back. Until 2026-10-10 the image copied all of it, the notes that
 * that named one machine included.
 */
    public function testTheImageDoesNotShipTheEngineeringDocs(): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/^COPY\s+docs\b/m',
            $this->dockerfile(),
            'The Dockerfile copies docs/ into the image again. Those are engineering documents for '
            . 'this repository, not help for the person running the app.',
        );
        self::assertContains(
            'docs/',
            $this->dockerignoreDirectives(),
            'docs/ is not an active directive in .dockerignore, so it enters the build context.',
        );
    }

    /**
 * The website is its own program in `site/`, and the image never carries it.
 */
    public function testTheImageDoesNotShipTheWebsite(): void
    {
        self::assertDoesNotMatchRegularExpression('/^COPY\s+site\b/m', $this->finalStage(), 'The Dockerfile copies the website into the image.');
        self::assertMatchesRegularExpression('~^presets/$~m', (string) file_get_contents(dirname(__DIR__, 3) . '/.dockerignore'), 'The preset website enters the build context.');
        self::assertMatchesRegularExpression('~^feedback/$~m', (string) file_get_contents(dirname(__DIR__, 3) . '/.dockerignore'), 'The feedback website enters the build context.');
        self::assertDoesNotMatchRegularExpression('/^COPY\s+--from=help\s+\/build\/site\b/m', $this->finalStage(), 'The image copies the help stage\'s site/ and its vendor/.');
        self::assertContains(
            'site/',
            $this->dockerignoreDirectives(),
            'site/ is not an active directive in .dockerignore, so the website enters the build context.',
        );
    }

    /**
     * The logo kit in `brand/` stays out of the build context, since no stage reads it.
     */
    public function testTheBuildContextLeavesOutTheBrandKit(): void
    {
        self::assertDoesNotMatchRegularExpression('/^COPY\s+brand\b/m', $this->dockerfile(), 'The Dockerfile copies the logo kit.');
        self::assertContains(
            'brand/',
            $this->dockerignoreDirectives(),
            'brand/ is not an active directive in .dockerignore, so the logo kit enters the build context.',
        );
    }

    /**
     * The help stage builds `help/` from the parts of `site/` `.dockerignore` lets in, and the
     * image takes `help/` alone from it.
     */
    public function testTheImageShipsTheHelpPagesFromItsOwnStage(): void
    {
        $dockerfile = $this->dockerfile();

        self::assertMatchesRegularExpression('/^FROM vendor AS help$/m', $dockerfile, 'The Dockerfile has no help stage.');
        self::assertMatchesRegularExpression('~^RUN composer install --working-dir=/build/site --no-dev --no-scripts\b~m', $dockerfile);
        self::assertStringContainsString('RUN php tools/build-help.php --out=/build/help --site=/build/site', $dockerfile);
        self::assertMatchesRegularExpression('/^COPY --from=help \/build\/help \.\/help$/m', $this->finalStage(), 'The image does not take help/ from the help stage.');

        $directives = $this->dockerignoreDirectives();
        foreach (['!site/src/', '!site/content/', '!site/data/', '!site/public/shots/', '!site/composer.json', '!site/composer.lock'] as $kept) {
            self::assertContains($kept, $directives, sprintf('.dockerignore keeps %s out of the help stage.', substr($kept, 1)));
        }
        self::assertGreaterThan(
            array_search('site/', $directives, true),
            array_search('!site/src/', $directives, true),
            'A re-include before site/ is undone by it.',
        );
    }

    /** The Dockerfile from its last `FROM`, which is the image itself. */
    private function finalStage(): string
    {
        $dockerfile = $this->dockerfile();
        $count = preg_match_all('/^FROM\s/m', $dockerfile, $matches, PREG_OFFSET_CAPTURE);
        self::assertGreaterThan(0, $count, 'The Dockerfile has no FROM.');

        return substr($dockerfile, $matches[0][$count - 1][1]);
    }

    /**
 * Every image the build pulls is named by digest, so a build is the same on any machine and day.
 *
 * A tag alone resolves to whatever the daemon has cached or the registry holds that day, so
 * two builds of one commit can carry different FrankenPHP and Mercure versions.
 */
    public function testEveryOutsideImageIsPinnedByDigest(): void
    {
        $references = self::outsideImageReferences($this->dockerfile());

        self::assertGreaterThanOrEqual(
            2,
            count($references),
            'The Dockerfile yielded fewer than two outside images. The Debian base and the '
            . 'composer image are both pulled, so the parser no longer sees them.',
        );
        foreach ($references as $line => $reference) {
            self::assertMatchesRegularExpression(
                self::DIGEST,
                $reference,
                sprintf(
                    'Dockerfile line %d pulls %s by tag alone, so each build machine takes whatever '
                    . 'it has cached. Name it as <image>:<tag>@sha256:<digest>. The Dockerfile header '
                    . 'says how to read a candidate\'s digest and build-info.',
                    $line,
                    $reference,
                ),
            );
        }
    }

    public function testTheDigestCheckSeesAnUnpinnedImage(): void
    {
        $planted = "ARG BASE=dunglas/frankenphp:php8.5\n"
            . "FROM \${BASE} AS base\n"
            . "FROM base AS vendor\n"
            . "COPY --from=composer/composer:2-bin /composer /usr/bin/composer\n"
            . "FROM base\n"
            . "COPY --from=vendor /build/vendor ./vendor\n";

        $references = self::outsideImageReferences($planted);

        self::assertSame([2 => 'dunglas/frankenphp:php8.5', 4 => 'composer/composer:2-bin'], $references);
        foreach ($references as $reference) {
            self::assertDoesNotMatchRegularExpression(self::DIGEST, $reference);
        }
    }

    public function testEachArchitectureLabelsTheBaseItWasBuiltFrom(): void
    {
        foreach (self::RUNTIME_BASES as $architecture => $argument) {
            self::assertMatchesRegularExpression(
                sprintf('/^FROM\s+\$\{%s\}\s+AS\s+runtime-%s\n(?:ARG [^\n]+\n)*LABEL\s+org\.opencontainers\.image\.base\.name="\$\{%s\}"$/m', $argument, $architecture, $argument),
                $this->dockerfile(),
                "The {$architecture} runtime stage no longer starts from {$argument} and labels it, so an archive cannot say which base it holds.",
            );
        }
        self::assertMatchesRegularExpression('/^FROM\s+runtime-\$\{TARGETARCH\}\s+AS\s+base$/m', $this->dockerfile());
        self::assertDoesNotMatchRegularExpression(
            '/^ARG\s+TARGETARCH\b/m',
            $this->dockerfile(),
            'A declared TARGETARCH reaches the stage name empty on Docker 26.1, and the build stops at "runtime-".',
        );
    }

    /**
     * Each architecture's image runs the trimmed runtime built for it, and no other FrankenPHP.
     *
     * It arrives through a named build context, because `.dockerignore` keeps
     * deploy/linux/dist out of the main one. `deploy/build.ps1` builds the amd64 runtime before
     * the image and checks either one against its pin.
     */
    public function testEachArchitectureRunsItsTrimmedRuntime(): void
    {
        foreach (self::RUNTIME_FILES as $architecture => $file) {
            self::assertMatchesRegularExpression(
                sprintf('#^FROM \$\{DEBIAN_IMAGE\} AS runtime-%s\n(?:[A-Z]+ [^\n]+\n)*COPY --from=runtime --chmod=0755 %s /usr/local/bin/frankenphp$#m', $architecture, $file),
                $this->dockerfile(),
                "The {$architecture} stage no longer copies {$file}.",
            );
        }
        self::assertDoesNotMatchRegularExpression('/install-php-extensions|dunglas\/frankenphp/', $this->dockerfile(), 'An image builds on the official FrankenPHP image again.');
        $build = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/build.ps1');
        self::assertStringContainsString('--build-context runtime=deploy/linux/dist', $build);
        self::assertStringContainsString("'\$checker' php-cli deploy/check-frankenphp-pin.php --platform=\$platformKey '--binary=\$runtime'", $build, 'deploy/build.ps1 no longer checks the image\'s runtime against its pin.');
        self::assertStringContainsString(
            'RUN frankenphp php-cli deploy/check-runtime-extensions.php --with-suggested=all',
            $this->dockerfile(),
            'The image checks fewer extensions than the trimmed runtime carries.',
        );
    }

    /**
 * The images a Dockerfile pulls, keyed by line number, with ARG defaults substituted.
 *
 * `FROM` and `COPY --from=` both pull. A name an earlier `AS` declared, or a stage index, is
 * a stage of this build rather than an image, and is left out.
 *
 * @return array<int, string>
 */
    private static function outsideImageReferences(string $dockerfile): array
    {
        $arguments = [];
        $stages = [];
        $references = [];

        foreach (explode("\n", $dockerfile) as $index => $line) {
            $line = trim($line);
            if (preg_match('/^ARG\s+(\w+)=(\S+)$/', $line, $match) === 1) {
                $arguments[$match[1]] = $match[2];
                continue;
            }

            $reference = null;
            if (preg_match('/^FROM\s+(\S+)(?:\s+AS\s+(\S+))?$/i', $line, $match) === 1) {
                $reference = $match[1];
                if (($match[2] ?? '') !== '') {
                    $stages[] = $match[2];
                }
            } elseif (preg_match('/^COPY\s+--from=(\S+)/', $line, $match) === 1) {
                $reference = $match[1];
            }
            if ($reference === null) {
                continue;
            }

            // TARGETARCH has no default, and a stage named for it is a stage on every architecture.
            $resolved = array_map(
                static fn(string $architecture): string => (string) preg_replace_callback(
                    '/\$\{(\w+)\}|\$(\w+)/',
                    static fn(array $name): string => $arguments[$name[1] !== '' ? $name[1] : ($name[2] ?? '')]
                        ?? ($name[1] === 'TARGETARCH' || ($name[2] ?? '') === 'TARGETARCH' ? $architecture : ''),
                    $reference,
                ),
                array_keys(self::RUNTIME_BASES),
            );
            $reference = $resolved[0];
            if (array_diff($resolved, $stages) === [] || ctype_digit($reference) || in_array($reference, self::BUILD_CONTEXTS, true)) {
                continue;
            }
            $references[$index + 1] = $reference;
        }

        return $references;
    }

    /**
     * The artifact-hygiene row of `deploy/linux/verify-install.sh` passes a built image only
     * when its `/app/deploy` holds exactly what this test's SHIPS list names. The harness keeps
     * its own copy of the list in a `grep -Ev` pattern, and on 2026-12-03 that copy left out
     * `notify-status.php`, so T2 failed every image the Dockerfile built correctly.
     */
    public function testTheHarnessExpectsExactlyTheDeployEntriesTheImageShips(): void
    {
        $harness = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/verify-install.sh');
        $matched = preg_match('~ls -A /app/deploy\'[^\n]*\n\s*\| grep -Ev \'\^\(([^)]*)\)\$\'~', $harness, $match);
        self::assertSame(
            1,
            $matched,
            'verify-install.sh T2 no longer filters `ls -A /app/deploy` through one grep -Ev pattern, '
            . 'so this test cannot read which deploy/ entries the harness expects in the image.',
        );

        $expected = array_map(static fn (string $name): string => str_replace('\\.', '.', $name), explode('|', $match[1]));
        sort($expected);
        $ships = self::SHIPS;
        sort($ships);

        self::assertSame(
            $ships,
            $expected,
            'verify-install.sh T2 expects a different set of deploy/ entries in the image from the '
            . 'set the Dockerfile keeps, so the row fails a correct image or passes a wrong one. '
            . 'Make the grep -Ev pattern in T2 name exactly this test\'s SHIPS list.',
        );
    }

    /**
 * The active directives of `.dockerignore`, with comments and blank lines removed.
 *
 * A substring search over the raw file passed with a directive deleted, because the
 * comment explaining the directive also contains the path.
 *
 * @return list<string>
 */
    private function dockerignoreDirectives(): array
    {
        $path = dirname(__DIR__, 3) . '/.dockerignore';
        self::assertFileExists($path, '.dockerignore has gone; the build context is now the whole tree.');

        $directives = [];
        foreach (explode("\n", (string) file_get_contents($path)) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $directives[] = $line;
        }
        self::assertNotEmpty($directives, '.dockerignore has no directives at all; nothing is excluded.');

        return $directives;
    }
}
