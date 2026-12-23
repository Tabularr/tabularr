<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\AppVersion;
use App\Core\ReleaseFile;
use App\Core\Utils\Cast;
use App\Updates\UpdateManifest;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateSigningKeys;
use AuthenticodeSignature;
use BuilderFiles;
use CaListPin;
use DiskImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReleaseFacts;
use ReleaseHosts;
use ReleaseInputs;
use ReleaseLinks;
use ReleasePost;
use ReleaseWriter;
use SignedFeedFile;
use Site\Releases\Releases;
use Site\View\LayoutView;
use Site\View\SiteUrls;
use Site\View\Templates;
use Symfony\Component\Yaml\Yaml;
use TarFile;
use Tests\Support\Deployment\MadeUpCodeSigning;
use Tests\Support\Deployment\MadeUpDeveloperId;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Updates\ThrowawaySigningKey;
use UnexpectedValueException;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';

/**
 * What `tools/prepare-release.php` refuses, and what it writes for a release it accepts.
 *
 * Every package here is a few bytes with the marks the command reads, so each refusal is one
 * changed mark away from a release that passes.
 */
final class PrepareReleaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPOSITORY = __DIR__ . '/../../..';

    private const string COMMIT = 'abcdef0123456789abcdef0123456789abcdef01';

    private const string VERSION = '0.2.0.12600-beta';

    private const string RECIPE = '{"recipe":1}';

    private const string NOTICES = "Third-party notices for Tabularr\n";

    private static ?string $keys = null;

    private const string HIGHLIGHTS = "---\nversion: 0.2.0-beta\nhighlights:\n  - A new thing\n  - \"Another: new thing\"\n---\n";

    private const string CHANGELOG = <<<'MARKDOWN'
        # Changelog

        ## [Unreleased]

        ## [0.2.0-beta] - 2026-12-01

        The summary,
        on two lines.

        ### Before You Update

        - **Settings — A setting went away.** Its note
          goes on.
          - A further point,
            wrapped too.

        ### Added

        - **UI — A new thing.** Its note.

        ### Fixed

        - **Tasks — A crash is
          `gone`.** Its note.
        - A further bullet.
        - **Internal — A refactor.**

        ### Security

        - **Web — a hole is closed**, and more.

        ## [0.1.0-beta] - 2026-11-01

        Older.
        MARKDOWN;

    private string $folder = '';

    private ?MadeUpCodeSigning $signing = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->createTemporaryDirectory('prepare-release');
        foreach (ReleaseInputs::KINDS as $kind => $magic) {
            $content = match (true) {
                str_starts_with($kind, 'docker-') => self::imageArchive(substr($kind, 7)),
                $kind === 'rpm'                   => self::rpm(),
                $kind === 'windows'               => $this->signedSetup(),
                $kind === 'macos-server'          => self::serverTarball(),
                default                           => $magic . $kind,
            };
            $this->package($kind, $content);
        }
        file_put_contents($this->folder . '/Tabularr-' . self::VERSION . '.dmg', self::diskImage());
        $this->sources('x86_64');
        $this->sources('aarch64');
        foreach (self::builders() as $kind => ['name' => $name]) {
            file_put_contents($this->folder . '/' . $name, 'the ' . $kind);
        }
    }

    public function testACompleteReleaseHasNoProblems(): void
    {
        $inputs = new ReleaseInputs($this->facts(), [$this->folder]);

        self::assertSame([], $inputs->problems);
        self::assertSame(
            [...array_keys(ReleaseInputs::KINDS), ...ReleaseInputs::OTHERS],
            array_keys($inputs->found),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach ([...array_keys(ReleaseInputs::KINDS), ...ReleaseInputs::OTHERS] as $kind) {
            yield $kind => [$kind];
        }
    }

    /** Every platform, both image architectures and both source archives are needed. */
    #[DataProvider('kinds')]
    public function testAMissingKindIsRefused(string $kind): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            $isKind = match ($kind) {
                'macos'           => str_ends_with($file, '.dmg'),
                'sources-x86_64'  => str_ends_with($file, 'x86_64-sources.tar'),
                'sources-aarch64' => str_ends_with($file, 'aarch64-sources.tar'),
                'runtime-windows', 'runtime-macos', 'runtime-sources' => basename($file) === self::builders()[$kind]['name'],
                default           => str_starts_with(basename($file), $kind . '.file'),
            };
            if ($isKind) {
                unlink($file);
            }
        }

        $problems = new ReleaseInputs($this->facts(), [$this->folder])->problems;
        self::assertCount(1, $problems);
        self::assertStringStartsWith($kind . ': there is no', $problems[0]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function wrongRecords(): iterable
    {
        yield 'another version' => [['version' => '0.1.0.12600-beta'], 'deb: deb.file is 0.1.0.12600-beta of commit abcdef012, and the release is 0.2.0.12600-beta of commit abcdef012.'];
        yield 'another commit' => [['commit' => str_repeat('1', 40)], 'deb: deb.file is 0.2.0.12600-beta of commit 111111111, and the release is 0.2.0.12600-beta of commit abcdef012.'];
        yield 'uncommitted changes' => [['clean' => false], 'deb: deb.file was built from a checkout with uncommitted changes.'];
        yield 'no provider keys' => [['provider_keys' => false], 'deb: deb.file was built without the TMDB and TheTVDB project keys.'];
        yield 'a record that does not say' => [['provider_keys' => null], 'deb: deb.file was built without the TMDB and TheTVDB project keys.'];
        yield 'another hash' => [['sha256' => str_repeat('0', 64)], 'deb: deb.file is not the file its build record describes.'];
        yield 'another size' => [['size' => 1], 'deb: deb.file is not the file its build record describes.'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('wrongRecords')]
    public function testAMismatchedPackageIsRefused(array $change, string $problem): void
    {
        $this->package('deb', "!<arch>\ndeb", $change);

        self::assertContains($problem, new ReleaseInputs($this->facts(), [$this->folder])->problems);
        self::assertArrayNotHasKey('deb', new ReleaseInputs($this->facts(), [$this->folder])->found);
    }

    /** A build folder keeps every build, so another release's package beside this one is passed over. */
    public function testAnotherReleasesPackageIsPassedOver(): void
    {
        $other = $this->folder . '/older';
        mkdir($other);
        $this->package('deb', "!<arch>\nolder", ['version' => '0.1.0.1-beta', 'commit' => str_repeat('2', 40)], $other);

        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);

        unlink($this->folder . '/deb.file.build.json');
        self::assertSame(
            ['deb: there is none of 0.2.0.12600-beta, commit abcdef012. Passed over: deb.file is 0.1.0.1-beta of commit 222222222.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
    }

    public function testTwoDifferentPackagesOfOneReleaseAreRefusedAndTwoCopiesAreNot(): void
    {
        $second = $this->folder . '/second';
        mkdir($second);
        $this->package('rpm', self::rpm(), [], $second);
        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);

        $this->package('rpm', self::rpm() . 'other', [], $second);
        self::assertStringContainsString('rpm: two different files', implode(new ReleaseInputs($this->facts(), [$this->folder])->problems));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function unsignedRpms(): iterable
    {
        yield 'as it was built' => [self::rpm(0x3E9), ['signed_by' => null]];
        yield 'signed without its record' => [self::rpm(), ['signed_by' => null]];
        yield 'a record that says it and no signature' => [self::rpm(0x3E9), []];
        yield 'cut off' => ["\xED\xAB\xEE\xDBrpm", []];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unsignedRpms')]
    public function testAnRpmThatIsNotSignedIsRefused(string $rpm, array $change): void
    {
        $this->package('rpm', $rpm, $change);

        self::assertSame(
            ['rpm: rpm.file is not signed. Sign it once with deploy\\repository\\repository.ps1 sign, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder], ['rpm'], true)->problems);
    }

    public function testAFileOfAnotherKindIsRefused(): void
    {
        $this->package('windows', 'not a program');

        self::assertSame(['windows: windows.file is not that kind of file.'], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsignedSetups(): iterable
    {
        $notSigned = 'it is not signed';
        yield 'as ISCC compiles it' => [self::setupProgram(certificate: false), $notSigned];
        yield 'a 32-bit Setup as ISCC compiles it' => [self::setupProgram(certificate: false, magic: 0x10B), $notSigned];
        yield 'a certificate table cut off' => [substr(self::setupProgram(), 0, -40), $notSigned];
        yield 'a certificate of another kind' => [self::setupProgram(type: 1), 'its signature is not an Authenticode signature'];
        yield 'no program header' => ['MZ' . str_repeat("\0", 70), $notSigned];
    }

    /** A Setup that Windows would not show a publisher for is never published, as an unsigned `.rpm` is not. */
    #[DataProvider('unsignedSetups')]
    public function testASetupThatIsNotSignedIsRefused(string $setup, string $reason): void
    {
        $this->package('windows', $setup);

        self::assertSame(
            ['windows: windows.file cannot be published, because ' . $reason . '. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder], ['windows'], true)->problems);
    }

    /** The PowerShell scripts a made-up Setup holds, by their paths below its program folder. */
    private const array SCRIPTS = ['deploy\run-app.ps1', 'deploy\windows\start-app.ps1'];

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unsignedScripts(): iterable
    {
        $none = 'its build record lists no PowerShell script, so nothing shows that the scripts it installs are signed';
        yield 'a record from before the scripts were signed' => [['scripts' => null, 'signed_scripts' => null], $none];
        yield 'an empty list' => [['scripts' => []], $none];
        yield 'a list that is no list of paths' => [['scripts' => 'deploy\run-app.ps1'], $none];
        yield 'one script unsigned' => [['signed_scripts' => ['deploy\run-app.ps1']], '1 of its 2 PowerShell scripts is not signed: deploy\windows\start-app.ps1'];
        yield 'no script signed' => [['signed_scripts' => []], '2 of its 2 PowerShell scripts are not signed: deploy\run-app.ps1, deploy\windows\start-app.ps1'];
        yield 'no list of signed scripts' => [['signed_scripts' => null], '2 of its 2 PowerShell scripts are not signed: deploy\run-app.ps1, deploy\windows\start-app.ps1'];
    }

    /**
     * A signed Setup whose build record does not show every PowerShell script it installs signed is
     * never published, because an antivirus program then judges those scripts by their contents alone.
     *
     * @param array<string, mixed> $change
     */
    #[DataProvider('unsignedScripts')]
    public function testASetupWithAnUnsignedScriptIsRefused(array $change, string $reason): void
    {
        $this->package('windows', $this->signedSetup(), $change);

        self::assertSame(
            ['windows: windows.file cannot be published, because ' . $reason . '. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder], ['windows'], true)->problems, 'A dry run takes a stand-in without its proof.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function setupsSignedElsewhere(): iterable
    {
        $chain = 'its signature does not chain to ' . MadeUpCodeSigning::AUTHORITY . ', the certificate authority '
            . 'deploy/windows/installer/code-signing-issuer.crt pins, so it was not signed through Artifact Signing';
        yield 'by an authority of the same name' => ['impostor', $chain];
        yield 'by a certificate that signed itself' => ['self-signed', $chain];
        yield 'without the intermediate between the publisher and the authority' => ['without-intermediate', $chain];
        yield 'with a signature its certificate did not make' => ['tampered', 'its signature was not made with the certificate it names'];
        yield 'with signed data that cannot be read' => ['unreadable', 'its signature cannot be read'];
        $identity = "its signer's certificate does not carry the identity " . MadeUpCodeSigning::IDENTITY . ' that deploy/windows/installer/code-signing-identity.txt pins, so another customer of Artifact Signing signed it';
        yield 'by another customer of the same authority' => ['other-customer', $identity];
        yield 'by a certificate of the same authority with no identity' => ['no-identity', $identity];
    }

    /**
     * A Setup signed with any certificate but one Artifact Signing issued is never published,
     * because Windows would name another publisher, or none, for the release.
     */
    #[DataProvider('setupsSignedElsewhere')]
    public function testASetupSignedOutsideArtifactSigningIsRefused(string $signer, string $reason): void
    {
        $this->package('windows', $this->signedSetup($signer));

        self::assertSame(
            ['windows: windows.file cannot be published, because ' . $reason . '. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function signaturesThatDoNotHold(): iterable
    {
        $untimestamped = 'its signature carries no timestamp, so it stops being valid three days after signing, when the certificate expires';
        yield 'with no timestamp' => ['untimestamped', '', $untimestamped];
        yield 'with a timestamp beside its signature rather than in it' => ['untimestamped', MadeUpCodeSigning::timestampAttribute('a signature'), $untimestamped];
        yield 'with a timestamp made for another signature' => ['other-timestamp', '', 'its timestamp was made for another signature'];
        yield 'with a digest other than the one it signed' => ['other-content', '', 'the digest its signature carries is not the digest that was signed'];
        $outside = 'its timestamp names a time when the certificate that signed it was not valid';
        yield 'with a timestamp after its certificate expired' => ['late-timestamp', '', $outside];
        yield 'with a timestamp before its certificate was valid' => ['early-timestamp', '', $outside];
        yield 'with a timestamp whose time changed after it was signed' => ['retimed-timestamp', '', 'its timestamp does not hold the signature its timestamping authority made, so the timestamp was changed after it was made'];
        yield 'with a timestamp no timestamping authority signed' => ['unsigned-timestamp', '', 'its timestamp carries no signature of a timestamping authority that can be read'];
        yield 'with a timestamp from a timestamping authority that signed itself' => ['self-signed-timestamp', '', 'its timestamp does not chain to ' . MadeUpCodeSigning::TIMESTAMP_AUTHORITY . ', the timestamping authority deploy/windows/installer/timestamp-issuer.crt pins'];
        yield 'with a timestamp signed by a certificate that is not for timestamping' => ['code-signing-timestamp', '', 'its timestamp was signed with a certificate that is not for timestamping'];
    }

    /**
     * A Setup is published only when its signature holds as Windows reads it: the signer signed the
     * digest the signature carries, and the timestamp is the signer's own, made for that signature.
     */
    #[DataProvider('signaturesThatDoNotHold')]
    public function testASetupWhoseSignatureDoesNotHoldIsRefused(string $signer, string $beside, string $reason): void
    {
        $this->package('windows', $this->signedSetup($signer, $beside));

        self::assertSame(
            ['windows: windows.file cannot be published, because ' . $reason . '. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
    }

    /**
     * A Setup with one byte changed in the part its signature covers is refused, and one whose
     * checksum changed is not, because the checksum is one of the parts Authenticode leaves out.
     */
    public function testASetupChangedAfterSigningIsRefused(): void
    {
        $signed = $this->signedSetup();
        $at = strpos($signed, 'the Setup ISCC compiled');
        self::assertIsInt($at);

        $this->package('windows', substr_replace($signed, 'T', $at, 1));
        self::assertSame(
            ['windows: windows.file cannot be published, because its digest is not the one its signature carries, so the file was changed after it was signed. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );

        $this->package('windows', substr_replace($signed, pack('V', 0x1234), 0x40 + 24 + 64, 4));
        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    /** A publisher's certificate the authority issued itself passes as well as one an intermediate issued. */
    public function testASetupSignedUnderThePinnedAuthorityPasses(): void
    {
        $this->package('windows', $this->signedSetup('direct'));

        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    /** A tag that pins no publisher identity publishes no Setup, rather than one any customer could have signed. */
    public function testATagThatPinsNoIdentityRefusesItsSetup(): void
    {
        $this->package('windows', $this->signedSetup());

        self::assertSame(
            ['windows: windows.file cannot be published, because the tagged commit pins no publisher identity in deploy/windows/installer/code-signing-identity.txt. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(identity: ''), [$this->folder])->problems,
        );
    }

    /** A tag that pins no timestamping authority publishes no Setup, rather than one whose timestamp it cannot check. */
    public function testATagThatPinsNoTimestampingAuthorityRefusesItsSetup(): void
    {
        $this->package('windows', $this->signedSetup());

        self::assertSame(
            ['windows: windows.file cannot be published, because the tagged commit pins no timestamping authority in deploy/windows/installer/timestamp-issuer.crt. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(timestampIssuer: ''), [$this->folder])->problems,
        );
    }

    /**
     * The pinned timestamping authority is Microsoft Public RSA Timestamping CA 2020, which signs the
     * certificates of the authority that timestamps Artifact Signing's signatures and is for
     * timestamping alone.
     */
    public function testTheReleasePinsMicrosoftsTimestampingAuthority(): void
    {
        $certificate = openssl_x509_read((string) file_get_contents(self::REPOSITORY . '/' . AuthenticodeSignature::TIMESTAMP_ISSUER_FILE));
        self::assertNotFalse($certificate);
        $parsed = openssl_x509_parse($certificate);
        self::assertIsArray($parsed);

        self::assertSame('Microsoft Public RSA Timestamping CA 2020', Cast::toStringKeyedArray($parsed['subject'] ?? [])['CN'] ?? null);
        self::assertSame('Time Stamping', Cast::toStringKeyedArray($parsed['extensions'] ?? [])['extendedKeyUsage'] ?? null);
    }

    /** A tag that pins no authority publishes no Setup, rather than one it cannot check. */
    public function testATagThatPinsNoAuthorityRefusesItsSetup(): void
    {
        self::assertSame(
            ['windows: windows.file cannot be published, because the tagged commit pins no certificate authority in deploy/windows/installer/code-signing-issuer.crt. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md "Signing the Windows programs" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(issuer: ''), [$this->folder])->problems,
        );
    }

    /**
     * The pinned authority is Microsoft ID Verified Code Signing PCA 2021, which issues Artifact
     * Signing's intermediates and names no publisher, under Microsoft's identity verification root.
     */
    public function testTheReleasePinsArtifactSigningsAuthority(): void
    {
        $certificate = openssl_x509_read((string) file_get_contents(self::REPOSITORY . '/' . AuthenticodeSignature::ISSUER_FILE));
        self::assertNotFalse($certificate);
        $parsed = openssl_x509_parse($certificate);
        self::assertIsArray($parsed);

        self::assertSame('3d29798cc5d3f0644a7e0dc9cb1cade523ea5ec83b335109b605bfeaa7d5f5c1', openssl_x509_fingerprint($certificate, 'sha256'));
        self::assertSame(['C' => 'US', 'O' => 'Microsoft Corporation', 'CN' => 'Microsoft ID Verified Code Signing PCA 2021'], $parsed['subject']);
        self::assertSame(['C' => 'US', 'O' => 'Microsoft Corporation', 'CN' => 'Microsoft Identity Verification Root Certificate Authority 2020'], $parsed['issuer']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongImages(): iterable
    {
        yield 'the other architecture' => [self::imageArchive('amd64'), 'docker-arm64: docker-arm64.file holds an image for amd64.'];
        yield 'no version label' => [self::imageArchive('arm64', ''), 'docker-arm64: docker-arm64.file holds an image labeled with no version.'];
        yield 'another commit' => [self::imageArchive('arm64', self::VERSION, '1234567'), 'docker-arm64: docker-arm64.file holds an image of another commit.'];
        yield 'no provider keys' => [self::imageArchive('arm64', without: '1'), 'docker-arm64: docker-arm64.file holds an image built without the TMDB and TheTVDB project keys.'];
        yield 'no provider keys label' => [self::imageArchive('arm64', without: null), 'docker-arm64: docker-arm64.file holds an image built without the TMDB and TheTVDB project keys.'];
        yield 'no archive' => ['a file', 'docker-arm64: docker-arm64.file is not an image archive.'];
    }

    #[DataProvider('wrongImages')]
    public function testAnImageOfAnotherBuildIsRefused(string $archive, string $problem): void
    {
        $this->package('docker-arm64', $archive);

        self::assertSame([$problem], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongDiskImages(): iterable
    {
        yield 'unsigned' => [self::diskImage(signature: ''), 'cannot be published, because it is not signed.'];
        yield 'signed ad hoc' => [self::diskImage(signer: null), 'because its signature names no Developer ID Application certificate.'];
        yield 'a blob that only names Developer ID' => [self::diskImage(cms: 'Developer ID Application: A Publisher'), 'because its signature names no Developer ID Application certificate.'];
        yield 'not notarized' => [self::diskImage(ticket: ''), 'because it carries no notarization ticket.'];
        yield 'another build' => [self::diskImage(build: '12599'), 'holds an app of build 12599, commit abcdef012.'];
        yield 'another commit' => [self::diskImage(commit: '123456789'), 'holds an app of build 12600, commit 123456789.'];
        yield 'no stamp' => [self::diskImage(build: ''), 'holds an app of no known build.'];
        yield 'made from another server tarball' => [self::diskImage(server: 'another'), 'was made from another server tarball than macos-server.file.'];
        yield 'not an image' => ['a file', 'is not a disk image.'];
    }

    #[DataProvider('wrongDiskImages')]
    public function testAMacImageThatCannotBePublishedIsRefused(string $image, string $problem): void
    {
        file_put_contents($this->folder . '/Tabularr-' . self::VERSION . '.dmg', $image);

        $problems = new ReleaseInputs($this->facts(), [$this->folder])->problems;
        self::assertCount(1, $problems);
        self::assertStringStartsWith('macos: Tabularr-', $problems[0]);
        self::assertStringContainsString($problem, $problems[0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsignedServerTarballs(): iterable
    {
        $bundle = 'tabularr/deploy/macos/server-bundle/Tabularr.app/Contents/MacOS/frankenphp';
        yield 'not signed' => [self::serverTarball(frankenphp: self::machO(signature: false)), 'tabularr/runtime/frankenphp/frankenphp is not signed'];
        yield 'signed ad hoc' => [self::serverTarball(frankenphp: self::machO(signer: null, team: null, flags: 0x10002)), 'tabularr/runtime/frankenphp/frankenphp is signed ad hoc, with no Developer ID Application certificate'];
        yield 'a blob that only names Developer ID' => [self::serverTarball(frankenphp: self::machO(cms: 'Developer ID Application: A Publisher')), 'tabularr/runtime/frankenphp/frankenphp carries no Developer ID Application certificate'];
        yield 'a certificate of another authority' => [self::serverTarball(frankenphp: self::machO(cms: MadeUpDeveloperId::cms('ABCDE12345', authority: 'Made-up Certification Authority'))), 'tabularr/runtime/frankenphp/frankenphp carries no Developer ID Application certificate'];
        yield 'a code directory of another team than its certificate' => [self::serverTarball(bundle: self::machO(signer: 'ZZZZZ99999')), $bundle . ' names the Team ID ABCDE12345, but its certificate is of ZZZZZ99999'];
        yield 'no Team ID' => [self::serverTarball(bundle: self::machO(team: null)), $bundle . ' carries no Team ID'];
        yield 'no hardened runtime' => [self::serverTarball(bundle: self::machO(flags: 0)), $bundle . ' is not signed with the hardened runtime'];
        yield 'no server bundle' => [self::serverTarball(bundle: ''), 'it carries no ' . $bundle];
        yield 'an unsealed bundle' => [self::serverTarball(sealed: false), 'its server bundle carries no seal, _CodeSignature/CodeResources'];
        yield 'two teams' => [self::serverTarball(bundle: self::machO(team: 'ZZZZZ99999', signer: 'ZZZZZ99999')), 'its frankenphp and its server bundle carry two Team IDs'];
        yield 'not a Mach-O file' => [self::serverTarball(frankenphp: 'a script'), 'tabularr/runtime/frankenphp/frankenphp is not a 64-bit Mach-O file'];
        yield 'not gzip' => ["\x1F\x8Bmacos-server", 'it carries no tabularr/runtime/frankenphp/frankenphp'];
    }

    /**
     * The Mac window opens only a Server signed with Tabularr's Developer ID, so the tarball
     * Homebrew installs is refused unless its frankenphp and its sealed server bundle carry a
     * Developer ID signature of one team with the hardened runtime.
     */
    #[DataProvider('unsignedServerTarballs')]
    public function testAMacServerTarballThatIsNotSignedIsRefused(string $tarball, string $reason): void
    {
        $this->package('macos-server', $tarball);

        self::assertSame(
            ["macos-server: macos-server.file cannot be published, because {$reason}. Build it again with TABULARR_SIGNING_IDENTITY naming the signing file, as docs/PACKAGING.md \"Developer ID signing\" describes, and prepare the release again."],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
    }

    /**
     * The Mac window trusts the Server by the team of its own signature, so a tarball signed by one
     * team, but not by the team that signed the disk image, would give Homebrew a Server the
     * release's window refuses.
     */
    public function testAMacServerTarballOfAnotherTeamThanTheDiskImageIsRefused(): void
    {
        $tarball = self::serverTarball(frankenphp: self::machO(team: 'ZZZZZ99999', signer: 'ZZZZZ99999'), bundle: self::machO(team: 'ZZZZZ99999', signer: 'ZZZZZ99999'));
        $this->package('macos-server', $tarball);
        file_put_contents($this->folder . '/Tabularr-' . self::VERSION . '.dmg', self::diskImage(server: $tarball));

        self::assertSame(
            ['macos: Tabularr-' . self::VERSION . '.dmg is signed by the team ABCDE12345 and macos-server.file by the team ZZZZZ99999, so the Mac window of this release would refuse the Server that Homebrew installs. Build both with TABULARR_SIGNING_IDENTITY naming the one signing file, as docs/PACKAGING.md "Developer ID signing" describes, and prepare the release again.'],
            new ReleaseInputs($this->facts(), [$this->folder])->problems,
        );
    }

    /**
     * Some signers write the CMS blob's outer sequence with an indefinite length, as Docker's
     * Developer ID signature has it, and its certificate is read the same.
     */
    public function testACmsBlobWithAnIndefiniteLengthIsRead(): void
    {
        $definite = MadeUpDeveloperId::cms('ABCDE12345');
        $length = 2 + (ord($definite[1]) & 0x7F);
        $indefinite = "\x30\x80" . substr($definite, $length) . "\0\0";
        $tarball = self::serverTarball(frankenphp: self::machO(cms: $indefinite), bundle: self::machO(cms: $indefinite));
        $this->package('macos-server', $tarball);
        file_put_contents($this->folder . '/Tabularr-' . self::VERSION . '.dmg', self::diskImage(cms: $indefinite, server: $tarball));

        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    /** A signature past the first 64 KiB of the file is read as well as one inside it. */
    public function testAMacServerTarballSignedFarIntoTheFilePasses(): void
    {
        $this->package('macos-server', self::serverTarball(frankenphp: self::machO(at: 200_000)));
        file_put_contents($this->folder . '/Tabularr-' . self::VERSION . '.dmg', self::diskImage(server: self::serverTarball(frankenphp: self::machO(at: 200_000))));

        self::assertSame([], new ReleaseInputs($this->facts(), [$this->folder])->problems);
    }

    public function testADiskImagesStampIsReadAcrossItsBlocks(): void
    {
        $file = $this->folder . '/split.dmg';
        file_put_contents($file, self::diskImage(split: true));

        self::assertSame(['build' => '12600', 'commit' => 'abcdef012', 'server' => hash('sha256', self::serverTarball())], DiskImage::open($file)?->stamp());
    }

    /**
     * The image in the fixture is one `deploy/macos/assemble-app.sh --signed-app` made on the build
     * rig, around an app that holds only the two files the stamp is read from. Its blocks have to be
     * of a kind the tool unpacks, and libdmg-hfsplus packs with bzip2, which PHP reads only with an
     * extension of its own, unless it is asked for zlib.
     */
    public function testTheStampOfAnImageMadeOnTheBuildRigIsRead(): void
    {
        self::assertSame(
            ['build' => '12600', 'commit' => 'abcdef012', 'server' => str_repeat('5e', 32)],
            DiskImage::open(self::REPOSITORY . '/tests/Fixtures/DiskImage/made-on-the-build-rig.dmg')?->stamp(),
        );
        self::assertStringContainsString('dmg --compression zlib build ', (string) file_get_contents(self::REPOSITORY . '/deploy/macos/assemble-app.sh'), 'The rig packs an image as it packed the one in the fixture.');
    }

    /** The sources that ship must be of the runtime the release pins. */
    public function testSourcesOfAnotherRecipeAndAPendingRuntimeAreRefused(): void
    {
        $this->sources('x86_64', '{"recipe":0}');

        self::assertSame(
            ['sources-x86_64: frankenphp-linux-x86_64-sources.tar is the sources of another runtime recipe.', 'sources-aarch64: deploy/frankenphp.json pins no linux-aarch64 runtime yet.'],
            new ReleaseInputs($this->facts(['linux-x86_64' => 'a', 'linux-aarch64' => '']), [$this->folder])->problems,
        );
    }

    /** An interrupted copy keeps its first entries, so the recipe alone proves nothing. */
    public function testSourcesThatAreCutOffDamagedOrTwiceAreRefused(): void
    {
        $file = $this->folder . '/frankenphp-linux-x86_64-sources.tar';
        $whole = (string) file_get_contents($file);
        $damaged = substr_replace($whole, 'x', 100, 1);
        foreach (['no end' => substr($whole, 0, -1024), 'half an end' => substr($whole, 0, -512), 'inside an entry' => substr($whole, 0, -1100), 'damaged' => $damaged] as $case => $content) {
            file_put_contents($file, $content);
            self::assertSame(['sources-x86_64: frankenphp-linux-x86_64-sources.tar is cut off or damaged.'], new ReleaseInputs($this->facts(), [$this->folder])->problems, $case);
        }

        file_put_contents($file, $whole);
        mkdir($this->folder . '/other');
        file_put_contents($this->folder . '/other/frankenphp-linux-x86_64-sources.tar', $whole . str_repeat("\0", 512));
        $problems = new ReleaseInputs($this->facts(), [$this->folder])->problems;
        self::assertCount(1, $problems);
        self::assertStringStartsWith('sources-x86_64: two different files are of this release: ', $problems[0]);
    }

    /** A file of the right name that is not the pinned one is refused by both checksums, and a pinned copy beside it is taken. */
    public function testABuildersFileOtherThanThePinnedOneIsRefused(): void
    {
        $file = $this->folder . '/frankenphp-9.9.9-windows-x86_64.zip';
        file_put_contents($file, 'replaced upstream');

        $problems = new ReleaseInputs($this->facts(), [$this->folder])->problems;
        self::assertCount(1, $problems);
        self::assertStringStartsWith('runtime-windows: ', $problems[0]);
        self::assertStringEndsWith('is not the pinned file. Expected SHA-256 ' . hash('sha256', 'the runtime-windows') . ', actual ' . hash('sha256', 'replaced upstream') . '.', $problems[0]);

        // The build caches are read, because that is where a build keeps the file.
        mkdir($this->folder . '/build-cache');
        file_put_contents($this->folder . '/build-cache/' . basename($file), 'the runtime-windows');
        $inputs = new ReleaseInputs($this->facts(), [$this->folder]);
        self::assertSame([], $inputs->problems);
        self::assertSame(hash('sha256', 'the runtime-windows'), $inputs->found['runtime-windows']->sha256);
    }

    /** A tag that pins no runtime, or carries no license texts, has nothing to publish. */
    public function testAReleaseWithoutThePinsOrTheLicensesIsRefused(): void
    {
        self::assertSame(
            ['runtime-windows: the tagged commit pins none.', 'runtime-macos: the tagged commit pins none.', 'runtime-sources: the tagged commit pins none.'],
            new ReleaseInputs($this->facts(builders: []), [$this->folder])->problems,
        );
        self::assertSame(
            ['The tagged commit carries no THIRD-PARTY-NOTICES.txt, which holds the licenses of the files a release hands out.'],
            new ReleaseInputs($this->facts(notices: ''), [$this->folder])->problems,
        );
    }

    /** The pins come from the two files the builds and the sources archive are held to. */
    public function testTheBuildersFilesAreTheOnesThePinsName(): void
    {
        $pinned = BuilderFiles::pinned(
            (string) file_get_contents(self::REPOSITORY . '/deploy/frankenphp.json'),
            (string) file_get_contents(self::REPOSITORY . '/' . BuilderFiles::SOURCES),
        );
        self::assertSame(BuilderFiles::REQUIRED, array_slice(array_keys($pinned), 0, 3));
        self::assertSame([], array_diff(array_keys($pinned), array_keys(BuilderFiles::ORIGINS)));
        // A macOS pin that waits for a Mac's build names no file, so a release made from it lacks the
        // macOS runtime and its sources and is refused until the pin lands.
        $pins = json_decode((string) file_get_contents(self::REPOSITORY . '/deploy/frankenphp.json'), true);
        self::assertIsArray($pins);
        $waiting = is_array($pins['macos'] ?? null) && isset($pins['macos']['pending']) ? ['runtime-macos', 'sources-macos'] : [];
        foreach ($pinned as $kind => $file) {
            self::assertSame(in_array($kind, $waiting, true), $file['sha256'] === '', $kind);
        }
        self::assertCount(count($pinned), array_unique(array_column($pinned, 'name')));

        foreach (['', '{}', '{"windows":{"sha256":"' . str_repeat('a', 64) . '"}}', '{"windows":{"published_as":"../x","sha256":"' . str_repeat('a', 64) . '"}}', '{"windows":{"published_as":"frankenphp-1.zip","sha256":"a"}}'] as $pins) {
            self::assertSame('', BuilderFiles::pinned($pins, '')['runtime-windows']['sha256'], $pins);
        }
    }

    /** A macOS runtime of this project brings its own sources, beside the archive of the Windows runtime's sources. */
    public function testAMacRuntimeOfThisProjectBringsItsOwnSources(): void
    {
        $hash = static fn(string $letter): string => str_repeat($letter, 64);
        $pins = json_encode([
            'windows' => ['published_as' => 'frankenphp-9-windows.zip', 'sha256' => $hash('a')],
            'macos'   => ['build' => 'deploy/macos/frankenphp-build.json', 'published_as' => 'frankenphp-9-tabularr-mac-arm64', 'sha256' => $hash('b'), 'sources' => 'frankenphp-mac-arm64-sources.tar', 'sources_sha256' => $hash('c')],
        ], JSON_THROW_ON_ERROR);
        $pinned = BuilderFiles::pinned($pins, (string) file_get_contents(self::REPOSITORY . '/' . BuilderFiles::SOURCES));

        self::assertSame(['runtime-windows', 'runtime-macos', 'runtime-sources', 'sources-macos'], array_keys($pinned));
        self::assertSame(['name' => 'frankenphp-9-tabularr-mac-arm64', 'sha256' => $hash('b')], $pinned['runtime-macos']);
        self::assertMatchesRegularExpression('/^frankenphp-[0-9.]+-windows-sources\.tar$/', $pinned['runtime-sources']['name']);
        self::assertSame(['name' => 'frankenphp-mac-arm64-sources.tar', 'sha256' => $hash('c')], $pinned['sources-macos']);
        self::assertSame('Sources of the Windows runtime', BuilderFiles::system('runtime-sources'));

        $builders = [...self::builders(), 'sources-macos' => ['name' => 'frankenphp-mac-arm64-sources.tar', 'sha256' => hash('sha256', 'its sources')]];
        self::assertSame(
            ['sources-macos: there is no frankenphp-mac-arm64-sources.tar. deploy/macos/build-frankenphp.sh writes it beside the runtime it builds.'],
            new ReleaseInputs($this->facts(builders: $builders), [$this->folder])->problems,
        );
        file_put_contents($this->folder . '/frankenphp-mac-arm64-sources.tar', 'its sources');
        $inputs = new ReleaseInputs($this->facts(builders: $builders), [$this->folder]);
        self::assertSame([], $inputs->problems);
        self::assertArrayHasKey('frankenphp-mac-arm64-sources.tar', new ReleaseWriter($this->facts(builders: $builders), $inputs->found, '2026-12-01', false)->files());
        self::assertStringContainsString('| Sources of the macOS runtime | [frankenphp-mac-arm64-sources.tar](', ReleasePost::text($this->facts(builders: $builders), self::CHANGELOG, self::HIGHLIGHTS, image: true));
    }

    /** A dry run takes a stand-in without its proof, and still needs a file. */
    public function testAStandInIsTakenWithoutItsProof(): void
    {
        $this->package('docker-arm64', self::imageArchive('arm64', 'x', 'y'), ['version' => '0.0.1.1-beta', 'commit' => str_repeat('3', 40), 'clean' => false]);
        rename($this->folder . '/Tabularr-' . self::VERSION . '.dmg', $this->folder . '/stand-in.dmg');
        file_put_contents($this->folder . '/stand-in.dmg', self::diskImage(signature: ''));
        $this->sources('aarch64', 'another');
        file_put_contents($this->folder . '/frankenphp-9.9.9-mac-arm64', 'another');
        $facts = $this->facts(['linux-x86_64' => 'a', 'linux-aarch64' => '']);

        self::assertSame([], new ReleaseInputs($facts, [$this->folder], ['docker-arm64', 'macos', 'sources-aarch64', 'runtime-macos'])->problems);
        self::assertCount(5, new ReleaseInputs($facts, [$this->folder])->problems);
        self::assertSame(['/nowhere is not a folder.'], array_slice(new ReleaseInputs($facts, ['/nowhere'])->problems, 0, 1));
    }

    /** The upload folder holds the public names and the sums, and nothing else. */
    public function testTheFilesToUploadAreExactlyTheRelease(): void
    {
        $out = $this->written();
        $names = array_values(array_diff((array) scandir($out . '/upload'), ['.', '..']));
        sort($names);
        $expected = array_map(static fn(ReleaseFile $file): string => $file->fileName(self::VERSION), ReleaseFile::cases());
        $expected = [...$expected, ...array_column(self::builders(), 'name'), BuilderFiles::NOTICES, ReleaseFile::CHECKSUMS];
        sort($expected);
        self::assertSame(self::NOTICES, file_get_contents($out . '/upload/' . BuilderFiles::NOTICES));
        self::assertSame(
            ['image' => 'ghcr.io/tabularr/tabularr', 'release' => '0.2.0-beta', 'version' => self::VERSION],
            json_decode((string) file_get_contents($out . '/' . ReleaseWriter::IMAGE), true),
        );

        self::assertSame($expected, $names);
        $sums = (string) file_get_contents($out . '/upload/' . ReleaseFile::CHECKSUMS);
        foreach (array_diff($names, [ReleaseFile::CHECKSUMS]) as $name) {
            self::assertStringContainsString(hash_file('sha256', $out . '/upload/' . $name) . '  ' . $name . "\n", $sums);
        }
        $steps = (string) file_get_contents($out . '/STEPS.md');
        $order = array_map(static fn(string $step): int|false => strpos($steps, $step), [
            'imagetools create -t ghcr.io/tabularr/tabularr:0.2.0-beta ghcr.io',
            'deploy\release-signing\signing.ps1 sign -Release <this folder> -ImageDigest sha256:',
            'Create the release on GitHub',
            'imagetools create -t ghcr.io/tabularr/tabularr:latest ghcr.io/tabularr/tabularr:0.2.0-beta',
            'deploy\repository\repository.ps1 build -Version ' . str_replace('-', '~', self::VERSION) . ' -Release <this folder>',
            'Copy `site/` over',
        ]);
        $sorted = $order;
        sort($sorted);
        self::assertNotContains(false, $order);
        self::assertSame($sorted, $order, 'The release is signed after its image has a digest and before anything is offered.');
        self::assertStringNotContainsString("\r", $steps);
        self::assertStringNotContainsString('dry run', (string) file_get_contents($out . '/STEPS.md'));
        self::assertSame('The post.', file_get_contents($out . '/' . ReleasePost::FILE));
        // The title writes the version as the release is named, as the websites do.
        self::assertStringContainsString('with the title `Tabularr 0.2.0-beta` and the text of `POST.md`', (string) file_get_contents($out . '/STEPS.md'));
    }

    /** openSUSE's steps import the key from the host, which an empty address says is not there. */
    public function testAReleaseWaitsForThePackageRepository(): void
    {
        foreach (["repository: ''\n", "version: 1\n", "repository: http://packages.tabularr.com\n", "# repository: https://packages.tabularr.com\n"] as $without) {
            self::assertStringContainsString('names no package repository', (string) ReleaseWriter::repositoryProblem($without), $without);
        }
        foreach (['https://packages.tabularr.com', "'https://packages.tabularr.com'"] as $address) {
            self::assertNull(ReleaseWriter::repositoryProblem("version: 1\nrepository: {$address}\n"));
        }
    }

    public function testADryRunNamesItsFolderSoNobodyUploadsIt(): void
    {
        $out = $this->written(true);

        self::assertDirectoryDoesNotExist($out . '/upload');
        self::assertFileExists($out . '/DRY-RUN-do-not-upload/' . ReleaseFile::Deb->fileName(self::VERSION));
        self::assertStringContainsString('This is a dry run', (string) file_get_contents($out . '/STEPS.md'));
    }

    /** The list to sign is one the app reads, with the other channels kept and no time of its own. */
    public function testTheListToSignIsOneTheAppReads(): void
    {
        $out = $this->written(feed: self::served('{"schema":1,"issued":"2026-11-01T00:00:00Z","channels":{"stable":{"version":"0.1.0"}}}'));
        self::assertFileDoesNotExist($out . '/site/' . ReleaseWriter::FEED, 'An unsigned feed would be copied to the website.');
        $list = (string) file_get_contents($out . '/' . ReleaseWriter::PAYLOAD);
        self::assertStringContainsString('"issued": ""', $list);
        $result = new UpdateManifestParser()->parse($list);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $manifest = $result->getValue();

        self::assertInstanceOf(UpdateManifest::class, $manifest);
        self::assertSame(['stable', 'beta'], $manifest->channels());
        $release = $manifest->forChannel('beta');
        self::assertSame([self::VERSION, '2026-12-01', AppVersion::REPOSITORY_URL . '/releases/tag/v0.2.0-beta'], [$release?->version, $release?->releasedOn, $release?->notesUrl]);
        self::assertSame(['windows', 'macos', 'deb', 'rpm', 'arch'], array_keys($release->files ?? []));
        $windows = $release?->file(ReleaseFile::Windows);
        self::assertNotNull($windows);
        self::assertSame(AppVersion::REPOSITORY_URL . '/releases/download/v0.2.0-beta/Tabularr.0.2.0.12600-beta.windows-x64-setup.exe', $windows->url);
        self::assertSame(hash_file('sha256', $out . '/upload/Tabularr.0.2.0.12600-beta.windows-x64-setup.exe'), $windows->sha256);
    }

    public function testAStableReleaseReachesAnOlderPreReleaseChannel(): void
    {
        $stable = new ReleaseFacts('1.0.0', '1.0.0.13000', self::COMMIT, 'stable', self::RECIPE, []);
        $writer = new ReleaseWriter($stable, new ReleaseInputs($this->facts(), [$this->folder])->found, '2026-12-01', false);
        $feed = static function (string $beta) use ($writer): array {
            $written = $writer->feed(self::served('{"schema":1,"channels":{"beta":{"version":"' . $beta . '"}}}'));
            $manifest = new UpdateManifestParser()->parse($written)->getValue();
            self::assertInstanceOf(UpdateManifest::class, $manifest);

            return [$manifest->forChannel('beta')?->version, $manifest->forChannel('stable')?->version];
        };

        self::assertSame(['1.0.0.13000', '1.0.0.13000'], $feed('0.9.0.12900-beta'));
        self::assertSame(['1.1.0.13100-beta', '1.0.0.13000'], $feed('1.1.0.13100-beta'));
    }

    /** The release carries what each released version asks before an update, which the app shows before it installs. */
    public function testTheFeedCarriesWhatEachVersionAsksBeforeYouUpdate(): void
    {
        $writer = new ReleaseWriter($this->facts(), new ReleaseInputs($this->facts(), [$this->folder])->found, '2026-12-01', false, [
            '0.1.0-beta' => ['Sign in again after the update.'],
            '0.2.0-beta' => ['Change your scripts first.'],
        ]);
        $manifest = new UpdateManifestParser()->parse($writer->feed(self::served('{"schema":1,"channels":{}}')))->getValue();

        self::assertInstanceOf(UpdateManifest::class, $manifest);
        self::assertSame(
            ['0.1.0-beta' => ['Sign in again after the update.'], '0.2.0-beta' => ['Change your scripts first.']],
            $manifest->forChannel('beta')?->beforeYouUpdate,
        );
    }

    /** Each released version's Before You Update titles are read from CHANGELOG.md, oldest first, and Unreleased is left out. */
    public function testBeforeYouUpdateIsReadFromEachReleasedVersion(): void
    {
        $changelog = "# Changelog\n\n## [Unreleased]\n\n### Before You Update\n\n- **Tasks — Not released yet.** Text.\n\n"
            . "## [0.2.0-beta] - 2026-12-12\n\nThe second beta.\n\n### Before You Update\n\n- **Library — Shorten Long Filenames is now Shorten Long Paths,\n  and it keeps characters.** Set it again.\n\n### Fixed\n\n- **UI — A fix.** Text.\n\n"
            . "## [0.1.5-beta] - 2026-12-08\n\nA fix.\n\n### Fixed\n\n- **UI — Nothing to do.** Text.\n\n"
            . "## [0.1.0-beta] - 2026-12-03\n\nThe first beta.\n\n### Before You Update\n\n- **Security — you sign in once more.** Text.\n";

        self::assertSame(
            ['0.1.0-beta' => ['You sign in once more.'], '0.2.0-beta' => ['Shorten Long Filenames is now Shorten Long Paths, and it keeps characters.']],
            ReleasePost::beforeYouUpdate($changelog),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableFeeds(): iterable
    {
        yield 'a merge conflict' => ['<<<<<<< HEAD'];
        yield 'a list with no envelope' => ['{"schema":1,"channels":{}}'];
        yield 'another schema' => [self::served('{"schema":2,"channels":{}}')];
        yield 'no channels' => [self::served('{"schema":1}')];
    }

    #[DataProvider('unreadableFeeds')]
    public function testAFeedThatCannotBeReadIsNotReplaced(string $feed): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->written(feed: $feed);
    }

    /** A withdrawal is a new list with the earlier releases, because an install refuses the older feed itself. */
    public function testAWithdrawalWritesTheEarlierListToSign(): void
    {
        $out = $this->createTemporaryDirectory('withdrawn-release');
        $earlier = self::served('{"schema":1,"issued":"2026-11-01T00:00:00Z","channels":{"beta":{"version":"0.1.0.1-beta"}}}');
        ReleaseWriter::withdraw($out, $earlier, "version: x\n");

        self::assertSame(
            ['schema' => 1, 'issued' => '', 'channels' => ['beta' => ['version' => '0.1.0.1-beta']]],
            json_decode((string) file_get_contents($out . '/' . ReleaseWriter::PAYLOAD), true),
        );
        self::assertSame("version: x\n", file_get_contents($out . '/site/' . ReleaseWriter::DOWNLOADS));
        self::assertDirectoryDoesNotExist($out . '/upload');
        ReleaseWriter::withdraw($out, self::served('{"schema":1,"channels":{}}'), "version: x\n");
        self::assertStringContainsString('"channels": {}', (string) file_get_contents($out . '/' . ReleaseWriter::PAYLOAD));

        $this->expectException(\UnexpectedValueException::class);
        ReleaseWriter::withdraw($out, '', "version: x\n");
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongKeys(): iterable
    {
        $key = new ThrowawaySigningKey(SignedFeedFile::IDENTITY)->line();
        yield 'none' => ["# a comment\n", 'The tagged commit carries 0 signing keys, and a release carries two.'];
        yield 'no spare' => [$key . "\n", 'The tagged commit carries 1 signing keys, and a release carries two.'];
        yield 'a throwaway key' => [$key . "\n" . new ThrowawaySigningKey('lab')->line() . "\n", 'The tagged commit carries a signing key that is not a release key.'];
        yield 'text that is no key' => [$key . "\nssh-rsa AAAA releases@tabularr.com\n", 'The tagged commit carries a signing key that is not a release key.'];
    }

    /** No release is prepared with keys nobody could sign its feed with, and a dry run may be. */
    #[DataProvider('wrongKeys')]
    public function testAReleaseWithoutTheReleaseKeysIsRefused(string $keys, string $problem): void
    {
        $facts = new ReleaseFacts('0.2.0-beta', self::VERSION, self::COMMIT, 'beta', self::RECIPE, ['linux-x86_64' => 'a', 'linux-aarch64' => 'b'], $keys, '', self::builders(), self::NOTICES, $this->signing()->authority, MadeUpCodeSigning::IDENTITY, $this->signing()->timestampAuthority);

        self::assertSame([$problem], new ReleaseInputs($facts, [$this->folder])->problems);
        self::assertSame([], new ReleaseInputs($facts, [$this->folder], [], true)->problems);
    }

    /** YAML reads a bare 1.0 as a number, and the website takes only text. */
    public function testAStableReleasesDownloadPageStaysValid(): void
    {
        $facts = new ReleaseFacts('1.0.0', '1.0.0.13000', self::COMMIT, 'stable', self::RECIPE, []);
        $yaml = new ReleaseWriter($facts, new ReleaseInputs($this->facts(), [$this->folder])->found, '2026-12-01', false)
            ->downloads((string) file_get_contents(self::REPOSITORY . '/site/content/releases.yaml'));
        $releases = Releases::from(Yaml::parse($yaml));

        self::assertInstanceOf(Releases::class, $releases, is_array($releases) ? implode("\n", $releases) : '');
        self::assertSame(['1.0.0', '1.0.0'], [$releases->version, $releases->label]);
    }

    /**
     * The three websites go live together, so every release keeps both addresses in the file and
     * its steps upload the preset website and the feedback website before the website.
     */
    public function testTheStepsUploadEveryWebsiteAndTheFileKeepsBothAddresses(): void
    {
        $yaml = (string) file_get_contents(self::REPOSITORY . '/site/content/releases.yaml');
        $feed = (string) file_get_contents(self::REPOSITORY . '/site/public/updates.json');
        $formula = (string) file_get_contents(self::REPOSITORY . '/deploy/homebrew/tabularr.rb');
        $writer = new ReleaseWriter($this->facts(), new ReleaseInputs($this->facts(), [$this->folder])->found, '2026-12-01', false);
        $out = $this->createTemporaryDirectory('steps');
        $writer->write($out, $feed, $yaml, $formula, 'A post.');
        $steps = (string) file_get_contents($out . '/STEPS.md');

        foreach (["\npresets: ''\n", "\npresets: https://presets.tabularr.com\n"] as $presets) {
            foreach (["\nfeedback: ''\n", "\nfeedback: https://feedback.tabularr.com\n"] as $feedback) {
                $before = (string) preg_replace(['/\npresets:.*\n/', '/\nfeedback:.*\n/'], [$presets, $feedback], $yaml);
                $after = $writer->downloads($before);
                self::assertStringContainsString("\npresets: https://presets.tabularr.com\n", $after);
                self::assertStringContainsString("\nfeedback: https://feedback.tabularr.com\n", $after);
            }
        }
        self::assertStringContainsString('7. Upload the preset website and the feedback website', $steps);
        self::assertStringContainsString("php tools/upload-website.php presets\nphp tools/upload-website.php feedback", $steps);
        self::assertStringNotContainsString('If `feedback`', $steps);
        self::assertStringContainsString('php tools/prepare-release.php verify --hosts', $steps);
        self::assertStringContainsString("\n9. Install once on each platform", $steps);
        self::assertStringNotContainsString('no-presets', (string) file_get_contents(self::REPOSITORY . '/tools/prepare-release.php'));
    }

    public function testTwoHostsOfOneReleasePassAndEachDifferenceIsNamed(): void
    {
        /**
         * @param array<string, string> $changed
         * @return callable(string): array{status: int, sha256: string, size: int, body: string, error: string}
         */
        $fetch = static fn(array $changed): callable => static function (string $url) use ($changed): array {
            $body = Cast::toString($changed[$url] ?? match ($url) {
                'https://tabularr.com/about'                              => self::sitePage(SiteUrls::MAIN),
                'https://presets.tabularr.com/?q=nothing-by-this-name'    => self::sitePage(SiteUrls::PRESETS),
                'https://feedback.tabularr.com/sent'                      => self::sitePage(SiteUrls::FEEDBACK),
                default                                                   => basename($url),
            });

            return ['status' => $body === '' ? 503 : 200, 'sha256' => hash('sha256', $body), 'size' => strlen($body), 'body' => $body, 'error' => ''];
        };

        self::assertSame([], ReleaseHosts::check('0.2.0-beta', $fetch([])));
        self::assertSame(
            ['https://presets.tabularr.com was not drawn by Tabularr 0.3.0-beta.'],
            ReleaseHosts::check('0.3.0-beta', $fetch([])),
        );
        self::assertSame(
            ['/assets/site.css differs between the two hosts.'],
            ReleaseHosts::check('0.2.0-beta', $fetch(['https://presets.tabularr.com/assets/site.css' => 'older'])),
        );
        self::assertSame(
            ['The header and the footer differ between the two hosts. Build both from the same commit and upload them again.'],
            ReleaseHosts::check('0.2.0-beta', $fetch(['https://tabularr.com/about' => str_replace('>Changelog<', '>Changes<', self::sitePage(SiteUrls::MAIN))])),
        );
        self::assertSame(
            ['The header and the footer differ between the two hosts. Build both from the same commit and upload them again.', 'https://tabularr.com does not link to the preset website.'],
            ReleaseHosts::check('0.2.0-beta', $fetch(['https://tabularr.com/about' => self::sitePage(SiteUrls::MAIN, false)])),
        );
        self::assertSame(
            ['https://presets.tabularr.com/?q=nothing-by-this-name answered HTTP 503.'],
            ReleaseHosts::check('0.2.0-beta', $fetch(['https://presets.tabularr.com/?q=nothing-by-this-name' => ''])),
        );

        self::assertSame([], ReleaseHosts::check('0.2.0-beta', $fetch([]), true));
        self::assertSame(
            ['The header and the footer of the feedback website differ. Build it from the same commit and upload it again.', '/assets/site.js of the feedback website differs.'],
            ReleaseHosts::check('0.2.0-beta', $fetch(['https://feedback.tabularr.com/sent' => self::sitePage(SiteUrls::FEEDBACK, false), 'https://feedback.tabularr.com/assets/site.js' => 'older']), true),
        );
        self::assertSame([], ReleaseHosts::check('0.2.0-beta', $fetch(['https://feedback.tabularr.com/sent' => ''])), 'A feedback website that is not up is not asked.');
        self::assertSame(['https://feedback.tabularr.com/sent answered HTTP 503.'], ReleaseHosts::check('0.2.0-beta', $fetch(['https://feedback.tabularr.com/sent' => '']), true));
    }

    /**
     * `verify --hosts` reads each address a person is told to fetch in the install steps, as the download
     * page shows them, so a key or a repository file the host does not serve stops the check.
     */
    public function testVerifyHostsReadsEveryAddressTheDownloadStepsName(): void
    {
        $data = Yaml::parseFile(self::REPOSITORY . '/site/content/releases.yaml');
        self::assertIsArray($data);
        $addresses = static function (string $repository) use ($data): array {
            $releases = Releases::from(['repository' => $repository] + $data);
            self::assertInstanceOf(Releases::class, $releases);

            return ReleaseHosts::stepAddresses($releases->platforms);
        };
        $live = $addresses('https://packages.tabularr.com');

        self::assertSame(['Fedora and Rocky', 'openSUSE'], $live['https://packages.tabularr.com/tabularr.asc'] ?? null);
        self::assertSame(['openSUSE'], $live['https://packages.tabularr.com/tabularr-opensuse.repo'] ?? null);
        self::assertSame(['Debian and Ubuntu'], $live['https://packages.tabularr.com/tabularr.gpg'] ?? null);
        self::assertSame([], array_filter(array_keys($addresses('')), static fn(string $address): bool => str_starts_with($address, 'https://packages.tabularr.com')), 'The steps name no address of the repository until it is up.');

        $fetch = static function (string $url): array {
            $body = match ($url) {
                'https://tabularr.com/about'                           => self::sitePage(SiteUrls::MAIN),
                'https://presets.tabularr.com/?q=nothing-by-this-name' => self::sitePage(SiteUrls::PRESETS),
                'https://packages.tabularr.com/tabularr.asc'           => '',
                default                                                => basename($url),
            };

            return ['status' => $body === '' ? 404 : 200, 'sha256' => hash('sha256', $body), 'size' => strlen($body), 'body' => $body, 'error' => ''];
        };
        self::assertSame(
            ['https://packages.tabularr.com/tabularr.asc, which the download steps for Fedora and Rocky and openSUSE name, answered HTTP 404.'],
            ReleaseHosts::check('0.2.0-beta', $fetch, false, $live),
        );
        self::assertStringContainsString('ReleaseHosts::stepAddresses($releases->platforms)', (string) file_get_contents(self::REPOSITORY . '/tools/prepare-release.php'));
    }

    private static function sitePage(string $here, bool $presets = true): string
    {
        return (new Templates(self::REPOSITORY . '/site/templates'))->render('layout', new LayoutView('A page', '', '', '', 'drawn by Tabularr 0.2.0-beta itself', ['guides'], new SiteUrls($here), $presets));
    }

    /** The download page's file stays valid and keeps its steps, the second time as the first. */
    public function testTheDownloadPagesFileIsWrittenInPlace(): void
    {
        $current = (string) file_get_contents(self::REPOSITORY . '/site/content/releases.yaml');
        $out = $this->written();
        $yaml = (string) file_get_contents($out . '/site/content/releases.yaml');
        $releases = Releases::from(Yaml::parse($yaml));

        self::assertInstanceOf(Releases::class, $releases, is_array($releases) ? implode("\n", $releases) : '');
        self::assertSame(['0.2.0-beta', '0.2.0-beta', AppVersion::REPOSITORY_URL . '/releases/download/v0.2.0-beta/SHA256SUMS'], [$releases->version, $releases->label, $releases->checksums]);
        $names = [];
        foreach ($releases->platforms as $platform) {
            $names[$platform->id] = $platform->files === [] ? $platform->image : $platform->files[0]->name;
        }
        self::assertSame([
            'windows'  => 'Tabularr.0.2.0.12600-beta.windows-x64-setup.exe',
            'macos'    => 'Tabularr.0.2.0.12600-beta.macos-arm64.dmg',
            'deb'      => 'Tabularr.0.2.0.12600-beta.amd64.deb',
            'rpm'      => 'Tabularr.0.2.0.12600-beta.x86_64.rpm',
            'opensuse' => 'Tabularr.0.2.0.12600-beta.x86_64.rpm',
            'arch'     => 'Tabularr.0.2.0.12600-beta.x86_64.pkg.tar.zst',
            'docker' => 'ghcr.io/tabularr/tabularr:latest',
        ], $names);
        self::assertSame(substr_count($current, "\n  - id: "), substr_count($yaml, "\n  - id: "));
        self::assertStringContainsString('sudo apt install ./{file:deb}', $yaml);

        $inputs = new ReleaseInputs($this->facts(), [$this->folder]);
        self::assertSame($yaml, new ReleaseWriter($this->facts(), $inputs->found, '2026-12-01', false)->downloads($yaml));
    }

    public function testTheFormulaPinsTheMacServer(): void
    {
        $formula = (string) file_get_contents($this->written() . '/tap/tabularr.rb');

        self::assertStringContainsString('url "' . AppVersion::REPOSITORY_URL . '/releases/download/v0.2.0-beta/Tabularr.0.2.0.12600-beta.macos-arm64-server.tar.gz"', $formula);
        self::assertStringContainsString('version "' . self::VERSION . '"', $formula);
        self::assertStringContainsString('sha256 "' . hash('sha256', self::serverTarball()) . '"', $formula);
    }

    /**
     * The formula passes the two style points `brew audit` named on 2026-12-03: its dependencies
     * stand in the order of their names, the `macos:` one included, and no line but the address of
     * the tarball, which the audit allows, is longer than Homebrew's 118 characters.
     */
    public function testTheFormulaPassesBrewAuditsOrderAndLineLength(): void
    {
        $formula = (string) file_get_contents($this->written() . '/tap/tabularr.rb');

        preg_match_all('/^  depends_on (?:"([^"]+)"|(\w+): :\w+)$/m', $formula, $matches, PREG_SET_ORDER);
        // A quoted name leaves group 2 out, and a `macos:` one leaves group 1 empty.
        $names = array_map(static fn(array $match): string => $match[2] ?? ($match[1] ?? ''), $matches);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        self::assertContains('macos', $names);
        self::assertSame($sorted, $names, 'brew audit wants the depends_on lines in the order of their names.');

        foreach (explode("\n", $formula) as $number => $line) {
            if (preg_match('~^\s*url "https://~', $line) !== 1) {
                self::assertLessThanOrEqual(118, strlen($line), 'Line ' . ($number + 1) . ' of the formula is longer than brew audit allows.');
            }
        }
    }

    /** Each thing the website names is fetched, and a different file or a missing one is named. */
    public function testEveryPublishedLinkIsCompared(): void
    {
        $out = $this->written();
        $links = ReleaseLinks::of(
            self::served((string) file_get_contents($out . '/' . ReleaseWriter::PAYLOAD)),
            Yaml::parseFile($out . '/site/content/releases.yaml'),
        );
        self::assertCount(5, $links['files']);
        $key = new ThrowawaySigningKey();
        $keys = new UpdateSigningKeys([new ThrowawaySigningKey()->public, $key->public]);
        $digest = "image ghcr.io/tabularr/tabularr\nrelease 0.2.0-beta\nversion " . self::VERSION . "\ndigest sha256:" . str_repeat('a', 64) . "\n";
        foreach ([ReleaseFile::CHECKSUMS => (string) file_get_contents($out . '/upload/' . ReleaseFile::CHECKSUMS), ReleaseFile::IMAGE_DIGEST => $digest] as $name => $content) {
            file_put_contents($out . '/upload/' . $name, $content);
            file_put_contents($out . '/upload/' . $name . ReleaseFile::SIGNATURE, $key->armored($content));
        }

        $serve = static function (string $url) use ($out): array {
            $file = $out . '/upload/' . basename($url);
            $body = is_file($file) ? (string) file_get_contents($file) : 'a page';

            return ['status' => 200, 'sha256' => hash('sha256', $body), 'size' => strlen($body), 'body' => $body, 'error' => ''];
        };
        self::assertSame([], ReleaseLinks::check($links, $serve, $keys));
        self::assertCount(2, ReleaseLinks::check($links, $serve, new UpdateSigningKeys([new ThrowawaySigningKey()->public])));
        foreach (['release 0.1.0-beta' => 'release 0.2.0-beta', 'version 0.2.0.1-beta' => 'version ' . self::VERSION, 'image ghcr.io/other/tabularr' => 'image ghcr.io/tabularr/tabularr', 'digest sha256:a' => 'digest sha256:' . str_repeat('a', 64)] as $other => $right) {
            $changed = str_replace($right, $other, $digest);
            file_put_contents($out . '/upload/' . ReleaseFile::IMAGE_DIGEST, $changed);
            file_put_contents($out . '/upload/' . ReleaseFile::IMAGE_DIGEST . ReleaseFile::SIGNATURE, $key->armored($changed));
            self::assertSame(
                [dirname($links['checksums']) . '/' . ReleaseFile::IMAGE_DIGEST . " does not name this release's image, version, and digest."],
                ReleaseLinks::check($links, $serve, $keys),
                $other,
            );
        }

        // The checksums also name what no page does, and each of those is fetched too.
        foreach (['frankenphp-9.9.9-windows-x86_64.zip' => 'another file: SHA-256 ' . hash('sha256', 'other'), BuilderFiles::NOTICES => 'answered HTTP 404', ReleaseFile::SourcesX64->fileName(self::VERSION) => 'answered no route'] as $name => $said) {
            $changed = static fn(string $url): array => basename($url) !== $name ? $serve($url) : match (true) {
                str_contains($said, '404')      => ['status' => 404, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => ''],
                str_contains($said, 'no route') => ['status' => 0, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => 'no route'],
                default                         => ['status' => 200, 'sha256' => hash('sha256', 'other'), 'size' => 5, 'body' => 'other', 'error' => ''],
            };
            $problems = ReleaseLinks::check($links, $changed, $keys);
            self::assertCount(2, $problems, 'One of the two is the digest, which an earlier case left changed.');
            self::assertStringContainsString($name . ' ' . ($said === 'answered HTTP 404' || $said === 'answered no route' ? $said : 'is ' . $said), implode("\n", $problems));
        }

        $broken = static function (string $url) use ($serve): array {
            return match (basename($url)) {
                'Tabularr.0.2.0.12600-beta.amd64.deb' => ['status' => 404, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => ''],
                'Tabularr.0.2.0.12600-beta.x86_64.rpm' => ['status' => 0, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => 'no route'],
                'Tabularr.0.2.0.12600-beta.macos-arm64.dmg' => ['status' => 200, 'sha256' => str_repeat('0', 64), 'size' => 3, 'body' => '', 'error' => ''],
                'SHA256SUMS'   => ['status' => 200, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => ''],
                default        => $serve($url),
            };
        };
        $problems = implode("\n", ReleaseLinks::check($links, $broken, $keys));
        self::assertStringContainsString('amd64.deb answered HTTP 404.', $problems);
        self::assertStringContainsString('x86_64.rpm answered no route.', $problems);
        self::assertStringContainsString('macos-arm64.dmg is another file: 3 bytes', $problems);
        self::assertStringContainsString('SHA256SUMS does not list Tabularr.0.2.0.12600-beta.amd64.deb as published.', $problems);

        self::assertStringContainsString('SHA256SUMS is not signed with a release key.', $problems);

        self::assertSame(['Neither the feed nor the download page names a file.'], ReleaseLinks::of(self::served('{"schema":1,"channels":{}}'), [])['problems']);
        self::assertSame(
            ['https://x/a has two sizes or hashes.', 'A file has no URL, SHA-256 or size.'],
            ReleaseLinks::of(self::served('{"schema":1,"channels":{"beta":{"files":{"deb":{"url":"https://x/a","sha256":"1","size":1}}}}}'), ['platforms' => [['files' => [['url' => 'https://x/a', 'sha256' => '2', 'size' => 1], ['url' => 'https://x/b']]]]])['problems'],
        );
    }

    /** The release is the tag's commit, with the build number git counts there. */
    public function testTheReleasesFactsComeFromItsTag(): void
    {
        $answers = [
            'rev-parse --verify --quiet v0.2.0-beta^{commit}' => self::COMMIT . "\n",
            'show ' . self::COMMIT . ':src/Core/AppVersion.php' => "public const string VERSION = '0.2.0';\npublic const string CHANNEL = 'beta';\n",
            'show ' . self::COMMIT . ':deploy/build-number-base' => "100\n",
            '--no-replace-objects rev-list --count ' . self::COMMIT => "12500\n",
            'show ' . self::COMMIT . ':deploy/frankenphp.json' => '{"linux-x86_64":{"sha256":"abc"},"linux-aarch64":{"pending":"later"},"macos":{"published_as":"frankenphp-1-mac","sha256":"' . str_repeat('b', 64) . '"}}',
            'show ' . self::COMMIT . ':deploy/notices/runtime-sources.json' => '{"archive":{"name":"frankenphp-1-sources.tar","sha256":"' . str_repeat('c', 64) . '"}}',
            'show ' . self::COMMIT . ':THIRD-PARTY-NOTICES.txt' => 'the licenses',
            'show ' . self::COMMIT . ':deploy/linux/frankenphp-build.json' => self::RECIPE,
            'show ' . self::COMMIT . ':src/Updates/release-signing-keys.txt' => 'the keys',
            'show ' . self::COMMIT . ':deploy/windows/installer/cacert.json' => 'the list',
            'show ' . self::COMMIT . ':deploy/windows/installer/code-signing-issuer.crt' => 'the issuer',
            'show ' . self::COMMIT . ':deploy/windows/installer/code-signing-identity.txt' => 'the identity',
            'show ' . self::COMMIT . ':deploy/windows/installer/timestamp-issuer.crt' => 'the timestamping authority',
        ];
        /** @param list<string> $arguments */
        $git = static fn(array $arguments): ?string => $answers[implode(' ', array_filter($arguments, is_string(...)))] ?? null;
        $facts = ReleaseFacts::fromGit('0.2.0-beta', $git);

        self::assertInstanceOf(ReleaseFacts::class, $facts, is_string($facts) ? $facts : '');
        self::assertSame([self::VERSION, self::COMMIT, 'beta', 'Tabularr 0.2.0-beta', self::RECIPE, ['linux-x86_64' => 'abc', 'linux-aarch64' => ''], 'the keys', 'the list'], [$facts->version, $facts->commit, $facts->channel, $facts->title(), $facts->recipe, $facts->runtimes, $facts->keys, $facts->caList]);
        self::assertSame(
            ['runtime-windows' => ['name' => '', 'sha256' => ''], 'runtime-macos' => ['name' => 'frankenphp-1-mac', 'sha256' => str_repeat('b', 64)], 'runtime-sources' => ['name' => 'frankenphp-1-sources.tar', 'sha256' => str_repeat('c', 64)]],
            $facts->builders,
        );
        self::assertSame('the licenses', $facts->notices);
        self::assertSame('the issuer', $facts->codeSigningIssuer);
        self::assertSame('the identity', $facts->codeSigningIdentity);
        self::assertSame('the timestamping authority', $facts->timestampIssuer);
        self::assertSame('The tag v0.3.0-beta does not exist.', ReleaseFacts::fromGit('0.3.0-beta', $git));
        self::assertSame('0.2.0.5-beta is not a release, such as 0.1.0-beta. It carries no build number.', ReleaseFacts::fromGit('0.2.0.5-beta', $git));
        /** @param list<string> $arguments */
        $other = static fn(array $arguments): ?string => $arguments[0] === 'rev-parse' ? self::COMMIT : $git($arguments);
        self::assertSame('The tag v0.3.0-beta names a commit whose AppVersion says 0.2.0-beta.', ReleaseFacts::fromGit('0.3.0-beta', $other));
    }

    /** @return iterable<string, array{string, string, string|null, 3?: array{body: string, error: string}}> */
    public static function certificateLists(): iterable
    {
        $pin = static fn(mixed $date, string $sha256 = '', mixed $days = 90): string => json_encode(['date' => $date, 'sha256' => $sha256 !== '' ? $sha256 : str_repeat('a', 64), 'release_days' => $days], JSON_THROW_ON_ERROR);
        $none = 'windows: the tagged commit pins no certificate list in deploy/windows/installer/cacert.json.';
        yield 'of the day' => [$pin('2026-11-05'), '2026-11-05', null];
        yield '90 days old' => [$pin('2026-11-05'), '2027-02-03', null];
        $old = 'windows: the certificate list of 2026-11-05 is 91 days old, and a release takes one past 90 days only when curl.se has no newer one. ';
        $page = static fn(string ...$dates): array => ['body' => implode("\n", array_map(static fn(string $date): string => '<a href="/ca/cacert-' . $date . '.pem">' . $date . '</a>', $dates)), 'error' => ''];
        yield '91 days old, and the newest there is' => [$pin('2026-11-05'), '2027-02-04', null, $page('2026-11-05', '2026-10-20', '2026-09-25')];
        yield 'two years old, and the newest there is' => [$pin('2024-11-05'), '2026-11-05', null, $page('2024-11-05')];
        yield '91 days old, with a newer one' => [$pin('2026-11-05'), '2027-02-04', $old . 'It has the one of 2027-01-20. ' . CaListPin::REFRESH, $page('2027-01-20', '2026-11-05')];
        yield '91 days old, with a newer one named last' => [$pin('2026-11-05'), '2027-02-04', $old . 'It has the one of 2027-01-20. ' . CaListPin::REFRESH, $page('2026-11-05', '2027-01-20')];
        $again = $old . 'https://curl.se/docs/caextract.html could not be read, so run this again when it answers';
        yield '91 days old, with no answer' => [$pin('2026-11-05'), '2027-02-04', $again . ': status 503.', ['body' => '', 'error' => 'status 503']];
        yield '91 days old, with a page of no lists' => [$pin('2026-11-05'), '2027-02-04', $again . ', because it does not name that list.', ['body' => '<p>Moved.</p>', 'error' => '']];
        yield '91 days old, with a page of older lists alone' => [$pin('2026-11-05'), '2027-02-04', $again . ', because it does not name that list.', $page('2026-10-20')];
        yield 'of a later day' => [$pin('2026-11-06'), '2026-11-05', 'windows: the certificate list is dated 2026-11-06, after 2026-11-05. ' . CaListPin::REFRESH];
        yield 'no pin' => ['', '2026-11-05', $none];
        yield 'no date' => [$pin(null), '2026-11-05', $none];
        yield 'no hash' => [$pin('2026-11-05', 'a'), '2026-11-05', $none];
        yield 'no limit' => [$pin('2026-11-05', days: null), '2026-11-05', $none];
    }

    /**
     * The release command alone refuses an old certificate list, and says how to pin a newer one. An old
     * list with no newer one is shipped, and curl.se is asked only about an old one.
     *
     * @param array{body: string, error: string}|null $page
     */
    #[DataProvider('certificateLists')]
    public function testAReleaseShipsARecentCertificateListOrTheNewestThereIs(string $pin, string $day, ?string $problem, ?array $page = null): void
    {
        $asked = 0;
        $read = static function () use ($page, &$asked): array {
            $asked++;

            return $page ?? ['body' => '', 'error' => 'not asked'];
        };

        self::assertSame($problem, CaListPin::releaseProblem($pin, $day, $read));
        self::assertSame($page === null ? 0 : 1, $asked);
        self::assertStringContainsString('https://curl.se/docs/caextract.html', CaListPin::REFRESH);
        self::assertStringContainsString('python deploy/windows/installer/pin-cacert.py <its date>', CaListPin::REFRESH);
    }

    /** The date of the release cannot be set back to make the list younger, and a withdrawal asks for none. */
    public function testOnlyThePreparingCommandAsksForTheListsAge(): void
    {
        $command = (string) file_get_contents(self::REPOSITORY . '/tools/prepare-release.php');
        $call = "CaListPin::releaseProblem(\$facts->caList, max(\$date, gmdate('Y-m-d')), static fn(): array => certificate_list_page(\$caBundle->path))";

        self::assertSame(1, substr_count($command, 'CaListPin::releaseProblem('));
        self::assertIsInt(strpos($command, $call));
        self::assertGreaterThan(strpos($command, "\nif (\$withdraw) {"), strpos($command, $call));
        self::assertLessThan(strpos($command, 'This release cannot be prepared:'), strpos($command, $call));
    }

    /** The post holds the release's own block, with the wrapped lines joined and the other blocks left out. */
    public function testTheReleasePostIsTheReleasesOwnBlock(): void
    {
        $post = ReleasePost::text($this->facts(), self::CHANGELOG, self::HIGHLIGHTS, image: true);
        $address = 'https://github.com/tabularr/tabularr/releases/download/v0.2.0-beta/';
        $deb = ReleaseFile::Deb->fileName(self::VERSION);

        self::assertStringStartsWith(
            "The summary, on two lines.\n\n## Before You Update\n\n"
            . "Make a backup on Settings → Backups first. You cannot go back to an earlier version without one.\n\n"
            . "- **Settings — A setting went away.** Its note goes on.\n  - A further point, wrapped too.\n\n"
            . "## Highlights\n\n- A new thing\n- Another: new thing\n\n"
            . "## Fixes\n\n- A crash is `gone`.\n- A hole is closed\n\n"
            . "[Every change in this version](https://tabularr.com/changelog/0.2.0-beta)\n\n"
            . "## Downloads\n\n| System | File |\n|---|---|\n| Windows | [",
            $post,
        );
        self::assertStringContainsString("| Debian and Ubuntu | [{$deb}]({$address}{$deb}) |\n", $post);
        self::assertStringContainsString("| Windows runtime, to build the packages | [frankenphp-9.9.9-windows-x86_64.zip]({$address}frankenphp-9.9.9-windows-x86_64.zip) |\n", $post);
        self::assertStringContainsString("| Licenses of what these files hold | [THIRD-PARTY-NOTICES.txt]({$address}THIRD-PARTY-NOTICES.txt) |\n", $post);
        self::assertSame(count(ReleaseFile::cases()) + count(self::builders()) + 1, substr_count($post, $address));
        $arch = ReleaseFile::Arch->fileName(self::VERSION);
        self::assertStringContainsString(
            "| Arch Linux | [{$arch}]({$address}{$arch}) |\n"
            . "| Docker and Podman | [ghcr.io/tabularr/tabularr:0.2.0-beta](https://tabularr.com/guides/getting-started/install-with-docker) |\n"
            . '| macOS, as Homebrew installs it | [',
            $post,
        );
        self::assertStringContainsString("## Checksums\n\nEach file's SHA-256 is in `SHA256SUMS`. The container image is not a file, so `SHA256SUMS` does not list it.\n", $post);
        self::assertStringEndsWith(
            "Keep backups of anything you cannot replace.\n\n"
            . "**Full Changelog**: https://github.com/tabularr/tabularr/compare/v0.1.0-beta...v0.2.0-beta\n",
            $post,
        );
        self::assertStringNotContainsString('Older', $post);
        self::assertStringNotContainsString('A refactor', $post);
    }

    /** The template in docs/VERSIONING.md and the post agree on every fixed line. */
    public function testTheReleasePostFollowsItsTemplate(): void
    {
        $doc = (string) file_get_contents(self::REPOSITORY . '/docs/VERSIONING.md');
        self::assertSame(1, preg_match('/^## The release post\n.*?^```markdown\n(.*?)^```$/ms', $doc, $template));
        $flat = static fn(string $text): string => (string) preg_replace('/\s+/', ' ', str_replace(['0.2.0-beta', '0.1.0-beta'], ['<version>', '<previous version>'], $text));
        $post = $flat(ReleasePost::text($this->facts(), self::CHANGELOG, self::HIGHLIGHTS, image: true));
        $fixed = array_filter(
            explode("\n\n", trim($template[1] ?? '')),
            static fn(string $part): bool => preg_match('/^(?:- )?<|^\| System/', $part) !== 1,
        );
        self::assertGreaterThan(8, count($fixed));
        foreach ($fixed as $part) {
            self::assertStringContainsString($flat($part), $post);
        }
    }

    /** GitHub refuses a longer post, so a long list of fixes gives way to the link, and nothing else does. */
    public function testAPostPastGitHubsLimitLeavesItsFixesOut(): void
    {
        $entry = '- **Tasks — ' . str_repeat('A long title ', 8) . "stays.** Its note.\n";
        $changelog = static fn(string $summary, int $fixes): string => "## [0.2.0-beta] - 2026-12-01\n\n{$summary}\n\n### Fixed\n\n" . str_repeat($entry, $fixes);

        $kept = ReleasePost::text($this->facts(), $changelog('The summary.', 1000), self::HIGHLIGHTS, image: true);
        self::assertSame(1000, substr_count($kept, "\n- A long title "));
        self::assertLessThanOrEqual(ReleasePost::LONGEST, strlen($kept));

        $short = ReleasePost::text($this->facts(), $changelog('The summary.', 1300), self::HIGHLIGHTS, image: true);
        self::assertStringNotContainsString('## Fixes', $short);
        self::assertStringNotContainsString('A long title', $short);
        self::assertStringContainsString("## Highlights\n\n- A new thing", $short);
        self::assertStringContainsString('[Every change in this version](https://tabularr.com/changelog/0.2.0-beta)', $short);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('and GitHub takes 125000 characters.');
        ReleasePost::text($this->facts(), $changelog(str_repeat('word ', 30_000), 1), self::HIGHLIGHTS, image: true);
    }

    public function testAReleasePostWithNothingToFixOrDoLeavesThoseOut(): void
    {
        $post = ReleasePost::text($this->facts(), "## [0.2.0-beta] - 2026-12-01\n\nThe summary.\n\n### Added\n\n- **UI — A new thing.**\n", "---\nhighlights: []\n---\n", image: true);

        self::assertStringContainsString("without one.\n\n[Every change", $post);
        self::assertStringNotContainsString('Full Changelog', $post, 'The first release has no release before it to compare with.');
    }

    /** A release that pushes no container image has no row for one, and its checksums name only the files. */
    public function testAReleaseWithoutTheImageHasNoRowForIt(): void
    {
        $post = ReleasePost::text($this->facts(), self::CHANGELOG, self::HIGHLIGHTS, image: false);

        self::assertStringNotContainsString('Docker and Podman', $post);
        self::assertStringNotContainsString('ghcr.io', $post);
        self::assertStringContainsString("## Checksums\n\nEach file's SHA-256 is in `SHA256SUMS`.\n", $post);
    }

    /** The comparison starts at the newest dated release below this one, whatever lies between. */
    public function testTheFullChangelogComparesWithTheReleaseBefore(): void
    {
        $changelog = "## [Unreleased]\n\n## [0.3.0-beta] - 2027-01-02\n\nThe summary.\n\n"
            . "## [0.2.1-beta] - 2026-12-20\n\nEarlier.\n\n## [0.2.0-beta] - 2026-12-01\n\nOlder.\n";
        $facts = new ReleaseFacts('0.3.0-beta', '0.3.0.1-beta', str_repeat('a', 40), 'beta', '{}', []);

        self::assertStringEndsWith(
            "\n\n**Full Changelog**: https://github.com/tabularr/tabularr/compare/v0.2.1-beta...v0.3.0-beta\n",
            ReleasePost::text($facts, $changelog, "---\nhighlights: []\n---\n", image: true),
        );
    }

    #[DataProvider('incompletePosts')]
    public function testAReleaseWithNoPostIsRefused(string $changelog, string $highlights, string $problem): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($problem);

        ReleasePost::text($this->facts(), $changelog, $highlights, image: true);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function incompletePosts(): iterable
    {
        yield 'no block' => ["## [Unreleased]\n\n### Added\n", self::HIGHLIGHTS, 'CHANGELOG.md has no dated heading for 0.2.0-beta.'];
        yield 'no summary' => ["## [0.2.0-beta] - 2026-12-01\n\n### Added\n", self::HIGHLIGHTS, 'CHANGELOG.md has no summary under the heading of 0.2.0-beta.'];
        yield 'no highlights file' => [self::CHANGELOG, '', 'site/content/changelog/0.2.0-beta.md is missing, or lists no highlights.'];
        yield 'broken highlights' => [self::CHANGELOG, "---\nhighlights: [\n---\n", 'site/content/changelog/0.2.0-beta.md is not valid:'];
    }

    public function testAStableReleaseAndAPatchReadAsTheyAre(): void
    {
        self::assertSame('Tabularr 1.0.0', new ReleaseFacts('1.0.0', '1.0.0.1', '', 'stable', '', [])->title());
        self::assertSame('Tabularr 0.1.2-beta', new ReleaseFacts('0.1.2-beta', '0.1.2.1-beta', '', 'beta', '', [])->title());
    }

    public function testATarsMissingEntryIsNull(): void
    {
        self::assertNull(TarFile::read($this->folder . '/deb.file', 'manifest.json'));
        self::assertNull(TarFile::read($this->folder . '/nothing.tar', 'manifest.json'));
    }

    /**
     * @param array<string, string> $runtimes
     * @param array<string, array{name: string, sha256: string}>|null $builders
     */
    private function facts(array $runtimes = ['linux-x86_64' => 'a', 'linux-aarch64' => 'b'], ?array $builders = null, string $notices = self::NOTICES, ?string $issuer = null, string $identity = MadeUpCodeSigning::IDENTITY . "
", ?string $timestampIssuer = null): ReleaseFacts
    {
        return new ReleaseFacts('0.2.0-beta', self::VERSION, self::COMMIT, 'beta', self::RECIPE, $runtimes, self::keys(), '', $builders ?? self::builders(), $notices, $issuer ?? $this->signing()->authority, $identity, $timestampIssuer ?? $this->signing()->timestampAuthority);
    }

    /** @return array<string, array{name: string, sha256: string}> */
    private static function builders(): array
    {
        $pin = static fn(string $kind, string $name): array => ['name' => $name, 'sha256' => hash('sha256', 'the ' . $kind)];

        return [
            'runtime-windows' => $pin('runtime-windows', 'frankenphp-9.9.9-windows-x86_64.zip'),
            'runtime-macos'   => $pin('runtime-macos', 'frankenphp-9.9.9-mac-arm64'),
            'runtime-sources' => $pin('runtime-sources', 'frankenphp-9.9.9-windows-sources.tar'),
        ];
    }

    /** The made-up authority and its certificates, made once per test. */
    private function signing(): MadeUpCodeSigning
    {
        return $this->signing ??= new MadeUpCodeSigning($this->createTemporaryDirectory('made-up-code-signing'));
    }

    /** Two keys under the release keys' name, made once. */
    private static function keys(): string
    {
        return self::$keys ??= "# The keys\n" . new ThrowawaySigningKey(SignedFeedFile::IDENTITY)->line() . "\n" . new ThrowawaySigningKey(SignedFeedFile::IDENTITY)->line() . "\n";
    }

    /** The document the website serves for a release list. */
    private static function served(string $list): string
    {
        return json_encode(['payload' => base64_encode($list), 'signatures' => []], JSON_THROW_ON_ERROR);
    }

    private function written(bool $dryRun = false, ?string $feed = null): string
    {
        $feed ??= self::served('{"schema":1,"channels":{}}');
        $inputs = new ReleaseInputs($this->facts(), [$this->folder]);
        self::assertSame([], $inputs->problems);
        $out = $this->createTemporaryDirectory('prepared-release');
        new ReleaseWriter($this->facts(), $inputs->found, '2026-12-01', $dryRun)->write(
            $out,
            $feed,
            (string) file_get_contents(self::REPOSITORY . '/site/content/releases.yaml'),
            (string) file_get_contents(self::REPOSITORY . '/deploy/homebrew/tabularr.rb'),
            'The post.',
        );

        return $out;
    }

    /** @param array<string, mixed> $change */
    private function package(string $kind, string $content, array $change = [], ?string $folder = null): void
    {
        $file = ($folder ?? $this->folder) . '/' . $kind . '.file';
        file_put_contents($file, $content);
        file_put_contents($file . '.build.json', json_encode([
            'kind' => $kind, 'version' => self::VERSION, 'commit' => self::COMMIT, 'clean' => true, 'provider_keys' => true,
            'sha256' => hash('sha256', $content), 'size' => strlen($content), ...($kind === 'rpm' ? ['signed_by' => 'a key'] : []),
            ...($kind === 'windows' ? ['scripts' => self::SCRIPTS, 'signed_scripts' => self::SCRIPTS] : []), ...$change,
        ], JSON_THROW_ON_ERROR));
    }

    /** An `.rpm` as far as its signature header, whose one entry has the given tag. 268 is an RSA signature. */
    private static function rpm(int $tag = 268): string
    {
        return "\xED\xAB\xEE\xDB" . str_repeat("\0", 92) . "\x8E\xAD\xE8\x01" . pack('NNN', 0, 1, 16) . pack('NNNN', $tag, 7, 0, 16) . str_repeat('s', 16);
    }

    /** A program file `$signer` signed, as {@see MadeUpCodeSigning::signature()} names them, with `$beside` after the signed data. */
    private function signedSetup(string $signer = 'publisher', string $beside = ''): string
    {
        return self::setupProgram(sign: fn(string $digest): string => $this->signing()->signature($signer, $digest), beside: $beside);
    }

    /**
     * A program file as far as the marks a release reads: the PE header, the data directory entry of
     * the certificate table, and the table at the end of the file. `$sign` makes the signed data from
     * the program's Authenticode digest in SHA-256, and without it the table holds only the object
     * identifier of PKCS #7 signed data. `$beside` follows the signed data in the table.
     *
     * @param (\Closure(string): string)|null $sign
     */
    private static function setupProgram(int $type = 2, int $magic = 0x20B, bool $certificate = true, ?\Closure $sign = null, string $beside = ''): string
    {
        $optional = 0x40 + 24;
        $checksum = $optional + 64;
        $directory = $optional + ($magic === 0x20B ? 144 : 128);
        $header = 'MZ' . str_repeat("\0", 0x3A) . pack('V', 0x40) . "PE\0\0" . pack('v', 0x8664) . str_repeat("\0", 18) . pack('v', $magic);
        $body = str_pad($header, 0x200, "\0") . 'the Setup ISCC compiled';
        if (!$certificate) {
            return $body;
        }
        $signed = str_pad($body, (strlen($body) + 7) & ~7, "\0");
        // The digest leaves out the checksum, the directory entry of the certificate table, and the table.
        $digest = hash('sha256', substr($signed, 0, $checksum) . substr($signed, $checksum + 4, $directory - $checksum - 4) . substr($signed, $directory + 8), true);
        $blob = ($sign === null ? "\x30\x82\x01\x00\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07\x02" . str_repeat('c', 40) : $sign($digest)) . $beside;
        $table = pack('Vvv', 8 + strlen($blob), 0x0200, $type) . $blob;

        return substr_replace($signed . $table, pack('VV', strlen($signed), strlen($table)), $directory, 8);
    }

    private function sources(string $architecture, string $recipe = self::RECIPE): void
    {
        $name = "frankenphp-linux-{$architecture}-sources";
        file_put_contents($this->folder . '/' . $name . '.tar', self::tar([$name . '/SOURCES.json' => '{}', $name . '/recipe/deploy/linux/frankenphp-build.json' => $recipe]));
    }

    private static function imageArchive(string $architecture, string $version = self::VERSION, string $revision = 'abcdef012', ?string $without = ''): string
    {
        return self::tar([
            'layer.tar'     => str_repeat('x', 700),
            'manifest.json' => '[{"Config":"blobs/config.json"}]',
            'blobs/config.json' => json_encode(['architecture' => $architecture, 'config' => ['Labels' => [
                'org.opencontainers.image.version' => $version, 'org.opencontainers.image.revision' => $revision,
                ...($without === null ? [] : ['com.tabularr.without-provider-keys' => $without]),
            ]]], JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * The macOS server tarball as deploy/macos/sign-app.sh --server leaves it, gzip compressed, with
     * its frankenphp, the server bundle's executable, and the bundle's seal.
     */
    private static function serverTarball(?string $frankenphp = null, ?string $bundle = null, bool $sealed = true): string
    {
        $app = 'tabularr/deploy/macos/server-bundle/Tabularr.app/Contents';
        $entries = [
            'tabularr/src/a.php'                     => "<?php\n",
            'tabularr/runtime/frankenphp/frankenphp' => $frankenphp ?? self::machO(),
            $app . '/Info.plist'                     => '<plist/>',
        ];
        if ($bundle !== '') {
            $entries[$app . '/MacOS/frankenphp'] = $bundle ?? self::machO();
        }
        if ($sealed) {
            $entries[$app . '/_CodeSignature/CodeResources'] = '<plist/>';
        }

        return (string) gzencode(self::tar($entries));
    }

    /**
     * A 64-bit Mach-O file with one load command, LC_CODE_SIGNATURE, whose signature at `$at`
     * holds a code directory with `$flags` and `$team`, and a CMS blob with a made-up Developer ID
     * certificate of `$signer`, which an ad-hoc signature, with `$signer` null, leaves empty. `$cms`
     * gives the blob's bytes instead.
     */
    private static function machO(?string $team = 'ABCDE12345', ?string $signer = 'ABCDE12345', ?string $cms = null, int $flags = 0x10000, bool $signature = true, int $at = 4096): string
    {
        $certificate = $cms ?? ($signer === null ? '' : MadeUpDeveloperId::cms($signer));
        $identifier = "frankenphp\0";
        $teamText = $team === null ? '' : $team . "\0";
        $directory = pack('NNNNNNNNNCCCCNNN', 0xfade0c02, 52 + strlen($identifier . $teamText), 0x20200, $flags, 0, 52, 0, 0, 0, 32, 2, 0, 12, 0, 0, $team === null ? 0 : 52 + strlen($identifier))
            . $identifier . $teamText;
        $cms = pack('NN', 0xfade0b01, 8 + strlen($certificate)) . $certificate;
        $blob = pack('NNN', 0xfade0cc0, 28 + strlen($directory . $cms), 2) . pack('NN', 0, 28) . pack('NN', 0x10000, 28 + strlen($directory)) . $directory . $cms;
        $commands = $signature ? pack('VVVV', 0x1d, 16, $at, strlen($blob)) : pack('VVVV', 0x19, 16, 0, 0);
        $head = pack('VVVVVVVV', 0xfeedfacf, 0x0100000c, 0, 2, 1, 16, 0, 0) . $commands;

        return str_pad($head, $at, "\0") . ($signature ? $blob : '');
    }

    /** @param array<string, string> $entries */
    private static function tar(array $entries): string
    {
        $tar = '';
        foreach ($entries as $name => $content) {
            $header = str_pad(str_pad(str_pad($name, 124, "\0") . sprintf('%011o', strlen($content)) . "\0", 148, "\0") . '        ', 257, "\0") . "ustar\000";
            $header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header) ?: [])), 148, 8);
            $tar .= str_pad($header, 512, "\0") . str_pad($content, (int) (ceil(strlen($content) / 512) * 512), "\0");
        }

        return $tar . str_repeat("\0", 1024);
    }

    /**
     * A disk image of two blocks with an app's stamp, a signature and a notarization ticket. The
     * signature's CMS blob carries a made-up Developer ID certificate of `$signer`, or nothing for a
     * null one, or the bytes `$cms` gives.
     */
    private static function diskImage(string $build = '12600', string $commit = 'abcdef012', ?string $signature = null, ?string $signer = 'ABCDE12345', ?string $cms = null, string $ticket = 'a ticket', bool $split = false, ?string $server = null): string
    {
        $certificate = $cms ?? ($signer === null ? '' : MadeUpDeveloperId::cms($signer));
        $text = "x const string BUILD = '{$build}'; const string COMMIT = '{$commit}'; server-tarball-sha256 = " . hash('sha256', $server ?? self::serverTarball()) . "\ny";
        $cut = $split ? (int) strpos($text, "'{$build}") + 2 : strlen($text);
        $first = (string) gzcompress(substr($text, 0, $cut));
        $second = substr($text, $cut);
        $row = static fn(int $type, int $offset, int $length): string => pack('NNJJJJ', $type, 0, 0, 1, $offset, $length);
        $table = str_pad('mish', 200, "\0") . pack('N', 3)
            . $row(0x80000005, 0, strlen($first)) . $row(0x00000001, strlen($first), strlen($second)) . $row(0xFFFFFFFF, 0, 0);
        $plist = '<plist><data>' . chunk_split(base64_encode($table)) . '</data></plist>';

        if ($signature === null) {
            $slots = [0 => pack('NN', 0xfade0c02, 8)];
            $slots[0x10000] = pack('NN', 0xfade0b01, 8 + strlen($certificate)) . $certificate;
            $slots[0x10002] = pack('NN', 0xfade0b02, 8 + strlen($ticket)) . $ticket;
            $offset = 12 + 8 * count($slots);
            $index = '';
            $blobs = '';
            foreach ($slots as $type => $blob) {
                $index .= pack('NN', $type, $offset + strlen($blobs));
                $blobs .= $blob;
            }
            $signature = pack('NNN', 0xfade0cc0, $offset + strlen($blobs), count($slots)) . $index . $blobs;
        }

        $data = $first . $second;
        $trailer = str_pad('koly', 24, "\0") . pack('J', 0);
        $trailer = str_pad($trailer, 216, "\0") . pack('JJ', strlen($data), strlen($plist));
        $trailer = str_pad($trailer, 296, "\0") . pack('JJ', strlen($data . $plist), strlen($signature));

        return $data . $plist . $signature . str_pad($trailer, 512, "\0");
    }
}
