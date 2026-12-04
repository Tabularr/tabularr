<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\ReleaseFile;
use PHPUnit\Framework\TestCase;

/** Holds the public names of a release's files. */
final class ReleaseFileTest extends TestCase
{
    public function testTheNamesAreTheOwnersNames(): void
    {
        $names = [];
        foreach (ReleaseFile::cases() as $file) {
            $names[$file->value] = $file->fileName('0.1.0.12600-beta');
        }

        self::assertSame([
            'windows'         => 'Tabularr.0.1.0.12600-beta.windows-x64-setup.exe',
            'macos'           => 'Tabularr.0.1.0.12600-beta.macos-arm64.dmg',
            'deb'             => 'Tabularr.0.1.0.12600-beta.amd64.deb',
            'rpm'             => 'Tabularr.0.1.0.12600-beta.x86_64.rpm',
            'arch'            => 'Tabularr.0.1.0.12600-beta.x86_64.pkg.tar.zst',
            'macos-server'    => 'Tabularr.0.1.0.12600-beta.macos-arm64-server.tar.gz',
            'sources-x86_64'  => 'frankenphp-linux-x86_64-sources.tar',
            'sources-aarch64' => 'frankenphp-linux-aarch64-sources.tar',
        ], $names);
    }

    /**
     * Every download carries its full version, starts with the name Discover shows, and holds only
     * the characters GitHub keeps. GitHub turns any other character into a dot.
     */
    public function testEveryNameHoldsItsVersionAndSurvivesGitHub(): void
    {
        foreach (['0.1.0.12600-beta', '1.0.0.20001'] as $version) {
            foreach (ReleaseFile::cases() as $file) {
                $name = $file->fileName($version);
                self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._-]*[A-Za-z0-9]$/D', $name);
                self::assertStringEndsWith($file->extension(), $name, 'The app drops a feed file that ends otherwise.');
                if (!$file->isSources()) {
                    self::assertStringStartsWith('Tabularr.' . $version . '.', $name);
                }
            }
        }
    }

    /** The notices every package carries name the source archives, so those names cannot change. */
    public function testTheSourceArchivesKeepTheNamesTheNoticesPromise(): void
    {
        $notices = (string) file_get_contents(__DIR__ . '/../../../THIRD-PARTY-NOTICES.txt');

        foreach (ReleaseFile::cases() as $file) {
            if ($file->isSources()) {
                self::assertStringContainsString($file->fileName(''), $notices);
            }
        }
    }
}
