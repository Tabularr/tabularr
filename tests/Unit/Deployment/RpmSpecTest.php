<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The RPM spec's load-bearing lines. The ones whose failure is silent.
 *
 * `deploy/rpm/tabularr.spec` shipped with no gate at all, which put it in exactly the
 * position `deploy/docker/Dockerfile` was in until {@see DockerPayloadTest}: a second
 * expression of decisions the `.deb` already encodes, with nothing to notice when the two
 * drift. The difference is that an RPM's mistakes are quieter. A `.deb` that stops the
 * service on upgrade is visible within a minute; a `%files` list that has grown a claim on
 * the data root looks perfect until the day somebody runs `dnf remove` and finds their
 * library gone.
 *
 * The first test is the one that matters. Everything else here is a build-quality
 * check; that one is the difference between a removal and a data loss.
 *
 * Asserted against the spec's source, section by section, rather than against a built
 * package: building one needs `rpmbuild`, which exists on the WSL rig and on no other
 * machine that runs this suite, and a gate that skips itself when a tool is absent is a gate
 * that reports clean while checking nothing. `deploy/rpm/build-rpm.sh` re-checks the payload
 * question against the artifact it actually produced, which is the other half.
 */
final class RpmSpecTest extends TestCase
{
    private function spec(): string
    {
        $path = dirname(__DIR__, 3) . '/deploy/rpm/tabularr.spec';
        self::assertFileExists($path, 'The RPM spec has moved; this gate is now checking nothing.');

        return (string) file_get_contents($path);
    }

    /**
     * rpm expands a macro in a comment as it does anywhere else, in the preamble and in a
     * scriptlet alike, so a comment that names a macro the build host defines changes the build.
     * Fedora's rpm 6.0 stopped on `%systemd_post` in a comment of `%post`, because
     * systemd-rpm-macros defines it there and it wants arguments. Every `%` in a comment is
     * written `%%`, which rpm reads as one literal `%` on every host.
     */
    public function testNoCommentNamesAMacro(): void
    {
        $lone = [];
        foreach (explode("\n", $this->spec()) as $number => $line) {
            if (preg_match('~^\s*#~', $line) === 1 && str_contains(str_replace('%%', '', $line), '%')) {
                $lone[] = ($number + 1) . ': ' . trim($line);
            }
        }

        self::assertSame([], $lone, 'Write each % in a comment of tabularr.spec as %%.');
    }

    /**
 * One section of the spec, comments stripped.
 *
 * Comments are removed FIRST, and that is the same trap {@see DockerPayloadTest}
 * documents rather than a general tidiness rule: this spec explains every one of its
 * decisions in prose, so `/var/lib/tabularr` appears in the comment above `%files`
 * *explaining why it must not appear in `%files`*. A raw substring search would read that
 * sentence as the very thing it warns against. And pass, or fail, for the wrong reason
 * in both directions.
 *
 * Sections run from their own `%name` line to the next one at the start of a line.
 * `%%` inside prose is the spec's own escaping and never starts a section.
 */
    private function section(string $name): string
    {
        $lines = explode("\n", $this->spec());
        $collecting = false;
        $collected = [];

        foreach ($lines as $line) {
            $line = rtrim($line, "\r");

            if (preg_match('/^%(\w+)/', $line, $matches) === 1) {
                $collecting = $matches[1] === $name;
                continue;
            }

            if (!$collecting) {
                continue;
            }

            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $collected[] = $trimmed;
        }

        self::assertNotEmpty(
            $collected,
            sprintf(
                'The spec has no %%%s section with any content in it, so every assertion about '
                . '%%%s below would pass over an empty string.',
                $name,
                $name,
            ),
        );

        return implode("\n", $collected);
    }

