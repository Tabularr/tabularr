<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use ReleaseCaBundle;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/prepare-release-core.php';

/**
 * The release tools find a file of certificate authorities themselves and say which one they use.
 *
 * On 2026-12-03 `prepare-release.php verify` needed `-d curl.cainfo=` on the release computer,
 * whose PHP names no such file, because Git for Windows had moved its bundle under `ucrt64`, and the
 * website upload command picked none by itself.
 */
final class ReleaseCaBundleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheFileANameGivesWins(): void
    {
        $dir = $this->createTemporaryDirectory('ca-bundle');
        $named = $this->file($dir . '/mine.pem');
        $git = $this->file($dir . '/Git/ucrt64/etc/ssl/certs/ca-bundle.crt');

        $found = ReleaseCaBundle::find($named, ['curl.cainfo' => $git], [$git]);

        self::assertInstanceOf(ReleaseCaBundle::class, $found);
        self::assertSame($named, $found->path);
        self::assertSame("Requests trust the certificate authorities in {$named}, the file this run names.", $found->said);
    }

    public function testANamedFileThatIsNotThereIsRefused(): void
    {
        $missing = $this->createTemporaryDirectory('ca-bundle') . '/none.pem';

        self::assertSame(
            "The file of certificate authorities {$missing} is not there. Name another, or leave it out to let the tool find one.",
            ReleaseCaBundle::find($missing, [], []),
        );
    }

    public function testPhpsOwnSettingComesBeforeAnyFileFound(): void
    {
        $dir = $this->createTemporaryDirectory('ca-bundle');
        $ini = $this->file($dir . '/php-ca.pem');
        $git = $this->file($dir . '/Git/ucrt64/etc/ssl/certs/ca-bundle.crt');

        $found = ReleaseCaBundle::find('', ['curl.cainfo' => '', 'openssl.cafile' => $ini], [$git]);

        self::assertInstanceOf(ReleaseCaBundle::class, $found);
        self::assertSame($ini, $found->path);
        self::assertSame("Requests trust the certificate authorities in {$ini}, which PHP's openssl.cafile names.", $found->said);
    }

    /** Git for Windows keeps its bundle under ucrt64 since it moved, and under usr/ssl as well. */
    public function testTheFirstFileFoundIsTakenAndNamed(): void
    {
        $dir = $this->createTemporaryDirectory('ca-bundle');
        $moved = $dir . '/Git/ucrt64/etc/ssl/certs/ca-bundle.crt';
        $old = $this->file($dir . '/Git/usr/ssl/certs/ca-bundle.crt');

        $found = ReleaseCaBundle::find('', ['curl.cainfo' => $dir . '/gone.pem'], [$moved, $old]);

        self::assertInstanceOf(ReleaseCaBundle::class, $found);
        self::assertSame($old, $found->path);
        self::assertSame("Requests trust the certificate authorities in {$old}, which PHP names none of, so the tool found it.", $found->said);
    }

    public function testNoFileAtAllLeavesCurlsOwnAndSaysSo(): void
    {
        $found = ReleaseCaBundle::find('', [], [$this->createTemporaryDirectory('ca-bundle') . '/none.crt']);

        self::assertInstanceOf(ReleaseCaBundle::class, $found);
        self::assertSame('', $found->path);
        self::assertStringStartsWith('Requests trust the certificate authorities curl was built with, because no file of them was found', $found->said);
    }

    public function testGitForWindowsBundlesAreLookedForWhereItKeepsThemNow(): void
    {
        $candidates = ReleaseCaBundle::candidates('C:/Program Files');

        self::assertSame('C:/Program Files/Git/ucrt64/etc/ssl/certs/ca-bundle.crt', $candidates[0]);
        self::assertContains('C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt', $candidates);
        self::assertContains('C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt', $candidates);
        self::assertContains('/etc/ssl/certs/ca-certificates.crt', $candidates);
    }

    /** Both release tools ask the finder, print what it said, and hand curl its file. */
    public function testBothReleaseToolsUseTheFinder(): void
    {
        foreach (['tools/prepare-release.php', 'tools/upload-website.php'] as $tool) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $tool);
            self::assertStringContainsString('ReleaseCaBundle::find(', $source, $tool);
            self::assertStringContainsString('->said', $source, $tool);
        }
    }

    private function file(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, "-----BEGIN CERTIFICATE-----\n");

        return $path;
    }
}
