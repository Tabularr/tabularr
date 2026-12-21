<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\AppDataRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The container's PUID/PGID remap: four decisions that are invisible in the files that
 * carry them, and one of which is destructive.
 *
 * The image adopts the linuxserver.io convention. `PUID`/`PGID` name the uid/gid the app
 * should run as, both defaulting to the ids the image was built with. That requires the
 * container to START as root, which is why the image no longer declares a `USER`, and it
 * is the whole reason this file exists: every property below is one somebody could remove
 * while the container still starts, serves, and passes every other row in the harness.
 *
 * What is gated, and what each failure looks like in the field.
 *
 * - No `USER` in the image. Put one back and the entrypoint starts as uid 1000, has no
 * privilege to remap anything, and PUID silently becomes a no-op. A container that
 * reports itself healthy and ignores the one field the operator filled in.
 * - The prologue drops, and re-execs. Everything after the first twenty lines of the
 * entrypoint must be unprivileged. Lose the drop and the app runs as root forever, which
 * is the trade this feature was explicitly not allowed to make, as docs/PACKAGING.md "The
 * container image" says, and nothing about a working container says so.
 * - PUID 0 is refused. The same thing, wearing a configuration's clothes.
 * - The ownership fix cannot reach a library. The remap chowns the data
 * root. Operators bind-mount media INSIDE it (`/data/media`, because a NAS form with one
 * volume field invites it), so the walk prunes every mount point under the data root by
 * path, and uses `chown -h` so a symlink in the data root is re-owned rather than
 * followed out of it. A plain `chown -R` reads as obviously correct and rewrites the
 * ownership of an entire library. Not recoverable from any backup a home user keeps,
 * which is why it is asserted from outside the file, here.
 *
 * `-xdev` alone was the first answer, and it was wrong. Two bind mounts sourced
 * from the same host filesystem report the same `st_dev` inside the container, so there
 * is no device boundary to stop at. `verify-install.sh` T25 caught it on its first run
 * (2026-09-01): the media came back owned by the app. -xdev stays, as the second net for
 * a mount that does cross a device.
 *
 * Asserted against source rather than a built image, for the reason {@see DockerPayloadTest}
 * gives: building one needs a daemon, and a gate that skips itself when a tool is absent is
 * a gate that reports clean while checking nothing. The behavior itself is measured on a
 * real Docker host by `deploy/linux/verify-install.sh` rows T22–T28, whose presence is the
 * last assertion here.
 */