    /**
 * The package must never claim the data root.
 *
 * `/var/lib/tabularr` holds the library database, this installation's Mercure keys
 * and the login credential. rpm removes what it owns and nothing else, so the ONLY thing
 * standing between `dnf remove tabularr` and somebody's library is the absence
 * of that path from `%files`. There is no scriptlet that could undo it: by the time
 * `%postun` runs, rpm has already deleted the files it owned.
 *
 * The `.deb` reaches the same promise through an explicit decision in `postrm`, which is
 * at least visible as code. This one is a promise kept by omission. And an omission is
 * precisely the kind of thing that gets "fixed" by someone adding a line that looks
 * missing.
 *
 * Written as an assertion on the `%files` section alone, so it fails when the path is
 * ADDED. A whole-file search could not: the path is named several times in prose,
 * including in the comment that explains this rule.
 */
    public function testTheFilesListNeverClaimsTheDataRoot(): void
    {
        self::assertStringNotContainsString(
            '/var/lib/tabularr',
            $this->section('files'),
            'The %files list has grown a claim on /var/lib/tabularr. That directory is the '
            . "library database, this installation's Mercure keys and the login credential — and "
            . 'rpm deletes what it owns, so `dnf remove` would now take the user\'s entire media '
            . 'library with it. There is no scriptlet that can undo this; by %postun the files '
            . 'are already gone. The data root is created by %post and owned by nobody, '
            . 'deliberately.',
        );
    }

    /**
 * And it does claim the application tree, exactly once.
 *
 * The other half of the row above: a `%files` that lists nothing useful would also pass
 * the data-root assertion. Once, because a directory path already claims everything
 * beneath it. Listing it twice is what rpmbuild reports as "File listed twice", and it
 * failed the build the first time this spec was written.
 */
    public function testTheFilesListClaimsTheApplicationTreeExactlyOnce(): void
    {
        $files = $this->section('files');

        self::assertSame(
            1,
            preg_match_all('#^/opt/tabularr$#m', $files),
            'The %files section must list /opt/tabularr exactly once. Zero times ships a '
            . 'package with no application in it; twice is the "File listed twice" build error, '
            . 'because a directory path already claims the whole tree beneath it.',
        );
        self::assertStringContainsString(
            '/usr/lib/systemd/system/tabularr.service',
            $files,
            'The %files section no longer ships the systemd unit, so the package would install an '
            . 'application with no service to run it.',
        );
    }

    /**
 * Every teardown scriptlet guards on the erase count before tearing anything down.
 *
 * rpm passes `$1` as a COUNT. How many instances of this package will exist once the
 * scriptlet is done. And on an upgrade the two versions interleave: the NEW `%post` runs
 * before the OLD `%preun`. So a `%preun` that stops the service unconditionally takes the
 * app down on every upgrade, moments after the new version brought it up, and leaves it
 * down. The symptom is an upgrade that "worked" and a service that is inactive.
 *
 * `$1 == 0` is a real erase; anything else is the old package stepping aside. Both
 * teardown scriptlets must test it before doing anything irreversible.
 *
 * @return array<string, array{scriptlet: string, teardown: string}>
 */
    public static function teardownScriptletProvider(): array
    {
        return [
            '%preun stops the service'   => ['scriptlet' => 'preun', 'teardown' => 'systemctl'],
            '%postun removes generated files' => ['scriptlet' => 'postun', 'teardown' => 'rm '],
        ];
    }

    #[DataProvider('teardownScriptletProvider')]
    public function testTeardownScriptletsGuardOnTheEraseCount(string $scriptlet, string $teardown): void
    {
        $body = $this->section($scriptlet);

        $guard = strpos($body, '$1');
        self::assertNotFalse(
            $guard,
            sprintf(
                '%%%s does not read $1 at all. rpm passes a COUNT there, and on an upgrade this '
                . 'scriptlet belongs to the OLD package and runs AFTER the new one is installed and '
                . 'started — so an unguarded teardown here stops the service on every upgrade and '
                . 'leaves it stopped.',
                $scriptlet,
            ),
        );

        $action = strpos($body, $teardown);
        self::assertNotFalse(
            $action,
            sprintf(
                '%%%s no longer contains its teardown (%s), so this gate can no longer see what it '
                . 'is guarding.',
                $scriptlet,
                trim($teardown),
            ),
        );

        self::assertLessThan(
            $action,
            $guard,
            sprintf(
                '%%%s performs its teardown (%s) BEFORE testing $1. On an upgrade that runs against '
                . 'the newly installed version — the count is what distinguishes an erase from a '
                . 'version stepping aside, and there is no other way to tell.',
                $scriptlet,
                trim($teardown),
            ),
        );
    }

