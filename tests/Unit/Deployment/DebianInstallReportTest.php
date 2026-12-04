<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Utils\SettingsPath;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\PackageToolReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The closing report of a Debian install, and the three-file mechanism that gets it printed.
 *
 * `postinst` books the last word by activating a dpkg trigger; `deploy/debian/triggers`
 * declares that trigger; `build-deb.sh` ships the declaration into the control archive.
 * Every one of those links fails SILENTLY when it breaks, which is why they are gated here
 * rather than trusted:
 *
 * - Drop `triggers` from the control archive and dpkg refuses the activation as an
 * unregistered name. postinst's fallback prints the report mid-transaction instead,
 * which is the exact behavior this change existed to remove. And it still exits 0.
 * - Rename the trigger on one side only and the activation refers to a name nothing
 * declares. Same outcome, no error.
 * - Drop the `triggered)` case from postinst and dpkg calls the script with an argument
 * its `*)` arm answers by exiting 0. dpkg prints "Processing triggers for
 * tabularr" and then nothing at all.
 *
 * In all three the package installs, the service runs, and the operator's install ends
 * without a report. There is no failing exit code anywhere to notice.
 *
 * Asserted against source rather than a built package, deliberately, for the reason
 * {@see DebianPayloadTest} gives: building a `.deb` needs Linux and dpkg, and a gate that
 * skips itself when a tool is absent is a gate that reports clean while checking nothing.
 */