final class ContainerUidRemapTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The lines of a shell or Dockerfile that are not comments.
 *
 * Every one of these files explains its own decision in prose that quotes the token
 * being asserted. The Dockerfile's `USER` paragraph says the word USER a dozen times.
 * So a raw search finds the commentary and is satisfied by a file whose actual
 * instruction says the opposite. That is the trap {@see ContainerShapeConsistencyTest}
 * documents and {@see DockerPayloadTest} hit for real.
 *
 * @return list<string>
 */
    private function instructions(string $relative): array
    {
        $lines = [];

        foreach (explode("\n", $this->read($relative)) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $lines[] = $line;
        }

        self::assertNotEmpty($lines, "{$relative} yielded no instructions at all; this gate is blind.");

        return $lines;
    }

    /**
 * The line whose absence is the feature.
 *
 * `USER tabularr` was in this image from the day it was written, and removing it
 * reads like a security regression until you know what it buys. Which is why the
 * Dockerfile spends a paragraph on it and why this test says the same thing from
 * outside. Docker applies `USER` to the ENTRYPOINT, so an image that declares one can
 * never adopt an operator's uid: it has already dropped before its first line runs.
 */
    public function testTheImageDeclaresNoUserSoTheEntrypointCanStillRemap(): void
    {
        foreach ($this->instructions('deploy/docker/Dockerfile') as $line) {
            self::assertDoesNotMatchRegularExpression(
                '/^USER\s/',
                $line,
                'deploy/docker/Dockerfile declares a USER again. Docker applies it to the '
                . 'ENTRYPOINT, so the entrypoint would start as that user with no privilege '
                . 'to adopt PUID/PGID — and the remap becomes a silent no-op on every NAS '
                . 'whose template filled those fields in. The app is still never root: '
                . 'entrypoint.sh drops before it runs anything. Line: ' . $line,
            );
        }
    }

    /**
 * The privileged window has to END, and it has to end in this file.
 *
 * The entrypoint re-execs ITSELF as the unprivileged user rather than dropping at the
 * final `exec` of the supervisor. That is what keeps the promise auditable: the park
 * logic, the marker files, provision, the render and the supervisor are all the same
 * unprivileged code they were before the prologue existed, and there is exactly one
 * line in the file that stops being root.
 */
    public function testTheEntrypointDropsPrivilegesAndReExecsItself(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');

        self::assertMatchesRegularExpression(
            '/exec setpriv --reuid "\$puid" --regid "\$pgid".*-- "\$0" "\$@"/s',
            $entrypoint,
            'deploy/docker/entrypoint.sh no longer drops privileges by re-execing itself '
            . 'through setpriv. Whatever replaced it, the app must not inherit root: this '
            . 'image starts as root only to adopt PUID/PGID.',
        );

        self::assertStringContainsString(
            '--clear-groups',
            $entrypoint,
            'The drop no longer clears supplementary groups, so the app keeps root\'s gid 0 '
            . 'in its group set — an unprivileged uid with a privileged group is not the '
            . 'non-root service account this promises.',
        );

        self::assertStringContainsString(
            'APP_ENTRYPOINT_DROPPED',
            $entrypoint,
            'The re-executed entrypoint has no way to tell "I already dropped" from "I was '
            . 'never privileged". Without that flag a setpriv that silently failed would '
            . 'loop, or worse, run the app as root and say nothing.',
        );
    }

    /**
 * Root, asked for politely, is still root.
 *
 * `PUID=0` is the one input that turns the entire prologue into theater: it would adopt
 * root's ids, chown nothing meaningfully, "drop" to root and run the app there. With
 * every log line this file prints reading exactly as it does on a healthy start.
 */
    public function testTheEntrypointRefusesRootIds(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');

        self::assertMatchesRegularExpression(
            '/if \[ "\$value" -eq 0 \]; then\s+fatal/',
            $entrypoint,
            'deploy/docker/entrypoint.sh no longer refuses a PUID/PGID of 0. The app would '
            . 'then run as root while every startup line still reads as a normal boot.',
        );

        self::assertStringContainsString(
            'Tabularr does not run as root. Set PUID and PGID to the account that owns your',
            $entrypoint,
            'The refusal no longer says why, in a message an operator reads in `docker logs` '
            . 'with no other source of explanation.',
        );
    }

    /**
 * The destructive one.
 *
 * Four properties, each of which alone is enough to turn "the container fixed its data
 * root" into "the container rewrote the ownership of your library":
 *
 * - the walk is bounded to the data root, which is the only path any chown here names
 * (directly, or through the listing the guarded walk produced);
 * - the MOUNT TABLE is read and every mount under the data root pruned by path, so a
 * library bind-mounted at `/data/media` is skipped whole. `-xdev` is NOT this
 * guard. Two bind mounts from one host filesystem share a device inside the
 * container, which is how the first version walked into one (T25, 2026-09-01). And
 * it is kept only as a second net for the mounts that do cross a device;
 * - `chown -h`, because chown without it FOLLOWS a symlink and rewrites the ownership
 * of the target. The ordinary way a recursive chown escapes its own subtree;
 * - no `chown -R` anywhere, which is the spelling that has none of the above.
 *
 * The fifth guard. The allowlist that covers a library kept as a plain SUBDIRECTORY of
 * the data root, where there is no mount for any mount table to report. Is asserted
 * separately in {@see testTheKnownChildrenListCoversEveryDirectoryTheAppCreates()}.
 *
 * verify-install.sh T25 measures the outcome on a real host. This asserts the mechanism,
 * because the outcome is only measurable where a daemon exists and the mistake is only
 * visible where it has already happened.
 */
    public function testTheOwnershipFixCannotEscapeTheDataRoot(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        $invocations = [];

        foreach ($this->instructions('deploy/docker/entrypoint.sh') as $line) {
            // The refusal messages TELL the operator to run `chown -R` on the host, so a
            // search for the string finds the advice as readily as the command. Anything
            // that is a message. A `fatal`/`log`/`echo` call, or one of its continuation
            // lines, which begin with the quote. Is not an invocation.
            $firstToken = strtok($line, ' ') ?: '';
            if (in_array($firstToken, ['fatal', 'log', 'echo', 'printf'], true)) {
                continue;
            }
            if (str_starts_with($line, '"') || !str_contains($line, 'chown')) {
                continue;
            }

            $invocations[] = $line;
        }

        self::assertNotEmpty(
            $invocations,
            'deploy/docker/entrypoint.sh no longer chowns anything, so either the ownership '
            . 'fix is gone — a PUID container can then never write its own data root — or '
            . 'this gate can no longer see it.',
        );

        foreach ($invocations as $line) {
            self::assertDoesNotMatchRegularExpression(
                '/chown\s+(-\w+\s+)*-R/',
                $line,
                'deploy/docker/entrypoint.sh runs a recursive chown: ' . $line . "\n"
                . 'A `chown -R` over the data root descends into anything mounted inside it '
                . 'and follows symlinks out of it. Operators bind-mount media at /data/media. '
                . 'Use the mount-pruned walk that is already here.',
            );

            self::assertMatchesRegularExpression(
                '/chown\s+(-\w+\s+)*-h\s/',
                $line,
                'A chown in deploy/docker/entrypoint.sh does not pass -h: ' . $line . "\n"
                . 'Without it chown follows a symlink and re-owns whatever it points at, '
                . 'which is how a bounded walk reaches outside its own directory.',
            );

            // Either it names the data root itself, or its arguments come from the listing
            // the mount-pruned walk produced. There is no third source of paths.
            self::assertTrue(
                str_contains($line, 'TABULARR_DATA_DIR')
                || str_contains($line, 'data_prefix')
                || str_contains($line, 'listing'),
                'A chown in deploy/docker/entrypoint.sh takes its path from somewhere other '
                . 'than the data root or the guarded listing: ' . $line . "\n"
                . 'The data root is the only thing this container may take ownership of; '
                . 'media mounts belong to the operator.',
            );
        }

        self::assertStringContainsString(
            '</proc/self/mounts',
            $entrypoint,
            'The ownership walk no longer reads the mount table, so it cannot prune a media '
            . 'library bind-mounted inside the data root. -xdev does NOT cover this: two '
            . 'bind mounts from one host filesystem share a device inside the container, '
            . 'which is how T25 caught the walk descending into /data/media.',
        );
        self::assertStringContainsString(
            '-prune -o',
            $entrypoint,
            'The mount points read from /proc/self/mounts are no longer pruned out of the '
            . 'walk, so reading them achieves nothing.',
        );
        self::assertStringContainsString(
            '-xdev "("',
            $entrypoint,
            'The walk is no longer -xdev-bounded. That is the second net under the mount '
            . 'pruning, for a media mount that does cross a device.',
        );

        // The NORMALIZED prefix, everywhere a path is built or matched. find prints every
        // path from the start it was given, so a data root spelled "/data/" would enumerate
        // "/data//media" while the -path terms beside it say "/data/media". And a prune
        // that matches nothing is a walk with no guard at all.
        self::assertStringContainsString(
            'for entry in "$data_prefix"/*',
            $entrypoint,
            'The children are no longer enumerated from the normalized data root. A trailing '
            . 'slash on TABULARR_DATA_DIR then puts a second separator into every path find prints, '
            . 'and the mount-point patterns beside them match none of it.',
        );
        // The mount scan lives in mounts_under(), which both the walk and the
        // unknown-directory count read. So the two cannot disagree about what is mounted,
        // which they did when the count used -xdev alone.
        self::assertMatchesRegularExpression(
            '/mounts_under\(\) \{.*decode_mount "\$mountpoint"\s*\n\s*case "\$decoded" in\s*\n\s*"\$1"\/\*\)/s',
            $entrypoint,
            'mounts_under() no longer matches decoded mount points against its argument, so '
            . 'the prune list is built from a comparison that a mount point with a space in '
            . 'it — or a data root spelled with a trailing slash — silently breaks.',
        );
        // Three readers, and each answers a different failure: the log line that names what
        // was skipped, the unknown-directory count, and the walk itself.

        // The COUNT is the one that was missing. It used -xdev alone, so a small
        // unrecognized directory holding a same-device mount counted the mount's contents as
        // its own and was skipped with a log line calling a two-entry directory a library.
        self::assertGreaterThanOrEqual(
            3,
            preg_match_all('/mounts_under "\$data_prefix"/', $entrypoint),
            'The mount table is read fewer than three times in deploy/docker/entrypoint.sh. '
            . 'The log line, the unknown-directory count and the ownership walk each need it, '
            . 'and any two of them disagreeing about what is mounted is a bug that presents '
            . 'as the third one being wrong.',
        );
    }

    /**
 * The hazard that is not in entrypoint.sh at all.
 *
 * `usermod -u` chowns the tree at the user's passwd home. Recursively, following
 * mounts, with none of the guards the entrypoint's own walk has. The image gives the app
 * account a home of `/nonexistent` and points `HOME` at the data root through the
 * environment instead, so shadow has nothing to walk. Set the passwd home back to /data
 * and a PUID remap on a container with media at /data/media rewrites that library from
 * inside usermod, where no amount of care in the entrypoint can stop it.
 *
 * Both halves are asserted: a passwd home that is not the data root, AND the HOME
 * variable that is, because dropping the second to "fix" the first would send Caddy's
 * state and everything else into a layer that is discarded on every recreate.
 */
    public function testTheAppAccountsPasswdHomeIsNotTheDataRoot(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        self::assertMatchesRegularExpression(
            '/useradd[^\n]*--home-dir\s+\/nonexistent/',
            $dockerfile,
            'deploy/docker/Dockerfile gives the app account a real home directory again. If '
            . 'that home is the data root, `usermod -u` during a PUID remap chowns the whole '
            . 'tree beneath it — including a library bind-mounted inside — before '
            . 'entrypoint.sh gets a say.',
        );

        self::assertMatchesRegularExpression(
            '/^\s*HOME=\/data/m',
            $dockerfile,
            'The image no longer points HOME at the data root. Caddy\'s certificate cache and '
            . 'autosave would then land in the container layer and be discarded on every '
            . 'recreate.',
        );
    }

    /**
 * The three programs the prologue is built on, proven at BUILD time.
 *
 * None of them is a declared dependency of anything: `usermod`/`groupmod` come with
 * shadow and `setpriv` with util-linux, both of which are simply present in a Debian
 * base image. A base-image change that dropped one would not fail here. It would fail
 * at `docker run`, in the block that drops privileges, on somebody else's NAS.
 */
    public function testTheImageProvesItsPrivilegeToolingAtBuildTime(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        foreach (['setpriv', 'usermod', 'groupmod'] as $tool) {
            self::assertMatchesRegularExpression(
                '/for tool in [^\n]*' . $tool . '/',
                $dockerfile,
                sprintf(
                    'The Dockerfile no longer proves %s exists in the image. Its absence '
                    . 'would surface as a container that cannot drop privileges, at a '
                    . 'customer\'s first start, pointing nowhere near the build.',
                    $tool,
                ),
            );
        }
    }

    /**
 * The drop empties the capability bounding set, and the image has to be built for it.
 *
 * `--bounding-set=-all` is the difference between "this process may not gain privilege"
 * (a policy, which `--no-new-privs` already asserts) and "these capabilities do not exist
 * here" (a property of the process, inherited by every child). It is also the one flag
 * that cannot be added on its own: execve() refuses a file whose permitted capabilities
 * are not a subset of the caller's bounding set, and the base image ships `frankenphp`
 * with `cap_net_bind_service=ep`.
 *
 * Measured rather than reasoned: adding the flag without stripping the capability failed
 * 14 of 28 harness rows at once, every one of them reporting
 * `/usr/local/bin/frankenphp: Operation not permitted`. So the two belong together, and
 * this asserts they stayed together. A Dockerfile that stops stripping leaves a flag
 * behind that breaks every start.
 */
    public function testTheDropEmptiesTheBoundingSetAndTheImageIsBuiltForIt(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        // Counted over instructions, not the whole file: the paragraph above those two lines
        // explains the flag and would otherwise count as a third use of it.
        // The flag sits on the continuation line rather than beside `setpriv`, so this counts
        // the flag itself. Over instructions only, since the paragraph above those two lines
        // explains it and would otherwise read as a third use.
        $drops = 0;
        foreach ($this->instructions('deploy/docker/entrypoint.sh') as $line) {
            if (str_contains($line, '--bounding-set=-all')) {
                $drops++;
            }
        }

        self::assertSame(
            2,
            $drops,
            'Both privilege drops in deploy/docker/entrypoint.sh (with supplementary groups '
            . 'and without) must empty the capability bounding set, or one container in two '
            . 'keeps capabilities the other does not.',
        );

        self::assertStringContainsString(
            'setcap -r /usr/local/bin/frankenphp',
            $dockerfile,
            'The image no longer strips cap_net_bind_service from frankenphp. With an empty '
            . 'bounding set, execve() of a file carrying permitted capabilities fails with '
            . 'EPERM — so every container start dies at "provisioning", with a message that '
            . 'names neither capabilities nor this line.',
        );

        self::assertStringContainsString(
            'getcap -r /usr /bin /sbin /app',
            $dockerfile,
            'Nothing checks the image for file capabilities any more. A base-image bump that '
            . 'reintroduces one takes down every container start, everywhere, and the build '
            . 'that produced it reports success.',
        );

        self::assertStringContainsString(
            '--bounding-set=-all',
            $dockerfile,
            'The HEALTHCHECK drop no longer empties the bounding set, so the one thing in the '
            . 'container still running capability-capable is the health check.',
        );
    }

    /**
 * The healthcheck must not write, even though it no longer runs as root.
 *
 * Docker runs HEALTHCHECK as the IMAGE's user rather than as whatever the entrypoint
 * became, and the image has no USER. So the Dockerfile's CMD drops to the app account
 * through `setpriv` first ({@see testTheHealthcheckDropsPrivilegesToo()}). This is the
 * belt behind that brace: the drop fixes the OWNERSHIP of anything this file creates, and
 * creating things is still the wrong behavior for a check that runs every 30 seconds for
 * the life of the deployment. Were the drop ever lost, a file written here is root-owned
 * inside a data root owned by the app. A fault that surfaces days later, somewhere that
 * names neither root nor this file.
 *
 * @return list<array{string}>
 */
    public static function writingFunctionProvider(): array
    {
        return [
            ['file_put_contents'],
            ['fwrite('],
            ['fopen('],
            ['mkdir('],
            ['touch('],
            ['unlink('],
            ['rename('],
            ['error_log('],
        ];
    }

    #[DataProvider('writingFunctionProvider')]
    public function testTheHealthcheckNeverWrites(string $call): void
    {
        $healthcheck = $this->read('deploy/docker/healthcheck.php');

        // Comments are stripped first: the file explains this rule in prose that names the
        // very calls it must not make, and a raw search would find its own warning.
        $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $healthcheck);

        // fwrite(STDERR, …) is the failure message Docker keeps and shows, and
        // fwrite($connection, …) is the request sent on the check's own socket. Output, not a
        // file. So they are the two exceptions, spelled out rather than pattern-matched.
        $code = str_replace(['fwrite(STDERR,', 'fwrite($connection,'], '', $code);

        self::assertStringNotContainsString(
            $call,
            $code,
            sprintf(
                'deploy/docker/healthcheck.php calls %s. It runs every 30 seconds for the '
                . 'life of the deployment — as the app account today, and as ROOT the moment '
                . 'the HEALTHCHECK\'s setpriv drop is lost. A health check writes nothing.',
                $call,
            ),
        );
    }

    /**
 * The reference deployment has to document the field, or nobody sets it.
 *
 * A NAS operator copies this file into their platform's compose box. PUID/PGID that
 * exist only in an entrypoint are a feature nobody finds. Which is exactly how the
 * measured TrueNAS install ended up chown'ing a media tree by hand instead.
 */
    public function testTheComposeReferenceDocumentsBothVariables(): void
    {
        $compose = $this->read('deploy/docker/compose.yaml');

        self::assertStringContainsString('PUID', $compose);
        self::assertStringContainsString('PGID', $compose);
        self::assertStringContainsString(
            'user:',
            $compose,
            'The compose reference no longer mentions `user:`. Both answers to "which uid" '
            . 'have to be in one place, because setting both is the mistake, and the file '
            . 'that shows one without the other is what causes it.',
        );
    }

    /**
 * The harness has to actually run the scenarios, or every decision above is a comment.
 *
 * @return array<string, array{string, string}> row marker, why it exists
 */
    public static function harnessRowProvider(): array
    {
        return [
            'T22 the default that must not move' => [
                'if row T22; then',
                'nothing would prove that a container setting no PUID/PGID is still the '
                . 'container that shipped before the remap existed',
            ],
            'T23 the remap and the sidecar write' => [
                'if row T23; then',
                'nothing would prove the app can write beside media owned by a host account '
                . '— the NAS failure this feature exists to fix',
            ],
            'T24 the loud mismatch' => [
                'if row T24; then',
                'nothing would prove that ids which do not match the media fail visibly '
                . 'rather than silently doing nothing',
            ],
            'T25 the nested media mount' => [
                'if row T25; then',
                'nothing would prove that the ownership fix cannot reach a library '
                . 'bind-mounted inside the data root',
            ],
            'T26 the Unraid pair' => [
                'if row T26; then',
                'PUID=99/PGID=100 is the commonest configuration in the wild and the only '
                . 'one that remaps onto a gid the base image already names (100 is `users` '
                . 'on Debian), so nothing else would catch a groupmod that refused it',
            ],
            'T27 the root refusal' => [
                'if row T27; then',
                'the refusal that keeps the privileged prologue honest would never be run, '
                . 'and a branch nobody executes is a branch nobody has tested',
            ],
            'T28 the ignored ids' => [
                'if row T28; then',
                'a container given both `--user` and PUID would be free to pick one in '
                . 'silence, leaving the app as an id the operator asked it not to use',
            ],
        ];
    }

    #[DataProvider('harnessRowProvider')]
    public function testTheContainerHarnessCarriesTheRemapRows(string $marker, string $why): void
    {
        self::assertStringContainsString(
            $marker,
            $this->read('deploy/linux/verify-install.sh'),
            sprintf('deploy/linux/verify-install.sh has lost `%s` — %s.', $marker, $why),
        );
    }

    /**
 * `docker exec` lands as root now, and the harness is the first thing that has to know.
 *
     * It must not inherit the image's uid 1000. With no USER, an exec that writes
     * into /data, re-running provision for the idempotency row, writing a
     * power-intent file, leaves root-owned files in a data root owned by somebody
     * else, and the row that fails afterwards is not the row that caused it.
 */
    public function testTheHarnessWritesIntoTheDataRootAsTheAppUser(): void
    {
        $harness = $this->read('deploy/linux/verify-install.sh');

        self::assertStringContainsString(
            'exec_as_app',
            $harness,
            'deploy/linux/verify-install.sh no longer has exec_as_app(). Every exec that '
            . 'writes into /data now runs as root, and the files it leaves behind outlive '
            . 'the row that made them.',
        );

        self::assertStringNotContainsString(
            'exec "$CONTAINER" /usr/local/bin/frankenphp php-cli /app/bin/provision.php',
            $harness,
            'The idempotency row re-runs provision through a plain exec, which is root. '
            . 'Provision writes config.json — as root, into a data root the app owns.',
        );
    }

    /**
 * The guard that covers a library which is NOT a mount.
 *
 * The mount-table prune answers `-v /srv/media:/data/media`. It cannot answer a library
 * the operator simply keeps at `/data/media` inside one bind-mounted directory, because
 * there is no mount there for any mount table to report. And the 50,000-entry cap does
 * not answer it either: 50,000 files is an ordinary library, not an outlier.
 *
 * What answers it is the allowlist. The walk descends only into the data root's children
 * that this application creates, and an unrecognized directory is counted first and left
 * alone once it is large. That makes the list load-bearing in a way no reader of
 * `entrypoint.sh` can check: the shell has no idea what the PHP creates.
 *
 * So this reads the PHP. The folders `AppDataRoot::NAMES` lists at the top of the data root,
 * every `resolve() . '/…'` in the application, `DirectoryValidator::DATA_SUBDIRS`, and the XDG directories the Dockerfile
 * points at `/data`. And fails when one of them is missing from the shell list. A data
 * root directory that never reached it is not a catastrophe like the inverse, but it is
 * a quiet one: the directory stays root-owned on every PUID container, and the app fails
 * on it later somewhere that names neither this list nor the directory.
 */
    public function testTheKnownChildrenListCoversEveryDirectoryTheAppCreates(): void
    {
        $declared = $this->knownChildrenFromEntrypoint();
        $derived = $this->dataRootChildrenFromSource();

        self::assertNotEmpty(
            $derived,
            'No data root children could be derived from the PHP sources, so this gate is '
            . 'checking nothing. Either AppDataRoot/DirectoryValidator moved, or the way '
            . 'they build those paths changed.',
        );

        // The two the first version of this gate could not see, named so that a narrowed
        // derivation fails here rather than going quietly blind. A subset check passes
        // just as happily when the subset is empty.

        // cache is named only by DirectorySizeMeter::targets(); ArtworkCacheStore builds
        // it as `$baseDir . '/cache/artwork'`, which no resolve() pattern matches.
        // It is also the one that hurts: a file per title, so on a real install it
        // is past the unknown-child cap, and leaving it out means the app loses
        // write access to its own artwork cache after a remap.
        // tools is built with DIRECTORY_SEPARATOR rather than '/'.
        foreach (['cache', 'tools'] as $hardToSee) {
            self::assertArrayHasKey(
                $hardToSee,
                $derived,
                sprintf(
                    "This gate can no longer see '%s' in the application sources. It is a real "
                    . 'data root directory, so the gate now passes without checking it — which '
                    . 'is exactly the state the second review found.',
                    $hardToSee,
                ),
            );
        }

        foreach ($derived as $child => $where) {
            self::assertContains(
                $child,
                $declared,
                sprintf(
                    "The app creates '%s' in its data root (%s) and deploy/docker/entrypoint.sh's "
                    . "KNOWN_DATA_ROOT_CHILDREN does not list it.\n"
                    . 'A PUID container would then treat it as an unrecognized directory: taken '
                    . 'over only while it is small, and once it is not, left root-owned with a '
                    . 'log line about a library. Add it to that list.',
                    $child,
                    $where,
                ),
            );
        }
    }

    /**
 * The list is only a guard if the walk actually consults it.
 */
    public function testTheEntrypointWalksOnlyTheChildrenItRecognizes(): void
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');

        self::assertMatchesRegularExpression(
            '/case " \$KNOWN_DATA_ROOT_CHILDREN " in/',
            $entrypoint,
            'deploy/docker/entrypoint.sh declares KNOWN_DATA_ROOT_CHILDREN and no longer '
            . 'matches anything against it, so every top-level directory is treated alike '
            . 'and the allowlist protects nothing.',
        );

        self::assertStringContainsString(
            'UNKNOWN_CHILD_CAP',
            $entrypoint,
            'The cap on an unrecognized top-level directory is gone. That cap is the only '
            . 'thing standing between the ownership fix and a library kept as a plain '
            . 'folder inside the data root.',
        );
    }

    /**
 * The healthcheck must not run as root.
 *
 * Docker runs HEALTHCHECK as the IMAGE's user, and this image has no `USER`. So without
 * a drop it runs as root every 30 seconds for the life of the deployment. It is
 * read-only today ({@see testTheHealthcheckNeverWrites()}), but "it happens not to
 * write" is a property of one file that anybody may edit, whereas dropping removes the
 * class.
 *
 * `id -u tabularr` rather than `$PUID`: the entrypoint's `usermod` has already
 * rewritten /etc/passwd inside the container, so the passwd entry is the live answer
 * even when PUID was absent, invalid, or ignored.
 */
    public function testTheHealthcheckDropsPrivilegesToo(): void
    {
        $dockerfile = $this->read('deploy/docker/Dockerfile');

        self::assertMatchesRegularExpression(
            '/HEALTHCHECK[^\n]*\n(?:[^\n]*\n){0,10}?[^\n]*setpriv/',
            $dockerfile,
            'The HEALTHCHECK no longer drops privileges. As the image declares no USER, it '
            . 'then runs as root every 30 seconds forever — and anything it ever creates is '
            . 'a root-owned file inside a data root owned by the app.',
        );

        self::assertStringContainsString(
            'id -u tabularr',
            $dockerfile,
            'The healthcheck resolves the app\'s uid some other way. It has to read the '
            . 'passwd entry, which the entrypoint\'s usermod has already updated: $PUID may '
            . 'be unset, may have been ignored (--user), and is not what the app is running '
            . 'as in either case.',
        );
    }

    /**
 * KNOWN_DATA_ROOT_CHILDREN, as the entrypoint declares it.
 *
 * @return list<string>
 */
    private function knownChildrenFromEntrypoint(): array
    {
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');

        // `if` rather than an assertion on the return value: self::fail() never returns, so
        // the match array below is narrowed to the shape that has group 1 in it. An
        // assertSame() would leave PHPStan reading `$matches[1]` on a possibly-empty array,
        // which is a fair complaint about a gate that would then die with a notice instead
        // of the sentence it means to print.
        if (preg_match("/^KNOWN_DATA_ROOT_CHILDREN='([^']*)'/m", $entrypoint, $matches) !== 1) {
            self::fail(
                'deploy/docker/entrypoint.sh no longer declares KNOWN_DATA_ROOT_CHILDREN as a '
                . 'single-quoted list, so this gate cannot read what the walk is allowed to enter.',
            );
        }

        $children = preg_split('/\s+/', trim($matches[1]), -1, PREG_SPLIT_NO_EMPTY);

        return $children === false ? [] : $children;
    }

    /**
 * Every top-level name this application puts in its own data root, and where from.
 *
 * @return array<string, string> child name => the source that creates it
 */
    private function dataRootChildrenFromSource(): array
    {
        $root = dirname(__DIR__, 3);
        $children = [];

        // 0. The list of every name the app writes in its data root, which each writer
        // takes its name from, so it names `cache` and `tools` however their paths are built.
        foreach (array_keys(AppDataRoot::NAMES['root']['folders']) as $name) {
            $children[$name] = 'src/Config/AppDataRoot.php (NAMES)';
        }

        // 1. Anything built from the data root by name, in EITHER spelling:
        // `resolve() . '/name'` and `resolve() . DIRECTORY_SEPARATOR . 'name'`.

        // The second spelling is not a stylistic variant to be tolerant about. It is
        // how ManagedToolPaths::root() builds `tools/`, and matching only the first is
        // why `tools` was missing from the shell list while this gate was green.
        foreach ($this->applicationSources($root) as $file) {
            $source = (string) file_get_contents($file);
            $pattern = "/resolve\(\)\s*\.\s*(?:'\/([A-Za-z0-9._-]+)'"
                . "|DIRECTORY_SEPARATOR\s*\.\s*'([A-Za-z0-9._-]+)')/";

            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $name = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                    if ($name !== '') {
                        $children[$name] = substr($file, strlen($root) + 1);
                    }
                }
            }

            // The same directories from the other end: Config resolves the configurable
            // ones by name when the operator has not overridden them.
            if (preg_match_all("/resolveDataSubDir\('([A-Za-z0-9._-]+)'\)/", $source, $matches) > 0) {
                foreach ($matches[1] as $name) {
                    $children[$name] = substr($file, strlen($root) + 1) . ' (resolveDataSubDir)';
                }
            }
        }

        // 2. The subdirectories the boot preflight creates, which is where most of them
        // actually come from. They exist before any accessor is ever called.
        $validator = 'src/Config/Loading/DirectoryValidator.php';
        if (preg_match('/DATA_SUBDIRS\s*=\s*\[([^\]]*)\]/', $this->read($validator), $matches) === 1) {
            if (preg_match_all("/'([A-Za-z0-9._-]+)'/", $matches[1], $subdirs) > 0) {
                foreach ($subdirs[1] as $name) {
                    $children[$name] = $validator . ' (DATA_SUBDIRS)';
                }
            }
        }

        // 3. The app's own inventory of its data root. DirectorySizeMeter exists to answer
        // "where is my disk going", so its keys are the closest thing this application has
        // to a list of what it keeps there. And it is the only source that names `cache`,
        // which is built as `$root . DIRECTORY_SEPARATOR . 'cache'` inside that method and
        // as `$baseDir . '/cache/artwork'` in ArtworkCacheStore, neither of which the
        // resolve() patterns above can see.
        foreach ($this->directorySizeMeterKeys() as $name => $where) {
            $children[$name] = $where;
        }

        // 4. The XDG directories the image points into the data root for Caddy's state.
        // `/data/.local/share` contributes `.local`: the walk enters top-level children.
        if (preg_match_all('/XDG_[A-Z_]+=\/data\/([A-Za-z0-9._-]+)/', $this->read('deploy/docker/Dockerfile'), $matches) > 0) {
            foreach ($matches[1] as $name) {
                $children[$name] = 'deploy/docker/Dockerfile (XDG)';
            }
        }

        ksort($children);

        return $children;
    }

    /**
 * `DirectorySizeMeter::targets()`'s keys, minus the one that is not a data root child.
 *
 * `trash` is in that method and must NOT be in the entrypoint's allowlist. Trash is
 * the one directory the app deliberately does NOT default into the data root: it has to
 * sit on the media filesystem or every delete turns from a rename into a cross-device
 * copy, so `Config::getTrashDir()` has no `{data_dir}/trash` fallback at all. A
 * directory of that name inside a data root would therefore be somebody's media, put
 * there by hand. Exactly what the unknown-child cap is for, and exactly what an
 * allowlist entry would hand to the app user.
 *
 * That exclusion is itself gated: if the fallback is ever added, the comment this
 * checks for goes with it, and this test fails rather than silently keeping `trash` out
 * of a list it now belongs in.
 *
 * @return array<string, string> child name => where it came from
 */
    private function directorySizeMeterKeys(): array
    {
        $meter = 'src/Tasks/Housekeeping/DirectorySizeMeter.php';
        $source = $this->read($meter);

        // `if` + self::fail() rather than an assertion on the return value: fail() never
        // returns, so $body is narrowed to the shape that has group 1. The same PHPStan
        // complaint, in the same file, twice. A match array is only a match array after the
        // control flow says so.
        if (preg_match('/function targets\(\): array\s*\{(.*?)\n    \}/s', $source, $body) !== 1) {
            self::fail(
                $meter . ' no longer has a targets() method this gate can read, so the app\'s '
                . 'own inventory of its data root has stopped feeding the container\'s allowlist.',
            );
        }

        self::assertStringContainsString(
            'no {data_dir}/trash fallback',
            $this->read('src/Config/Config.php'),
            'Config::getTrashDir() no longer says it has no {data_dir}/trash fallback. If a '
            . 'data-root trash directory now exists, `trash` belongs in the container\'s '
            . 'KNOWN_DATA_ROOT_CHILDREN and this exclusion is wrong; if it still does not, '
            . 'restore the comment so the next reader can tell which.',
        );

        $keys = [];
        if (preg_match_all("/'([a-z]+)'\s*=>\s*\[/", $body[1], $matches) > 0) {
            foreach ($matches[1] as $name) {
                if ($name === 'trash') {
                    continue;
                }
                $keys[$name] = $meter . ' (targets)';
            }
        }

        self::assertNotEmpty(
            $keys,
            $meter . '\'s targets() yielded no keys; this source is contributing nothing.',
        );

        return $keys;
    }

    /**
 * The application's own PHP, which is where data root paths are built.
 *
 * @return list<string>
 */
    private function applicationSources(string $root): array
    {
        $files = [];

        foreach (['src', 'bin'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        self::assertNotEmpty($files, 'No application PHP was found; this gate is checking nothing.');

        return $files;
    }
}
