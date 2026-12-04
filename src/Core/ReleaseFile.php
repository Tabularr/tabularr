<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The files a release publishes on GitHub, and the one place their public names are written.
 *
 * Every download carries its full version, build number included, so two downloads in one folder
 * never share a name. A name starts with `Tabularr.`, because Discover shows a file's name up to
 * its first dot, and holds only characters GitHub keeps, which a package's own `~` is not.
 * `tools/prepare-release.php` copies each build to its public name, and the website and the update
 * card read that name from `releases.yaml` and from the feed.
 *
 * The two source archives keep the names THIRD-PARTY-NOTICES.txt promises. The case value is the
 * key `updates.json` lists a file under.
 */
enum ReleaseFile: string
{
    case Windows      = 'windows';
    case MacApp       = 'macos';
    case Deb          = 'deb';
    case Rpm          = 'rpm';
    case Arch         = 'arch';
    case MacServer    = 'macos-server';
    case SourcesX64   = 'sources-x86_64';
    case SourcesArm64 = 'sources-aarch64';

    /** The file holding every other file's SHA-256. */
    public const string CHECKSUMS = 'SHA256SUMS';

    /** The file naming the container image, its version, and its digest. */
    public const string IMAGE_DIGEST = 'IMAGE-DIGEST';

    /** What the name of a signature adds to its file's. */
    public const string SIGNATURE = '.sig';

    /** The public name of this file in a build such as `0.1.0.12600-beta`. */
    public function fileName(string $version): string
    {
        return match ($this) {
            self::Windows      => "Tabularr.{$version}.windows-x64-setup.exe",
            self::MacApp       => "Tabularr.{$version}.macos-arm64.dmg",
            self::Deb          => "Tabularr.{$version}.amd64.deb",
            self::Rpm          => "Tabularr.{$version}.x86_64.rpm",
            self::Arch         => "Tabularr.{$version}.x86_64.pkg.tar.zst",
            self::MacServer    => "Tabularr.{$version}.macos-arm64-server.tar.gz",
            self::SourcesX64   => 'frankenphp-linux-x86_64-sources.tar',
            self::SourcesArm64 => 'frankenphp-linux-aarch64-sources.tar',
        };
    }

    /**
     * What every file of this kind ends with, whoever published it.
     *
     * @return non-empty-string
     */
    public function extension(): string
    {
        return match ($this) {
            self::Windows      => '.exe',
            self::MacApp       => '.dmg',
            self::Deb          => '.deb',
            self::Rpm          => '.rpm',
            self::Arch         => '.pkg.tar.zst',
            self::MacServer    => '.tar.gz',
            self::SourcesX64, self::SourcesArm64 => '.tar',
        };
    }

    /** Whether this is one of the runtime's source archives rather than a download of the app. */
    public function isSources(): bool
    {
        return $this === self::SourcesX64 || $this === self::SourcesArm64;
    }
}