    /**
 * The preamble decisions that are invisible when they break.
 *
 * Each of these is a line whose absence produces a package that builds cleanly and is
 * wrong in a way no test run would show:
 *
 * - `Version: %{appversion}`. The version arrives from the stager, which derived it
 * from `App\Core\AppVersion` plus the commit count. A hardcoded version here is a
 * second place to remember on release day, which is the exact thing that class exists
 * to prevent.
 * - `AutoReqProv: no`. Rpm's automatic dependency generator needs an RPM distro's
 * helper environment and this package is built on Debian. Left on, it emits nonsense
 * requirements and the package installs nowhere.
 * - `_binary_payload`. Fedora's `redhat-rpm-config` sets a compressor; the Debian rig
 * sets none, so rpm falls back to gzip. Measured: 65.0 MB against the .deb's 46.7 MB,
 * from the default alone. Nothing warns, and 40% too big is not a bug anyone reports.
 * - `__os_install_post %{nil}`. Rpm's brp-* pipeline would strip a 167 MB statically
 * composed Go binary, which is at best pointless and at worst produces a runtime that
 * no longer starts.
 *
 * @return array<string, array{needle: string, why: string}>
 */
    public static function preambleProvider(): array
    {
        return [
            'the version comes from the stager' => [
                'needle' => 'Version:        %{appversion}',
                'why'    => 'A hardcoded Version: is a second place to remember on release day. The '
                    . 'stager derives it from App\\Core\\AppVersion plus the commit count and passes '
                    . 'it in as a macro.',
            ],
            'automatic dependencies stay off' => [
                'needle' => 'AutoReqProv: no',
                'why'    => "rpm's automatic dependency generator needs an RPM distribution's helper "
                    . 'environment. This package is built on Debian, where it produces nonsense — '
                    . 'the requirements are declared by hand from a measured floor instead.',
            ],
            'the payload compressor is named' => [
                'needle' => '%define _binary_payload w7.xzdio',
                'why'    => 'Without this the Debian build rig falls back to gzip: measured at 65.0 MB '
                    . "against the .deb's 46.7 MB for the same payload, with nothing to warn you but "
                    . 'the number.',
            ],
            "rpm's post-install pipeline stays off" => [
                'needle' => '%global __os_install_post %{nil}',
                'why'    => 'The brp-* pipeline would strip the bundled FrankenPHP binary and rewrite '
                    . 'files the .deb ships byte-identical.',
            ],
        ];
    }

    #[DataProvider('preambleProvider')]
    public function testThePreambleKeepsItsBuildDecisions(string $needle, string $why): void
    {
        self::assertStringContainsString(
            $needle,
            $this->spec(),
            sprintf('deploy/rpm/tabularr.spec no longer carries `%s`. %s', $needle, $why),
        );
    }

    /**
     * The glibc floor is read off the bundled runtime at build time, never written down, so a
     * runtime update cannot leave the package promising an older glibc than the binary needs.
     */
    public function testTheGlibcFloorComesFromTheBundledRuntime(): void
    {
        $builder = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/rpm/build-rpm.sh');

        self::assertMatchesRegularExpression('/^Requires:\s+glibc >= %\{glibcfloor\}$/m', $this->spec());
        self::assertDoesNotMatchRegularExpression('/^Requires:\s+glibc >= \d/m', $this->spec());
        self::assertStringContainsString('--define "glibcfloor $GLIBC_FLOOR"', $builder);
        self::assertStringContainsString('GLIBC_FLOOR="$(objdump -T "$STAGE/opt/tabularr/runtime/frankenphp/frankenphp"', $builder);
    }

