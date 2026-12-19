<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Utils\NameMark;
use App\Core\AppVersion;

/**
 * How each kind of install goes back to an older version of Tabularr, for the page of an update
 * that stopped and for the manual's "Go back to an older version" table, which
 * {@see \Tests\Unit\Tools\Provisioning\GoingBackTest} holds to {@see manualHow()}, so the two
 * cannot disagree.
 *
 * A command names the version in two forms, because a package names its version with `~` where
 * the version has `-`, so that 0.2.0~beta sorts before 0.2.0: `<version>` as Tabularr shows it,
 * such as 0.2.0-beta, and `<package version>` as a package file names it, such as 0.2.0~beta.
 */
enum GoingBack: string
{
    case Debian = 'Debian and Ubuntu';

    case Rpm = 'Fedora, Rocky, and RHEL';

    case OpenSuse = 'openSUSE';

    case Arch = 'Arch Linux';

    case Windows = 'Windows';

    case MacApp = 'Mac app';

    case Homebrew = 'Homebrew';

    case Docker = 'Docker';

    case Podman = 'Podman';

    /** The kind of install of a host, or null for a host Tabularr has no install for. */
    public static function forHost(HostPackageManager $host): ?self
    {
        return match (true) {
            $host->install === AppInstall::Podman            => self::Podman,
            $host->install === AppInstall::Docker,
            $host->distribution === HostDistribution::Container => self::Docker,
            $host->install === AppInstall::MacApp            => self::MacApp,
            $host->distribution === HostDistribution::Homebrew => self::Homebrew,
            $host->distribution === HostDistribution::Windows => self::Windows,
            $host->distribution === HostDistribution::Debian  => self::Debian,
            $host->distribution === HostDistribution::Arch    => self::Arch,
            $host->distribution->usesZypper()                 => self::OpenSuse,
            $host->distribution->usesDnf()                    => self::Rpm,
            default                                           => null,
        };
    }

    /**
     * What to do, with the commands to run, where `<version>` and `<package version>` stand for the
     * version to go back to.
     *
     * @return array{lead: string, commands: list<string>, after: string}
     */
    public function steps(): array
    {
        $from = AppVersion::DOWNLOAD_URL;

        return match ($this) {
            self::Debian => ['lead' => 'Download the .deb package of Tabularr <version> from ' . $from . ' into an empty folder, and in that folder run', 'commands' => ['sudo apt install --allow-downgrades ./tabularr_<package version>_*.deb'], 'after' => ''],
            self::Rpm => ['lead' => 'Download the .rpm package of Tabularr <version> from ' . $from . ' into an empty folder, and in that folder run', 'commands' => ['sudo dnf downgrade ./tabularr-<package version>-*.rpm'], 'after' => ''],
            self::OpenSuse => ['lead' => 'Download the .rpm package of Tabularr <version> from ' . $from . ' into an empty folder, and in that folder run', 'commands' => ['sudo zypper install --oldpackage ./tabularr-<package version>-*.rpm'], 'after' => ''],
            self::Arch => ['lead' => 'Download the package of Tabularr <version> from ' . $from . ' into an empty folder, and in that folder run', 'commands' => ['sudo pacman -U ./tabularr-<package version>-*.pkg.tar.zst'], 'after' => ''],
            self::Windows => ['lead' => 'Download the installer of Tabularr <version> from ' . $from . NameMark::fromStars(' and run it. Setup says that a newer version changed the data and names the backup the older version can go back to, so choose *Yes*.'), 'commands' => [], 'after' => ''],
            self::MacApp => ['lead' => 'Quit Tabularr from its menu bar icon, download the disk image of Tabularr <version> from ' . $from . ', open it, and drag Tabularr onto Applications.', 'commands' => [], 'after' => ''],
            self::Homebrew => ['lead' => 'Homebrew installs only the newest version, so stop its server with', 'commands' => ['brew services stop tabularr'], 'after' => 'Then download the Mac app of Tabularr <version> from ' . $from . ', which uses the same data folder, open its disk image, and drag Tabularr onto Applications.'],
            self::Docker => ['lead' => 'In compose.yaml, change the tag of the image to <version>, and in the folder that holds compose.yaml run', 'commands' => ['docker compose up -d'], 'after' => ''],
            self::Podman => ['lead' => 'In the quadlet, change the tag of the image on its Image line to <version>, then run', 'commands' => ['systemctl --user daemon-reload', 'systemctl --user restart tabularr'], 'after' => ''],
        };
    }

    /**
     * The manual's How cell for this kind, the steps with each command in backticks, the version
     * in backticks too, because a page reads a bare `<version>` as a tag, and the name of a button
     * a person chooses marked as the manual marks every name.
     */
    public function manualHow(): string
    {
        $steps = $this->steps();
        $code = static fn(string $text): string => str_replace(['<version>', 'choose Yes'], ['`<version>`', 'choose *Yes*'], $text);
        $how = $code($steps['lead']);
        if ($steps['commands'] !== []) {
            $how .= ' ' . implode(' and then ', array_map(static fn(string $command): string => '`' . $command . '`', $steps['commands']));
        }
        if ($steps['after'] !== '') {
            $how .= '. ' . $code($steps['after']);
        }

        return $how;
    }

    /** The steps with the version filled in, for the page of an update that stopped. */
    public function instruction(string $version): InstallInstruction
    {
        $steps = $this->steps();
        $fill = static fn(string $text): string => str_replace(['<package version>', '<version>'], [self::packageVersion($version), $version], $text);

        return new InstallInstruction(
            $fill($steps['lead']),
            array_map($fill, $steps['commands']),
            '',
            $steps['after'] === '' ? [] : [$fill($steps['after'])],
        );
    }

    /** The version as a package file names it, with `~` in place of `-`, such as 0.2.0~beta. */
    public static function packageVersion(string $version): string
    {
        return str_replace('-', '~', $version);
    }
}
