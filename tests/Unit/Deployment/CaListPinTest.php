<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use CaListPin;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';

/**
 * The Windows package ships one dated certificate list and the 7-Zip license text, both pinned.
 *
 * `deploy/windows/installer/pin-cacert.py` writes the list's pin and the date in the notices. These
 * tests fail when one of them moved alone. `InstallerRuntimeGatesTest` runs the build's own checks,
 * and `PrepareReleaseTest` the release command's.
 */
final class CaListPinTest extends TestCase
{
    private const string BUILD = 'deploy/windows/installer/build-installer.ps1';
    private const string REPIN = ' Run: python deploy/windows/installer/pin-cacert.py <date>';

    public function testThePinIsADateAHashAndTheReleaseLimit(): void
    {
        $pin = self::pin();

        self::assertSame(['date', 'sha256', 'release_days'], array_keys($pin));
        self::assertIsString($pin['date']);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $pin['date']);
        self::assertInstanceOf(DateTimeImmutable::class, $date);
        self::assertSame($pin['date'], $date->format('Y-m-d'));
        self::assertIsString($pin['sha256']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $pin['sha256']);
        self::assertSame(90, $pin['release_days']);
        self::assertNull(CaListPin::releaseProblem(self::read(CaListPin::FILE), $pin['date'], static fn(): array => ['body' => '', 'error' => 'not asked']), 'The release command cannot read the pin.');
    }

    /** The notices and their input name the pinned date, once each. */
    public function testTheNoticesNameThePinnedDate(): void
    {
        $date = self::pin()['date'];
        self::assertIsString($date);

        preg_match_all('/"name": "(Mozilla\'s root certificates, as curl\'s cacert\.pem)", "version": "([^"]*)"/', self::read('deploy/notices/components.json'), $input);
        self::assertSame([$date], $input[2], 'deploy/notices/components.json names another certificate list.' . self::REPIN);
        preg_match_all('/^' . preg_quote($input[1][0] ?? '', '/') . ' (.*)$/m', self::read('THIRD-PARTY-NOTICES.txt'), $notices);
        self::assertSame([$date], $notices[1], 'THIRD-PARTY-NOTICES.txt names another certificate list.' . self::REPIN);
    }

    /** The build takes the list from the pin alone, checks it wherever it came from, and compiles no other. */
    public function testTheBuildTakesThePinnedList(): void
    {
        $build = self::read(self::BUILD);

        self::assertStringNotContainsString('https://curl.se/ca/cacert.pem', $build, 'The build takes the list that changes.');
        $download = strpos($build, 'Invoke-WebRequest -Uri $caPin.Url -OutFile $caBundle');
        $check = strpos($build, "\n\$caCount = Assert-CaList \$caBundle \$caPin\n");
        $copy = strpos($build, "\nCopy-Item -LiteralPath \$caBundle -Destination (Join-Path \$stagedRuntime 'cacert.pem') -Force\n");
        $staged = strpos($build, "\n\$addedFiles = @{ 'cacert.pem' = \$caPin.Sha256 }\n");
        $last = strpos($build, "\nAssert-StagedRuntime \$stagedRuntime \$bundleFiles \$addedFiles\n");
        self::assertIsInt($download);
        self::assertIsInt($check, 'A list from the cache is no longer compared with its pin.');
        self::assertIsInt($copy);
        self::assertIsInt($staged, 'The staged list is no longer compared with its pin.');
        self::assertIsInt($last);
        self::assertSame([$download, $check, $copy, $staged, $last], self::sorted([$download, $check, $copy, $staged, $last]));
    }

    /** The pinned license text is the one the notices print, with the line ends its archive has. */
    public function testTheSevenZipLicenseIsTheOneOfTheNotices(): void
    {
        $build = self::read(self::BUILD);
        self::assertSame(1, preg_match("/\\\$sevenLicenseSha256 = '([0-9a-f]{64})'/", $build, $pin));
        self::assertSame($pin[1] ?? '', hash('sha256', str_replace("\n", "\r\n", self::read('deploy/notices/texts/7zip.License.txt'))));

        // After the download, after the cache, and once more before the installer is compiled.
        foreach (['$sevenZa $sevenZaSha256', '$sevenZaLicense $sevenLicenseSha256'] as $cached) {
            $check = strpos($build, "\nAssert-FileHash {$cached} ");
            self::assertIsInt($check, "The cached file is no longer compared: {$cached}");
            self::assertLessThan(strpos($build, "\nCopy-Item -LiteralPath \$sevenZa "), $check);
        }
        // The staged 7za.exe is compared with $sevenZaShipped, which is the pin on an unsigned
        // build and, on a signed one, the hash of the signed copy that Invoke-SignPinnedCopy has
        // proved to be the pinned file without its signature.
        self::assertStringContainsString("\n\$sevenZaShipped = \$sevenZaSha256\n", $build);
        foreach (["'7za.exe') \$sevenZaShipped", "'License.txt') \$sevenLicenseSha256"] as $staged) {
            $check = strpos($build, "\nAssert-FileHash (Join-Path \$sevenZipDir {$staged} ");
            self::assertIsInt($check, "The staged file is no longer compared: {$staged}");
            self::assertGreaterThan(strpos($build, "\nCopy-Item -LiteralPath \$sevenZaLicense "), $check);
            self::assertLessThan(strpos($build, "\n& \$Iscc "), $check);
        }
    }

    /** Only the build and the release command read the list's date, and the build only to warn. */
    public function testNothingInstalledLooksAtTheListsAge(): void
    {
        $build = self::read(self::BUILD);
        self::assertSame(1, preg_match('/\nfunction Write-CaListAge.*?\n\}\n/s', $build, $function));
        self::assertStringNotContainsString('throw', $function[0] ?? 'throw');
        self::assertSame(1, substr_count($build, "\nWrite-CaListAge \$caPin "));

        preg_match("/Where-Object \\{ \\\$_\\.Name -notin @\\(([^)]*)\\) \\}/", $build, $kept);
        self::assertStringContainsString("'post-install.ps1'", $kept[1] ?? '');
        self::assertStringNotContainsString('cacert', $kept[1] ?? '', 'The pin would be installed.');
        self::assertStringContainsString('"$APP_STAGE/deploy/windows"', self::read('deploy/linux/stage-payload.sh'));
        self::assertStringContainsString('rm -rf ./deploy/windows ', self::read('deploy/docker/Dockerfile'));
    }

    /** @return array<array-key, mixed> */
    private static function pin(): array
    {
        $pin = json_decode(self::read(CaListPin::FILE), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($pin);

        return $pin;
    }

    /**
     * @param list<int> $numbers
     * @return list<int>
     */
    private static function sorted(array $numbers): array
    {
        sort($numbers);

        return $numbers;
    }

    private static function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