    /**
     * Each library requirement is a name every RPM distribution provides. openSUSE ships
     * libgcc_s in libgcc_s1 and groupadd in shadow, and has no package named libgcc, so
     * the soname and the rich dependency are what resolve there and on Fedora and EL alike.
     */
    public function testTheLibraryRequirementsResolveOnEveryRpmDistribution(): void
    {
        $spec = $this->spec();

        self::assertMatchesRegularExpression('/^Requires:\s+libgcc_s\.so\.1\(\)\(64bit\)$/m', $spec);
        self::assertDoesNotMatchRegularExpression('/^Requires:\s+(libgcc|libstdc\+\+)(?!_s\.so)/m', $spec);
        self::assertDoesNotMatchRegularExpression('/^Requires\(pre\):\s+shadow-utils$/m', $spec);
    }

    /**
 * The scriptlets' own tools are ordered, not merely present.
 *
 * A plain `Requires:` promises only that the dependency is installed by the END of the
 * transaction. `%pre` calls `useradd`. So on a machine without shadow-utils already
 * present, rpm is free to run our `%pre` first and the service account creation fails
 * with "command not found", after which nothing owns the data root. Scriptlet-scoped
 * requirements are the only thing that constrains the order.
 */
    public function testScriptletDependenciesAreScopedToTheirScriptlet(): void
    {
        $spec = $this->spec();

        self::assertMatchesRegularExpression(
            '/^Requires\(pre\):\s+\(shadow-utils or shadow\)$/m',
            $spec,
            '%pre calls groupadd/useradd, so shadow-utils, or shadow on openSUSE, must be Requires(pre): — a plain '
            . 'Requires: places no constraint on WHEN in the transaction it arrives, and rpm may '
            . 'run %pre first on a machine that does not already have it.',
        );

        self::assertMatchesRegularExpression(
            '/^Requires\(post\):\s+util-linux$/m',
            $spec,
            '%post runs provisioning and the render through runuser, which util-linux carries, '
            . 'so it must be Requires(post): for the same ordering reason.',
        );

        foreach (['post', 'preun', 'postun'] as $slot) {
            self::assertMatchesRegularExpression(
                sprintf('/^Requires\(%s\):\s+systemd$/m', $slot),
                $spec,
                sprintf(
                    '%%%s calls systemctl, so systemd must be Requires(%s):. Each slot is its own '
                    . 'ordering promise; a plain Requires: covers none of them.',
                    $slot,
                    $slot,
                ),
            );
        }
    }

    /**
 * ffmpeg is deliberately not a dependency on this family, and that is easy to "fix".
 *
 * On Fedora and EL, ffmpeg lives in RPM Fusion rather than in the distribution. Named as
 * a weak dependency it resolves to nothing on a stock box, or. Worse, on Fedora. Pulls
 * in `ffmpeg-free`, which lacks the codecs this app's conversions need. Either way the
 * operator gets a package that claims ffmpeg is handled while transcodes fail. The
 * `%posttrans` report names it, and the repository it actually comes from, instead.
 *
 * This is the one difference from the `.deb`'s dependency list that is a decision rather
 * than a spelling, which is why it is worth a gate: it looks exactly like an omission.
 */
    public function testFfmpegIsNotAWeakDependency(): void
    {
        $spec = $this->spec();

        self::assertDoesNotMatchRegularExpression(
            '/^(Recommends|Requires|Suggests):\s*ffmpeg/m',
            $spec,
            'ffmpeg has been added as a dependency. On Fedora and EL it is not in the '
            . 'distribution at all — it comes from RPM Fusion — so this either resolves to '
            . 'nothing or pulls in ffmpeg-free, which lacks the codecs the conversions need. The '
            . 'package would claim ffmpeg is handled while transcodes fail. It is named in the '
            . '%posttrans report, with its repository, on purpose.',
        );

        foreach (['mediainfo', 'mkvtoolnix', 'inotify-tools'] as $tool) {
            self::assertMatchesRegularExpression(
                sprintf('/^Recommends:\s+%s$/m', preg_quote($tool, '/')),
                $spec,
                sprintf(
                    '%s is no longer a weak dependency. It IS in this distribution family, the app '
                    . 'runs without it, and dnf installs Recommends by default — which is exactly '
                    . 'what a weak dependency is for.',
                    $tool,
                ),
            );
        }
    }