final class DebianInstallReportTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The desktop window's packages, the Recommends that are not media tools: its engine, its
     * tray icon's library and the pkexec its Start Server and Stop Server run.
     *
     * A server installed without them is the headless shape rather than a missing tool.
     * tabularr-ui opens a browser without the engine, the window shows no tray icon without the
     * library, and it names the systemctl command without pkexec. See docs/DESKTOP.md "Linux".
     */
    private const array WINDOW_PACKAGES = ['libwebkit2gtk-4.1-0', 'libayatana-appindicator3-1', 'pkexec'];

    /**
 * Boot-free entry points, all of which run on the bundled FrankenPHP with no php.ini.
 *
 * @var list<string>
 */
    private const array BOOT_FREE_SCRIPTS = [
        'provision.php',
        'render-caddyfile.php',
        'check-port.php',
        'install-summary.php',
        'tool-report.php',
    ];

    /**
 * Classes those scripts call that say they stay extension-free, by path, because an extension
 * call in one of them ends the script as one in the script itself would.
 *
 * @var list<string>
 */
    private const array BOOT_FREE_CLASSES = [
        'src/Config/Deployment/ClaimCodeCommand.php',
        'src/Config/Deployment/InstallReportLayout.php',
        'src/Config/Deployment/InstallReportNotes.php',
    ];

    /**
 * Function and class name prefixes that mean "this needs an extension".
 *
 * The bundle ships none compiled in, so any of these turns a fresh install into an
 * undefined-function fatal at the exact moment the installer was supposed to be
 * explaining itself. `stream_socket_client` deliberately does not match `socket_`.
 *
 * @var list<string>
 */
    private const array EXTENSION_PREFIXES = [
        'curl_',
        'socket_',
        'mb_',
        'openssl_',
        'iconv',
        'finfo_',
        'grapheme_',
        'collator_',
        'numfmt_',
        'sqlite_',
        'SQLite3',
        'ZipArchive',
        'gd_',
        'imagecreate',
    ];

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->repoRoot() . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * Every bare identifier in a PHP file, with comments and strings excluded.
 *
 * Tokenised rather than grepped because the files being scanned *discuss* the very
 * extensions they must not call. `install-summary.php`'s header names cURL, sockets
 * and mbstring in the paragraph explaining why it uses none of them. A text search
 * would fail on the documentation and pass on the violation.
 *
 * @return list<string>
 */
    private function identifiers(string $source): array
    {
        $names = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_STRING) {
                $names[] = $token[1];
            }
        }

        return $names;
    }

    public function testTheTokeniserIsActuallyReadingTheScripts(): void
    {
        // Without this, a tokeniser that returned nothing would make every extension
        // assertion below iterate an empty list and pass while checking nothing.
        $identifiers = $this->identifiers($this->read('bin/install-summary.php'));

        self::assertContains(
            'stream_socket_client',
            $identifiers,
            'The token scan cannot see install-summary.php\'s function calls, so the '
            . 'extension-free gate below is inert.',
        );
    }

    /**
 * @return list<array{string}>
 */
    public static function bootFreeScriptProvider(): array
    {
        return [
            ...array_map(static fn(string $script): array => ['bin/' . $script], self::BOOT_FREE_SCRIPTS),
            ...array_map(static fn(string $class): array => [$class], self::BOOT_FREE_CLASSES),
        ];
    }

    #[DataProvider('bootFreeScriptProvider')]
    public function testBootFreeScriptsCallNoExtensionFunctions(string $script): void
    {
        // Collected then asserted once, rather than an assertion per identifier per prefix:
        // the failure names every offender in the script instead of stopping at the first,
        // and the run does not report four thousand assertions for four files.
        $offenders = [];
        foreach ($this->identifiers($this->read($script)) as $identifier) {
            foreach (self::EXTENSION_PREFIXES as $prefix) {
                if (str_starts_with($identifier, $prefix)) {
                    $offenders[] = $identifier;
                }
            }
        }

        self::assertSame(
            [],
            array_values(array_unique($offenders)),
            sprintf(
                '%s uses names that need a PHP extension. This file runs on the bundled '
                . 'FrankenPHP before any php.ini exists, so a fresh install would die here with '
                . 'an undefined-function fatal and nothing pointing at why.',
                $script,
            ),
        );
    }

    /** The first capture group, or '' when the pattern does not match. */
    private function capture(string $pattern, string $subject): string
    {
        $matches = [];
        preg_match($pattern, $subject, $matches);

        return $matches[1] ?? '';
    }

    public function testTheTriggerNameIsSpelledTheSameInBothFiles(): void
    {
        $declared = $this->capture(
            '/^interest-noawait\s+(\S+)$/m',
            $this->read('deploy/debian/triggers'),
        );
        self::assertNotSame(
            '',
            $declared,
            'deploy/debian/triggers declares no interest-noawait trigger. dpkg will reject '
            . 'postinst\'s activation and the closing report loses its end-of-run slot.',
        );

        $activated = $this->capture('/^TRIGGER=(\S+)$/m', $this->read('deploy/debian/postinst'));
        self::assertNotSame(
            '',
            $activated,
            'postinst no longer sets TRIGGER=, so nothing here can check the two files agree.',
        );

        self::assertSame(
            $declared,
            $activated,
            'The trigger postinst activates is not the one the package declares. dpkg refuses '
            . 'the activation, postinst falls back to printing mid-transaction, and the install '
            . 'still exits 0 — there is no other symptom.',
        );
    }

    public function testPostinstAnswersTheTriggeredArgument(): void
    {
        $postinst = $this->read('deploy/debian/postinst');

        self::assertMatchesRegularExpression(
            '/^triggered\)$/m',
            $postinst,
            'postinst has no `triggered)` case. dpkg would run it with that argument, the `*)` '
            . 'arm would exit 0, and "Processing triggers for tabularr" would be followed '
            . 'by nothing.',
        );
        self::assertStringContainsString(
            'dpkg-trigger --no-await',
            $postinst,
            'postinst no longer activates its trigger, so the closing report never gets the '
            . 'end-of-transaction slot the trigger exists to provide.',
        );
    }

    public function testTheControlArchiveShipsTheTriggerDeclaration(): void
    {
        self::assertMatchesRegularExpression(
            '#install -m 0644 "\$DEBIAN_DIR/triggers" "\$STAGE/DEBIAN/triggers"#',
            $this->read('deploy/debian/build-deb.sh'),
            'build-deb.sh does not stage deploy/debian/triggers into the control archive. The '
            . 'file exists in the repo, the package is built without it, and dpkg then rejects '
            . 'the trigger name at install time.',
        );
    }

    /**
     * The report comes after the lines of every other package, because the first `triggered` call
     * hands over to a second trigger while others are pending. The two names are held to the
     * declaration here, because dpkg refuses a name the package does not declare, and the report
     * would then print early with nothing to say why.
     */
    public function testThePackageDeclaresTheTriggerThatMovesTheReportLast(): void
    {
        $postinst = $this->read('deploy/debian/postinst');
        $last = $this->capture('/^LAST_TRIGGER=(\S+)$/m', $postinst);

        self::assertSame('tabularr-report-last', $last);
        preg_match_all('/^interest-noawait\s+(\S+)$/m', $this->read('deploy/debian/triggers'), $declared);
        self::assertSame([$this->capture('/^TRIGGER=(\S+)$/m', $postinst), $last], $declared[1]);
        self::assertStringContainsString('dpkg-trigger --no-await "$LAST_TRIGGER"', $postinst);
        // A file under /etc would reach apt only on the run after the install, which is too late.
        self::assertStringNotContainsString('apt.conf.d/zz-', $postinst . $this->read('deploy/debian/build-deb.sh'));
    }

    /**
     * Runs the script's `triggered` call with stand-ins for dpkg's tools and for the report.
     *
     * @param string $activated What dpkg names in `$2`, the triggers that were activated.
     * @param string $states    What dpkg-query prints, one "state package" a line.
     * @return array{string, list<string>} What the script printed, and the triggers it activated.
     */
    private function triggeredSaid(string $activated, string $states, bool $dpkgTakesTheTrigger = true): array
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the script with.');
        }
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('postinst-report'));
        mkdir($root . '/bin');
        $tools = [
            'frankenphp'   => "#!/bin/sh\necho \"the report\"\n",
            'bin/dpkg-query'   => "#!/bin/sh\ncat <<'STATES'\n{$states}STATES\n",
            'bin/dpkg-trigger' => "#!/bin/sh\necho \"\$*\" >> '{$root}/activated'\nexit " . ($dpkgTakesTheTrigger ? '0' : '1') . "\n",
        ];
        foreach ($tools as $name => $source) {
            file_put_contents($root . '/' . $name, $source);
            chmod($root . '/' . $name, 0755);
        }
        file_put_contents($root . '/summary.php', '');
        $script = strtr($this->read('deploy/debian/postinst'), [
            'FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"' . "\n" => "FRANKENPHP='{$root}/frankenphp'\n",
            'SUMMARY="$APP_DIR/bin/install-summary.php"' . "\n"          => "SUMMARY='{$root}/summary.php'\n",
            'TOOL_REPORT="$APP_DIR/bin/tool-report.php"' . "\n"          => "TOOL_REPORT='{$root}/no-tool-report.php'\n",
            // A development machine may run systemd, and the stand-in prints the same line either way.
            "if [ ! -d /run/systemd/system ]; then\n        TABULARR_DATA_DIR" => "if true; then\n        TABULARR_DATA_DIR",
        ]);
        foreach (["FRANKENPHP='", "SUMMARY='", "TOOL_REPORT='", 'if true; then'] as $replaced) {
            self::assertStringContainsString($replaced, $script);
        }
        $process = new Process([$bash, '-c', 'PATH="$FAKE_BIN:$PATH" "$BASH" -s -- triggered "$ACTIVATED"'], null, ['FAKE_BIN' => ContainerEntrypointRefusalTest::posixPath($root . '/bin'), 'ACTIVATED' => $activated]);
        $process->setInput($script);
        $process->setTimeout(30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $activatedNow = is_file($root . '/activated') ? (file($root . '/activated', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];

        return [$process->getOutput(), $activatedNow];
    }

    /** Git's own bash on Windows, because the `bash` on its PATH may be the one of WSL. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return is_executable('/bin/bash') ? '/bin/bash' : null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return $git->isSuccessful() && is_file($candidate) ? $candidate : null;
    }

    /** With nothing else pending the report is the last thing dpkg prints already, so it is printed at once. */
    public function testTheTriggerPrintsTheReportWhenNoOtherPackageHasTriggersPending(): void
    {
        [$said, $activated] = $this->triggeredSaid('tabularr-installed', "installed man-db\ntriggers-pending tabularr\ninstalled dictionaries-common\n");

        self::assertSame("the report\n", $said);
        self::assertSame([], $activated);
    }

    /** Another package's pending triggers would print after the report, so the report moves behind them. */
    public function testTheTriggerMovesTheReportBehindAnotherPackagesPendingTriggers(): void
    {
        [$said, $activated] = $this->triggeredSaid('tabularr-installed', "installed man-db\ntriggers-pending dictionaries-common\ninstalled tabularr\n");

        self::assertSame('', $said);
        self::assertSame(['--no-await tabularr-report-last'], $activated);
    }

    /** The call that the second trigger brings always prints, or the two calls would follow each other without end. */
    public function testTheSecondCallAlwaysPrintsTheReport(): void
    {
        foreach (['tabularr-report-last', 'tabularr-installed tabularr-report-last'] as $named) {
            [$said, $activated] = $this->triggeredSaid($named, "triggers-pending dictionaries-common\ntriggers-pending man-db\n");

            self::assertSame("the report\n", $said, $named);
            self::assertSame([], $activated, $named);
        }
    }

    /** A dpkg that refuses the second trigger, or cannot say what is pending, leaves the report where it was. */
    public function testAReportThatCannotMoveIsPrintedAtOnce(): void
    {
        [$said] = $this->triggeredSaid('tabularr-installed', "triggers-pending dictionaries-common\n", dpkgTakesTheTrigger: false);
        self::assertSame("the report\n", $said);

        [$said, $activated] = $this->triggeredSaid('tabularr-installed', '');
        self::assertSame("the report\n", $said);
        self::assertSame([], $activated);
    }

    /**
 * `postinst` with its full-line comments removed.
 *
 * For the same reason the PHP scan tokenises: this script *documents* the sentence it
 * must never print again, quoting "the app should be answering on
 * http://localhost:7676/" in the paragraph explaining why it was removed. Asserting
 * against the raw file fails on the explanation and would push someone to delete the
 * comment. Losing the reason. To make the gate pass.
 *
 * Full-line comments only. A trailing `#` after code is not stripped, because doing it
 * safely means parsing shell quoting; nothing in this file needs it.
 *
 * Split on explicit newlines, NOT on `\R`. This file marks its load-bearing comments
 * with `` (U+2605), whose UTF-8 encoding ends in the byte 0x85. And 0x85 is NEL,
 * which PCRE's `\R` matches as a line break outside UTF-8 mode. `preg_split('/\R/')`
 * therefore cut those comment lines in half *inside* the star, orphaning the remainder
 * as a line with no leading `#` that no comment filter could recognize. The first
 * version of this gate failed for exactly that reason, on exactly the comment
 * explaining the sentence it was gating.
 */
    private function postinstCode(): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $this->read('deploy/debian/postinst')) ?: [];
        $code = implode("\n", array_filter(
            $lines,
            static fn(string $line): bool => !str_starts_with(ltrim($line), '#'),
        ));

        self::assertStringContainsString(
            'dpkg-trigger',
            $code,
            'Stripping comments removed the code too; the assertions below are inert.',
        );

        return $code;
    }

    /**
 * Every package named in `control`'s `Recommends:` line.
 *
 * @return list<string>
 */
    private function recommendedPackages(): array
    {
        $line = $this->capture('/^Recommends:\s*(.+)$/m', $this->read('deploy/debian/control'));
        self::assertNotSame(
            '',
            $line,
            'deploy/debian/control declares no Recommends:. The tools this gate exists to '
            . 'follow are no longer optional dependencies at all, which is a bigger change '
            . 'than this test can check.',
        );

        $packages = array_values(array_filter(array_map(
            // Strip any version constraint: "ffmpeg (>= 5)" is still the ffmpeg package.
            static fn(string $part): string => trim(preg_replace('/\(.*$/', '', $part) ?? ''),
            explode(',', $line),
        )));

        self::assertNotSame([], $packages, 'Recommends: parsed to nothing.');

        return $packages;
    }

    /**
     * The promise the package makes about its Recommends is present, or loudly named, and
     * this gates the naming half. The report names packages from {@see HostPackage}, so a
     * Recommends that is not one of its cases is a package the report can never name, and
     * T17 grants a pass on the strength of the report.
     */
    public function testTheInstallReportCanNameEveryRecommendedPackage(): void
    {
        $postinst = $this->postinstCode();
        self::assertStringContainsString('TOOL_REPORT="$APP_DIR/bin/tool-report.php"', $postinst);
        self::assertStringContainsString('"$FRANKENPHP" php-cli "$TOOL_REPORT" || true', $postinst);

        $named = array_map(static fn(HostPackage $package): string => $package->value, HostPackage::cases());
        $recommended = $this->recommendedPackages();
        foreach (self::WINDOW_PACKAGES as $window) {
            self::assertContains($window, $recommended, 'The exemption below names a package control no longer recommends.');
            self::assertNotContains($window, $named, 'The install report would call a headless server incomplete.');
        }

        foreach (array_diff($recommended, self::WINDOW_PACKAGES) as $package) {
            self::assertContains(
                $package,
                $named,
                sprintf('control recommends %s, but the install report cannot name it.', $package),
            );
        }
    }

    /**
     * One command, listing only what is missing, taken from the authority Settings → Media
     * Tools reads. postinst prints no install command of its own, so the two cannot differ.
     */
    public function testTheReportOffersExactlyOneCopyPasteableInstallCommand(): void
    {
        $postinst = $this->postinstCode();
        self::assertStringNotContainsString('apt-get install', $postinst);
        self::assertStringNotContainsString('apt install', $postinst);
        self::assertStringNotContainsString('External tools', $postinst);

        $debian = new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)');
        $lines = new PackageToolReport($debian, ['mkvmerge', 'inotifywait'])->lines();
        self::assertSame(['    sudo apt install mkvtoolnix inotify-tools'], array_values(preg_grep('/apt/', $lines) ?: []));
        self::assertSame(
            ['sudo apt install mkvtoolnix inotify-tools'],
            $debian->instruction([HostPackage::MkvToolNix, HostPackage::InotifyTools])->commands,
        );
        self::assertStringContainsString('set their paths in ' . SettingsPath::Tools->plain(), implode("\n", $lines));
    }

    public function testTheClosingReportDoesNotGuessOrHardcodeThePort(): void
    {
        $postinst = $this->postinstCode();

        self::assertStringNotContainsString(
            'should be answering',
            $postinst,
            'postinst is claiming the app answers without asking it. That sentence ended an '
            . 'install whose server had already died; bin/install-summary.php probes instead.',
        );
        self::assertStringNotContainsString(
            'localhost:7676',
            $postinst,
            'postinst is hardcoding the port again. server.port is editable, so the URL has to '
            . 'come from config.json — which is what bin/install-summary.php reads it from.',
        );
        self::assertStringContainsString(
            'bin/install-summary.php',
            $postinst,
            'postinst no longer runs the summary script, so an install prints no closing report.',
        );
    }
}
