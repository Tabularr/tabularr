<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/macos/sign-app.sh` under bash against a fake `rcodesign` that records its
 * arguments, a stand-in app whose Mach-O files are their magic numbers alone, and a throwaway
 * certificate openssl makes for each case.
 *
 * An exported `uname` reports Linux, because the script refuses any other host. What the real
 * rcodesign makes of the arguments is measured on a Mac, and the private plan records it.
 */
final class SignAppScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TEAM = 'ABCDE12345';
    private const string IDENTITY = 'Developer ID Application: Test Signer (' . self::TEAM . ')';
    private const string SERVER = 'Contents/Resources/server';
    private const string NESTED = self::SERVER . '/deploy/macos/server-bundle/Tabularr.app';

    private const string SUBMISSION = '0123abcd-0000-4000-8000-000000000001';

    /**
     * Records its arguments and names the certificate as the real one does on every call. A
     * submission answers with an ID, and a wait polls InProgress and then FAKE_VERDICT, after
     * failing as many times as FAKE_WAIT_FAILS says, as a dropped poll does.
     */
    private const string FAKE_RCODESIGN = <<<'BASH'
        #!/bin/bash
        printf '%s\n' "$*" >> "$FAKE_RECORD"
        echo "parsing Mach-O"
        echo "creating cryptographic signature with certificate Developer ID Application: Test Signer (ABCDE12345)"
        case "$1" in
            notary-submit) echo "created submission ID: 0123abcd-0000-4000-8000-000000000001" ;;
            notary-wait)
                if [ "$(grep -c '^notary-wait' "$FAKE_RECORD")" -le "${FAKE_WAIT_FAILS:-0}" ]; then
                    echo "Error: error sending request for url"
                    exit 1
                fi
                echo "poll state after 4s: InProgress"
                echo "poll state after 9s: ${FAKE_VERDICT:-Accepted}"
                ;;
        esac
        exit "${FAKE_RCODESIGN_EXIT:-0}"

        BASH;

    /** The bash that runs the script, or '' when this host has none with openssl and od, which a process asks once. */
    private static ?string $usable = null;

    /** @var array<string, array{key: string, certificate: string}> what openssl made for each subject, because making a key takes longest */
    private static array $certificates = [];

    private string $bash;
    private string $root;
    /** The case's folder as PHP opens it. */
    private string $folder;

    protected function setUp(): void
    {
        self::$usable ??= $this->findUsableBash();
        if (self::$usable === '') {
            self::markTestSkipped('No bash with openssl and od on this host to run deploy/macos/sign-app.sh with.');
        }
        $this->bash = self::$usable;
        $this->folder = $this->createTemporaryDirectory('sign-app');
        $this->root = $this->bashPath($this->folder);

        file_put_contents($this->native('rcodesign'), self::FAKE_RCODESIGN);
        chmod($this->native('rcodesign'), 0o755);
        $this->makeCertificate('identity', self::IDENTITY, self::TEAM);
        $this->writeIdentity([]);
        $this->makeApp();
    }

    public function testTheAppIsSignedWithTheHardenedRuntimeAndTheServerEntitlements(): void
    {
        $process = $this->signApp();
        $output = $process->getOutput() . $process->getErrorOutput();
        $call = $this->recordedCalls()[0] ?? '';
        $entitlements = $this->bashPath(self::repoPath()) . '/deploy/macos/entitlements/server.plist';

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertCount(1, $this->recordedCalls(), $output);
        self::assertStringStartsWith('sign --pem-file ' . $this->root . '/identity/key.pem --pem-file ' . $this->root . '/identity/cert.pem --for-notarization ', $call);
        self::assertStringContainsString(' --code-signature-flags runtime ', $call, 'The window, the main executable, takes the hardened runtime.');
        foreach ([self::SERVER . '/runtime/frankenphp/frankenphp', self::NESTED] as $scope) {
            self::assertStringContainsString(" --code-signature-flags {$scope}:runtime --entitlements-xml-file {$scope}:{$entitlements} ", $call, $scope);
        }
        self::assertStringNotContainsString('Contents/MacOS/Tabularr:', $call, 'The window takes no entitlement.');
        $launcher = self::SERVER . '/deploy/macos/Tabularr';
        self::assertStringContainsString(" --code-signature-flags {$launcher}:runtime ", $call, 'The agent launcher takes the hardened runtime.');
        self::assertStringNotContainsString("--entitlements-xml-file {$launcher}:", $call, 'The agent launcher takes no entitlement.');
        self::assertStringEndsWith('/Tabularr.app', $call);
        self::assertStringEndsWith('APP=' . $this->root . '/Tabularr-0.1.0.10500-beta.signed.tar.gz', trim($process->getOutput()));
    }

    /**
     * The bundle run-app.sh would build on the user's Mac is made here, from the app's own
     * template, icon and frankenphp, with the app's version, so every release's bundle has
     * code of its own.
     */
    public function testTheServerBundleIsAddedWithTheAppsVersion(): void
    {
        self::assertSame(0, $this->signApp()->getExitCode());
        $unpacked = $this->root . '/unpacked';
        $this->shell('mkdir -p "$1" && tar -xzf "$2" -C "$1"', $unpacked, $this->root . '/Tabularr-0.1.0.10500-beta.signed.tar.gz')->mustRun();
        $bundle = $this->native('unpacked/Tabularr.app/' . self::NESTED);
        $template = $this->native('app/Tabularr.app/' . self::SERVER . '/deploy/macos/server-bundle');

        $plist = (string) file_get_contents($bundle . '/Contents/Info.plist');
        self::assertMatchesRegularExpression('~<key>CFBundleShortVersionString</key>\s*<string>0\.1\.0</string>~', $plist);
        self::assertMatchesRegularExpression('~<key>CFBundleVersion</key>\s*<string>10500</string>~', $plist);
        self::assertSame(
            preg_replace('~<string>[^<]*</string>~', '', (string) file_get_contents($template . '/Info.plist')),
            preg_replace('~<string>[^<]*</string>~', '', $plist),
            'Only the two version strings change.',
        );
        self::assertFileEquals($template . '/Tabularr.icns', $bundle . '/Contents/Resources/Tabularr.icns');
        self::assertFileEquals($this->native('app/Tabularr.app/' . self::SERVER . '/runtime/frankenphp/frankenphp'), $bundle . '/Contents/MacOS/frankenphp');
    }

    /**
     * The Homebrew tarball is signed where it lies: its frankenphp and a server bundle added with
     * the tarball's version, each with the hardened runtime and the server's entitlements, because
     * the Mac window opens only a Server that carries the release's Developer ID signature.
     */
    public function testTheServerTarballIsSignedInPlaceWithAServerBundle(): void
    {
        $tarball = $this->makeServerTarball();
        $before = (string) hash_file('sha256', $this->native(basename($tarball)));

        $process = $this->runScript(['--server', $tarball], []);
        $output = $process->getOutput() . $process->getErrorOutput();
        $calls = $this->recordedCalls();
        $entitlements = $this->bashPath(self::repoPath()) . '/deploy/macos/entitlements/server.plist';
        $signer = 'sign --pem-file ' . $this->root . '/identity/key.pem --pem-file ' . $this->root . '/identity/cert.pem --for-notarization ';
        $flags = "--code-signature-flags runtime --entitlements-xml-file {$entitlements} ";

        self::assertSame(0, $process->getExitCode(), $output);
        self::assertCount(2, $calls, $output);
        self::assertMatchesRegularExpression('~^' . preg_quote($signer . $flags, '~') . '\S+/tabularr/runtime/frankenphp/frankenphp$~', $calls[0] ?? '');
        self::assertMatchesRegularExpression('~^' . preg_quote($signer . $flags, '~') . '\S+/tabularr/deploy/macos/server-bundle/Tabularr\.app$~', $calls[1] ?? '');
        $after = (string) hash_file('sha256', $this->native(basename($tarball)));
        self::assertNotSame($before, $after, 'The tarball is replaced by the signed one.');
        self::assertSame(['SHA256=' . $after, 'TARBALL=' . $tarball], array_slice(explode("\n", trim($process->getOutput())), -2));

        $unpacked = $this->root . '/unpacked-server';
        $this->shell('mkdir -p "$1" && tar -xzf "$2" -C "$1"', $unpacked, $tarball)->mustRun();
        $bundle = $this->native('unpacked-server/tabularr/deploy/macos/server-bundle/Tabularr.app');
        $plist = (string) file_get_contents($bundle . '/Contents/Info.plist');
        self::assertMatchesRegularExpression('~<key>CFBundleShortVersionString</key>\s*<string>0\.1\.0</string>~', $plist);
        self::assertMatchesRegularExpression('~<key>CFBundleVersion</key>\s*<string>10500</string>~', $plist);
        self::assertFileEquals($this->native('server/tabularr/runtime/frankenphp/frankenphp'), $bundle . '/Contents/MacOS/frankenphp');
        self::assertFileEquals($this->native('server/tabularr/deploy/macos/server-bundle/Tabularr.icns'), $bundle . '/Contents/Resources/Tabularr.icns');
        self::assertFileExists($this->native('unpacked-server/tabularr/src/a.php'), 'The rest of the tarball stays.');
    }

    /** A Mach-O file in the tarball other than frankenphp stops the signing, and the tarball stays. */
    public function testAnUnknownMachOFileInTheServerTarballSignsNothing(): void
    {
        $this->writeMachO('server/tabularr/runtime/other');
        $tarball = $this->makeServerTarball();
        $before = (string) hash_file('sha256', $this->native(basename($tarball)));

        $process = $this->runScript(['--server', $tarball], []);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('tabularr/runtime/other is a Mach-O file this script has no entitlements for', $process->getErrorOutput());
        self::assertSame([], $this->recordedCalls());
        self::assertSame($before, (string) hash_file('sha256', $this->native(basename($tarball))));
    }

    /** Nothing the identity file names reaches the output, and a failure names no value. */
    public function testTheIdentityIsNeverPrinted(): void
    {
        $signed = $this->signApp();
        $this->writeIdentity(['TEAM_ID' => 'ZZZZZ99999', 'SIGN_IDENTITY' => 'Developer ID Application: Test Signer (ZZZZZ99999)']);
        $refused = $this->signApp();

        foreach ([$signed, $refused] as $process) {
            $output = $process->getOutput() . $process->getErrorOutput();
            self::assertStringNotContainsString('Test Signer', $output);
            self::assertStringNotContainsString(self::TEAM, $output);
            self::assertStringNotContainsString('ZZZZZ99999', $output);
        }
        self::assertStringContainsString("the certificate's common name is not SIGN_IDENTITY", $refused->getErrorOutput());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badIdentities(): iterable
    {
        yield 'another common name' => [['SIGN_IDENTITY' => 'Developer ID Application: Someone Else (' . self::TEAM . ')'], "the certificate's common name is not SIGN_IDENTITY"];
        yield 'not a Developer ID' => [['SIGN_IDENTITY' => 'Apple Development: Test Signer (' . self::TEAM . ')'], 'is not a Developer ID Application identity of TEAM_ID'];
        yield 'a malformed Team ID' => [['TEAM_ID' => 'abc'], 'TEAM_ID is not ten capital letters and digits'];
        yield 'another key' => [['SIGN_KEY' => '../other/key.pem'], 'SIGN_KEY is not the key of SIGN_CERT'];
        yield 'a missing certificate' => [['SIGN_CERT' => 'nowhere.pem'], 'SIGN_CERT names no file'];
        yield 'an unknown key' => [['DYLD_INSERT' => 'x'], 'names DYLD_INSERT, which is not one of'];
    }

    /** @param array<string, string> $change */
    #[DataProvider('badIdentities')]
    public function testAnIdentityThatDoesNotHoldTogetherSignsNothing(array $change, string $reason): void
    {
        $this->makeCertificate('other', self::IDENTITY, self::TEAM);
        $this->writeIdentity($change);

        $process = $this->signApp();

        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString($reason, $process->getErrorOutput());
        self::assertSame([], $this->recordedCalls());
    }

    /** A Mach-O file nobody decided the entitlements of stops the build before anything is signed. */
    public function testAnUnknownMachOFileStopsTheBuild(): void
    {
        $this->writeMachO('app/Tabularr.app/' . self::SERVER . '/vendor/some/tool.dylib');
        $this->shell('rm -f "$1" && tar -C "$2" -czf "$1" Tabularr.app', $this->root . '/Tabularr-0.1.0.10500-beta.app.tar.gz', $this->root . '/app')->mustRun();

        $process = $this->signApp();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString(self::SERVER . '/vendor/some/tool.dylib is a Mach-O file this script has no entitlements for', $process->getErrorOutput());
        self::assertSame([], $this->recordedCalls());
    }

    /** rcodesign elsewhere than Linux drops the settings of nested code, so the script refuses. */
    public function testItRefusesAHostThatIsNotLinux(): void
    {
        $process = $this->shell('uname() { echo Darwin; }; export -f uname; exec "$BASH" "$@"', self::repoPath() . '/deploy/macos/sign-app.sh', '--app', 'x');

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('this script runs on the Linux build rig', $process->getErrorOutput());
    }

    /** Each step is its own run, so one given with another signs nothing, and one alone says nothing about it. */
    public function testTwoStepsAtOnceSignNothing(): void
    {
        $process = $this->runScript(['--app', $this->root . '/x.app.tar.gz', '--image', $this->root . '/x.dmg'], []);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('--app, --image and --server are separate steps, so give one', $process->getErrorOutput());
        self::assertSame([], $this->recordedCalls());

        $alone = $this->runScript(['--app', $this->root . '/x.app.tar.gz'], []);
        self::assertStringNotContainsString('syntax error', $alone->getErrorOutput());
    }

    public function testTheImageIsSignedNotarizedAndStapled(): void
    {
        file_put_contents($this->native('Tabularr-0.1.0.10500-beta.dmg'), 'image');

        $process = $this->signImage([]);

        $image = $this->root . '/Tabularr-0.1.0.10500-beta.dmg';
        $key = $this->root . '/identity/notary.json';
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(
            [
                'sign --pem-file ' . $this->root . '/identity/key.pem --pem-file ' . $this->root . '/identity/cert.pem ' . $image,
                "notary-submit --api-key-file {$key} {$image}",
                "notary-wait --api-key-file {$key} --max-wait-seconds 3600 " . self::SUBMISSION,
                "staple {$image}",
            ],
            $this->recordedCalls(),
        );
        self::assertStringContainsString('Apple accepted submission ' . self::SUBMISSION, $process->getErrorOutput());
        self::assertStringEndsWith('DMG=' . $image, trim($process->getOutput()));
    }

    /** A poll of Apple's service that drops ends rcodesign's wait, and the same submission is asked again. */
    public function testAFailedWaitIsAskedAgain(): void
    {
        file_put_contents($this->native('Tabularr-0.1.0.10500-beta.dmg'), 'image');

        $process = $this->signImage([], ['FAKE_WAIT_FAILS' => '2', 'NOTARY_RETRY_SECONDS' => '0']);
        $calls = $this->recordedCalls();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertCount(3, array_filter($calls, static fn(string $call): bool => str_starts_with($call, 'notary-wait ')));
        self::assertCount(1, array_filter($calls, static fn(string $call): bool => str_starts_with($call, 'notary-submit ')), 'The image is uploaded once.');
        self::assertStringStartsWith('staple ', end($calls) ?: '');
        self::assertStringContainsString('did not end (attempt 2), so it is asked again', $process->getErrorOutput());
    }

    /** rcodesign's wait succeeds whatever Apple decided, so the verdict itself is read. */
    public function testARejectedImageIsNotStapled(): void
    {
        file_put_contents($this->native('Tabularr-0.1.0.10500-beta.dmg'), 'image');

        $process = $this->signImage([], ['FAKE_VERDICT' => 'Invalid']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString("Apple's verdict on submission " . self::SUBMISSION . ' is Invalid', $process->getErrorOutput());
        self::assertSame([], array_filter($this->recordedCalls(), static fn(string $call): bool => str_starts_with($call, 'staple ')));
    }

    public function testNoNotarizeStopsAfterTheSignature(): void
    {
        file_put_contents($this->native('Tabularr-0.1.0.10500-beta.dmg'), 'image');

        $process = $this->signImage(['--no-notarize']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertCount(1, $this->recordedCalls());
        self::assertStringStartsWith('sign ', $this->recordedCalls()[0]);
    }

    public function testARefusedNotarizationFails(): void
    {
        file_put_contents($this->native('Tabularr-0.1.0.10500-beta.dmg'), 'image');

        $process = $this->signImage([], ['FAKE_RCODESIGN_EXIT' => '1']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('rcodesign could not sign the image', $process->getErrorOutput());
        self::assertStringContainsString("parsing Mach-O", $process->getErrorOutput(), "rcodesign's output is shown after a failure.");
        self::assertStringNotContainsString('Test Signer', $process->getErrorOutput(), 'Less the lines that name the identity.');
    }

    private function signApp(): Process
    {
        return $this->runScript(['--app', $this->root . '/Tabularr-0.1.0.10500-beta.app.tar.gz'], []);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function signImage(array $arguments, array $env = []): Process
    {
        return $this->runScript(['--image', $this->root . '/Tabularr-0.1.0.10500-beta.dmg', ...$arguments], $env);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function runScript(array $arguments, array $env): Process
    {
        $process = new Process(
            [$this->bash, '-c', 'uname() { echo Linux; }; export -f uname; exec "$BASH" "$@"', $this->bash, self::repoPath() . '/deploy/macos/sign-app.sh', ...$arguments],
            null,
            [
                'RCODESIGN'                 => $this->root . '/rcodesign',
                'FAKE_RECORD'               => $this->root . '/calls',
                'TABULARR_SIGNING_IDENTITY' => $this->root . '/identity/identity.env',
                'TMPDIR'                    => $this->root,
            ] + $env,
        );
        $process->setTimeout(120);
        $process->run();

        return $process;
    }

    /** A key and a self-signed certificate under `$folder`, with the subject Apple gives a Developer ID. */
    private function makeCertificate(string $folder, string $commonName, string $team): void
    {
        $subject = "/UID={$team}/CN={$commonName}/OU={$team}/O=Test Signer/C=US";
        $made = self::$certificates[$folder . $subject] ?? null;
        if ($made !== null) {
            mkdir($this->native($folder), 0o777, true);
            file_put_contents($this->native($folder . '/key.pem'), $made['key']);
            file_put_contents($this->native($folder . '/cert.pem'), $made['certificate']);

            return;
        }
        $this->shell(
            'mkdir -p "$1" && d="$(cygpath -m "$1" 2>/dev/null || printf "%s" "$1")" && '
            . 'MSYS_NO_PATHCONV=1 openssl req -x509 -newkey rsa:2048 -nodes -days 2 -keyout "$d/key.pem" -out "$d/cert.pem" -subj "$2" 2>/dev/null',
            $this->root . '/' . $folder,
            $subject,
        )->mustRun();
        self::$certificates[$folder . $subject] = [
            'key' => (string) file_get_contents($this->native($folder . '/key.pem')),
            'certificate' => (string) file_get_contents($this->native($folder . '/cert.pem')),
        ];
    }

    /** @param array<string, string> $change */
    private function writeIdentity(array $change): void
    {
        $values = $change + [
            'SIGN_KEY'      => 'key.pem',
            'SIGN_CERT'     => 'cert.pem',
            'SIGN_IDENTITY' => '"' . self::IDENTITY . '"',
            'TEAM_ID'       => self::TEAM,
            'NOTARY_KEY'    => 'notary.json',
        ];
        $text = "# A test identity\n";
        foreach ($values as $key => $value) {
            $text .= "{$key}={$value}\n";
        }
        file_put_contents($this->native('identity/identity.env'), $text);
        file_put_contents($this->native('identity/notary.json'), '{}');
    }

    /** The stand-in app as build-app.sh --app-only packs it, with a version in its name. */
    private function makeApp(): void
    {
        $app = 'app/Tabularr.app';
        $server = $app . '/' . self::SERVER;
        mkdir($this->native($server . '/deploy/macos/server-bundle'), 0o777, true);
        mkdir($this->native($server . '/src'), 0o777, true);
        file_put_contents(
            $this->native($app . '/Contents/Info.plist'),
            "<plist version=\"1.0\">\n<dict>\n    <key>CFBundleIdentifier</key>\n    <string>com.tabularr.tabularr</string>\n"
            . "    <key>CFBundleShortVersionString</key>\n    <string>0.1.0</string>\n    <key>CFBundleVersion</key>\n    <string>10500</string>\n</dict>\n</plist>\n",
        );
        copy(self::repoPath() . '/deploy/macos/server-bundle/Info.plist', $this->native($server . '/deploy/macos/server-bundle/Info.plist'));
        file_put_contents($this->native($server . '/deploy/macos/server-bundle/Tabularr.icns'), 'icns');
        file_put_contents($this->native($server . '/src/a.php'), "<?php\n");
        $this->writeMachO($app . '/Contents/MacOS/Tabularr');
        $this->writeMachO($server . '/runtime/frankenphp/frankenphp');
        $this->writeMachO($server . '/deploy/macos/Tabularr');
        $this->shell('tar -C "$2" -czf "$1" Tabularr.app', $this->root . '/Tabularr-0.1.0.10500-beta.app.tar.gz', $this->root . '/app')->mustRun();
    }

    /**
     * The stand-in Homebrew tarball as deploy/macos/stage-payload.sh packs it, with its one Mach-O
     * file, and the path the script is given.
     */
    private function makeServerTarball(): string
    {
        $server = 'server/tabularr';
        if (!is_dir($this->native($server . '/deploy/macos/server-bundle'))) {
            mkdir($this->native($server . '/deploy/macos/server-bundle'), 0o777, true);
        }
        if (!is_dir($this->native($server . '/src'))) {
            mkdir($this->native($server . '/src'), 0o777, true);
        }
        copy(self::repoPath() . '/deploy/macos/server-bundle/Info.plist', $this->native($server . '/deploy/macos/server-bundle/Info.plist'));
        file_put_contents($this->native($server . '/deploy/macos/server-bundle/Tabularr.icns'), 'icns');
        file_put_contents($this->native($server . '/deploy/macos/Tabularr'), "#!/bin/sh\n");
        file_put_contents($this->native($server . '/src/a.php'), "<?php\n");
        $this->writeMachO($server . '/runtime/frankenphp/frankenphp');
        $tarball = $this->root . '/tabularr-0.1.0.10500-beta-macos-arm64.tar.gz';
        $this->shell('tar -C "$2" -czf "$1" tabularr', $tarball, $this->root . '/server')->mustRun();

        return $tarball;
    }

    /** A 64-bit Mach-O file's magic number, which is all the script reads. */
    private function writeMachO(string $relative): void
    {
        $path = $this->native($relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, "\xcf\xfa\xed\xfe" . str_repeat("\0", 60));
    }

    /** @return list<string> */
    private function recordedCalls(): array
    {
        $path = $this->native('calls');

        return is_file($path) ? array_values(array_filter(explode("\n", (string) file_get_contents($path)))) : [];
    }

    private function shell(string $script, string ...$arguments): Process
    {
        $process = new Process([$this->bash, '-c', $script, $this->bash, ...$arguments]);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /** The folder as bash names it, which is how the script and the fake record paths. */
    private function bashPath(string $folder): string
    {
        $process = new Process([$this->bash, '-c', 'cd "$1" && pwd', $this->bash, $folder]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** A path under the case's folder as PHP opens it. */
    private function native(string $relative): string
    {
        return $this->folder . '/' . $relative;
    }

    private static function repoPath(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3));
    }

    /** The bash to run the script with, or '' when there is none or it lacks a program the script calls. */
    private function findUsableBash(): string
    {
        $bash = self::findBash();
        if ($bash === null) {
            return '';
        }
        $this->bash = $bash;

        return $this->shell('command -v openssl >/dev/null && command -v od >/dev/null')->isSuccessful() ? $bash : '';
    }

    /** bash, which on Windows is Git for Windows' own, never the WSL launcher in System32. */
    private static function findBash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        // <git>/mingw64/libexec/git-core, three levels below the install.
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