    /**
     * `%posttrans` prints the media tools report from bin/tool-report.php alone.
     *
     * PackageToolReportTest pins the report's text per distribution. A tool list or a `dnf install`
     * line written into the scriptlet again is a second report those tests do not see.
     */
    public function testThePosttransPrintsTheToolReportFromItsScript(): void
    {
        $posttrans = $this->section('posttrans');

        self::assertStringContainsString('TOOL_REPORT="$APP_DIR/bin/tool-report.php"', $posttrans);
        self::assertStringContainsString('"$FRANKENPHP" php-cli "$TOOL_REPORT" || true', $posttrans);
        self::assertStringNotContainsString('dnf install', $posttrans);
        self::assertStringNotContainsString('command -v', $posttrans);
        self::assertFileExists(dirname(__DIR__, 3) . '/bin/tool-report.php');
    }

    /**
     * zypper's post-transaction runner prints the shell trace of a command substitution in
     * `%posttrans`, such as `++ systemctl is-active tabularr.service`, into the operator's
     * terminal, measured on Leap 16.0 and Tumbleweed. So the scriptlet runs none.
     */
    public function testThePosttransRunsNoCommandSubstitution(): void
    {
        $code = (string) preg_replace('/^\s*#.*$/m', '', $this->section('posttrans'));

        self::assertStringNotContainsString('$(', $code);
        self::assertStringNotContainsString('`', $code);
        self::assertStringContainsString('systemctl is-failed --quiet tabularr.service', $code);
    }

    /**
 * A fresh install must enable the service on its own, and `preset` cannot do it.
 *
 * Measured on Fedora 44 the first time this package was ever installed anywhere
 * (2026-08-21): the RPM family ships `/usr/lib/systemd/system-preset/99-default-disable
 * .preset` holding `disable *`. For a package that ships no preset file. This one.
 * `systemctl preset tabularr.service` therefore DISABLES the unit and exits 0.
 *
     * That exit code is the whole defect. The scriptlet must not read
     * `preset … || systemctl enable …`, or success means the fallback never ran; the unit
 * stayed disabled, and the `SHOULD_RUN` check below it read "not enabled" as the
 * administrator's wish and declined to start. `dnf install` finished by announcing the
 * app was installed. And it was not running, not enabled, and would not return after a
 * reboot, while the `.deb` built from the same commit started immediately. Nothing on
 * the build rig could have caught it: Debian's preset policy enables by default, so the
 * line behaved correctly everywhere it was ever tested.
 *
 * The gate is therefore on the SHAPE of the guard, not on the presence of an `enable`:
 * enablement must be keyed off `is-enabled`, which reports the outcome, and never off
 * `preset`'s exit code, which reports only that preset ran.
 */
    public function testAFreshInstallEnablesTheServiceWithoutTrustingPresetsExitCode(): void
    {
        $post = $this->section('post');

        self::assertMatchesRegularExpression(
            '/systemctl is-enabled --quiet tabularr\.service[^\n]*\|\| \\\\\n'
            . 'systemctl enable tabularr\.service/',
            $post,
            '%post must enable the unit on a fresh install by testing `systemctl is-enabled` and '
            . 'enabling when that says no. Keying enablement off anything else re-opens the '
            . 'measured Fedora defect: the service installs disabled and never starts.',
        );

        self::assertDoesNotMatchRegularExpression(
            '/systemctl preset tabularr\.service[^\n]*\|\| \\\\\n'
            . 'systemctl enable tabularr\.service/',
            $post,
            'Enablement is chained to `systemctl preset`\'s exit code again. On the RPM family '
            . 'preset SUCCEEDS while disabling the unit (99-default-disable.preset: `disable *`), '
            . 'so that fallback is dead code and the app installs stopped and disabled.',
        );
    }
}
