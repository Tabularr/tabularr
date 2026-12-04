<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\AppVersion;
use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Core\Platform\WindowsVersion;
use App\Core\ReleaseFile;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;

/**
 * The link to the website's feedback form, with what the form fills its Tabularr Details field with.
 *
 * The version, the system, and the install kind are behind the `#`, which a browser never sends, so
 * following the link tells no server about this install. The form takes letters, digits, and a few
 * marks of each, up to {@see self::LONGEST} characters, and leaves out a value with anything else.
 */
final readonly class FeedbackLink
{
    private const int LONGEST = 60;

    private function __construct(
        private string $version,
        private string $system,
        private string $install,
    ) {}

    /** The link for the running app. */
    public static function ofThisInstall(): self
    {
        return self::of(
            AppVersion::full(),
            HostPackageManager::forThisHost(),
            InstallShape::current(),
            AppVersion::isPackaged(),
            WindowsVersion::ofThisComputer(),
            php_uname('r'),
        );
    }

    /**
     * @param WindowsVersion|null $windows The edition and build of Windows' own About page, or null
     *                                     on another system and on a Windows that cannot be asked.
     * @param string $kernelRelease `php_uname('r')`, Darwin's number on a Mac.
     */
    public static function of(string $version, HostPackageManager $host, ?InstallShape $shape, bool $isPackaged, ?WindowsVersion $windows, string $kernelRelease): self
    {
        return new self(
            $version,
            match ($host->distribution) {
                HostDistribution::Windows   => $windows === null ? 'Windows' : "{$windows->edition} build {$windows->build}",
                HostDistribution::Homebrew  => 'macOS (Darwin ' . $kernelRelease . ')',
                HostDistribution::Container => HostPlatform::Linux->familyName(),
                default                     => $host->hostName,
            },
            match (true) {
                $host->install === AppInstall::Docker               => 'Docker',
                $host->install === AppInstall::Podman               => 'Podman',
                !$isPackaged                                        => 'source',
                $host->install === AppInstall::MacApp               => 'Mac app',
                $host->distribution === HostDistribution::Windows   => $shape?->label() ?? 'Windows installer',
                $host->distribution === HostDistribution::Homebrew  => 'Homebrew',
                default                                             => self::package($host->releaseFile()),
            },
        );
    }

    public function url(): string
    {
        $details = array_map(self::plain(...), ['version' => $this->version, 'system' => $this->system, 'install' => $this->install]);

        return AppVersion::FEEDBACK_URL . '#' . http_build_query(array_filter($details, static fn(string $text): bool => $text !== ''), '', '&', PHP_QUERY_RFC3986);
    }

    private static function package(?ReleaseFile $file): string
    {
        return match ($file) {
            ReleaseFile::Deb  => '.deb package',
            ReleaseFile::Rpm  => '.rpm package',
            ReleaseFile::Arch => 'Arch package',
            default           => 'package',
        };
    }

    /** The text in the characters and the length the form takes. */
    private static function plain(string $text): string
    {
        return trim(substr(trim((string) preg_replace('~[^A-Za-z0-9_.()+/-]+~', ' ', $text)), 0, self::LONGEST));
    }
}
