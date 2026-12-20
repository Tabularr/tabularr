<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\AppVersion;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Platform\HostPlatform;
use App\Core\ReleaseFile;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\AppPackageRepository;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The commands and sentences each kind of host reads, pinned per distribution.
 *
 * Debian 13, Fedora 44, Rocky 9.8, Arch as of 2026-11-04, openSUSE Leap 15.6, Leap 16.0 and
 * Tumbleweed 20261110, and Rocky 8.10 each ran theirs on a lab guest.
 * The text here is what Settings → Media Tools, the watcher and the update card show.
 */
final class HostPackageManagerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROCKY_10 = 'Rocky Linux 10.0 (Red Quartz)';

    private const string RPM_FUSION_FEDORA = 'https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm';

    private const string PACKMAN_LEAP = "zypper addrepo --refresh --priority 90 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Leap_\$releasever/' packman";

    private const string PACKMAN_TUMBLEWEED = "zypper addrepo --refresh --priority 90 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Tumbleweed/' packman";

    private static function manager(HostDistribution $distribution, string $hostName = 'the host'): HostPackageManager
    {
        return new HostPackageManager($distribution, $hostName);
    }

    /** @return iterable<string, array{string, string, bool, HostDistribution, string}> */
    public static function hosts(): iterable
    {
        $debian = "PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"13\"\nID=debian\n";
        yield 'Windows' => ['Windows', '', false, HostDistribution::Windows, 'Windows'];
        yield 'macOS' => ['Darwin', '', false, HostDistribution::Homebrew, 'macOS'];
        yield 'a container, whatever its os-release says' => ['Linux', $debian, true, HostDistribution::Container, 'the container image'];
        yield 'Debian 13' => ['Linux', $debian, false, HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'];
        yield 'Arch' => ['Linux', "NAME=\"Arch Linux\"\nPRETTY_NAME=\"Arch Linux\"\nID=arch\nBUILD_ID=rolling\n", false, HostDistribution::Arch, 'Arch Linux'];
        yield 'Rocky 8.10' => [
            'Linux',
            "NAME=\"Rocky Linux\"\nID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"8.10\"\nPRETTY_NAME=\"Rocky Linux 8.10 (Green Obsidian)\"\n",
            false,
            HostDistribution::El8,
            'Rocky Linux 8.10 (Green Obsidian)',
        ];
        yield 'no PRETTY_NAME' => ['Linux', "NAME=\"Rocky Linux\"\nID=rocky\nID_LIKE=\"rhel\"\nVERSION_ID=\"10.0\"\n", false, HostDistribution::Uncovered, 'Rocky Linux 10.0'];
        yield 'no os-release' => ['Linux', '', false, HostDistribution::Uncovered, 'this distribution'];
    }

    #[DataProvider('hosts')]
    public function testItReadsTheHost(string $osFamily, string $osRelease, bool $inContainer, HostDistribution $distribution, string $name): void
    {
        $manager = HostPackageManager::forHost(HostPlatform::fromFamily($osFamily), $osRelease, $inContainer);

        self::assertSame([$distribution, $name], [$manager->distribution, $manager->hostName]);
    }

    /** @return iterable<string, array{HostDistribution, string, list<string>}> */
    public static function mediaToolInstructions(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Install them with sudo apt install ffmpeg mediainfo mkvtoolnix', []];
        yield 'Fedora' => [
            HostDistribution::Fedora,
            'Install them with sudo dnf install ' . self::RPM_FUSION_FEDORA . ', then sudo dnf install --allowerasing ffmpeg mediainfo mkvtoolnix',
            [
                'dnf asks you to accept the signing key of RPM Fusion, the repository these commands add. This question is expected, so answer y.',
                'The RPM Fusion repository is signed by the RPM Fusion free key for Fedora (2020), 0xD651FF2E, fingerprint E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E.',
            ],
        ];
        yield 'Arch' => [HostDistribution::Arch, 'Install them with sudo pacman -Syu --needed ffmpeg mediainfo mkvtoolnix-cli', []];
        yield 'openSUSE Leap' => [
            HostDistribution::OpenSuseLeap,
            'Install them with sudo ' . self::PACKMAN_LEAP . ', then sudo zypper install --from packman --allow-vendor-change ffmpeg, then sudo zypper install mediainfo mkvtoolnix',
            [],
        ];
        yield 'openSUSE Tumbleweed' => [
            HostDistribution::OpenSuseTumbleweed,
            'Install them with sudo ' . self::PACKMAN_TUMBLEWEED . ', then sudo zypper install --from packman --allow-vendor-change ffmpeg, then sudo zypper install mediainfo mkvtoolnix',
            [],
        ];
        $key = static fn(string $epel, string $fusion): array => [
            'dnf asks you to accept the signing key of each repository these commands add, which are those of EPEL, RPM Fusion, and MKVToolNix. These questions are expected, so answer y to each of them.',
            'The EPEL repository is signed by ' . $epel . '.',
            'The RPM Fusion repository is signed by ' . $fusion . '.',
            'The MKVToolNix repository is signed by the bunkus.org RPM signing key 0x10C052A6, fingerprint EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6.',
        ];
        $el8 = $key(
            'the Fedora EPEL 8 key 0x2F86D6A1, fingerprint 94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1',
            'the RPM Fusion free key for EL 8, 0x158B3811, fingerprint 8379 35CD 19E1 23AA 7F8A 8E69 979F 0C69 158B 3811',
        );
        $el9 = $key(
            'the Fedora EPEL 9 key 0x3228467C, fingerprint FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C',
            'the RPM Fusion free key for EL 9, 0x296458F3, fingerprint EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3',
        );
        yield 'EL8' => [
            HostDistribution::El8,
            'Install them with sudo dnf install epel-release, then sudo crb enable, then sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm, then sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm, then sudo dnf install ffmpeg mediainfo mkvtoolnix',
            $el8,
        ];
        yield 'RHEL 8' => [
            HostDistribution::Rhel8,
            'Install them with sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-8.noarch.rpm, then sudo crb enable, then sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm, then sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm, then sudo dnf install ffmpeg mediainfo mkvtoolnix',
            $el8,
        ];
        yield 'EL9' => [
            HostDistribution::El9,
            'Install them with sudo dnf install epel-release, then sudo crb enable, then sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm, then sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm, then sudo dnf install ffmpeg mediainfo mkvtoolnix',
            $el9,
        ];
        yield 'RHEL 9' => [
            HostDistribution::Rhel9,
            'Install them with sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm, then sudo crb enable, then sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm, then sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm, then sudo dnf install ffmpeg mediainfo mkvtoolnix',
            $el9,
        ];
        yield 'the container image' => [
            HostDistribution::Container,
            'The published image includes ffmpeg, mediainfo, and mkvtoolnix, so pull it again or add them to your own image',
            [],
        ];
        yield 'Windows' => [HostDistribution::Windows, 'Install ffmpeg, mediainfo, and mkvtoolnix from ' . NameMark::of(SettingsPath::Tools->value), []];
        yield 'EL10, not covered' => [
            HostDistribution::Uncovered,
            "Install ffmpeg, mediainfo, and mkvtoolnix with your system's package manager. Tabularr has no commands for " . self::ROCKY_10,
            [],
        ];
    }

    /** @param list<string> $notes */
    #[DataProvider('mediaToolInstructions')]
    public function testSettingsMediaToolsNamesThisHostsCommands(HostDistribution $distribution, string $sentence, array $notes): void
    {
        $instruction = self::manager($distribution, self::ROCKY_10)->instruction(HostPackage::mediaTools());

        self::assertSame([$sentence, $notes], [$instruction->sentence(), $instruction->notes]);
    }

    /** @return iterable<string, array{HostDistribution, string}> */
    public static function inotifyInstructions(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Install it with sudo apt install inotify-tools'];
        yield 'Fedora' => [HostDistribution::Fedora, 'Install it with sudo dnf install inotify-tools'];
        yield 'Arch' => [HostDistribution::Arch, 'Install it with sudo pacman -Syu --needed inotify-tools'];
        yield 'openSUSE Leap' => [HostDistribution::OpenSuseLeap, 'Install it with sudo zypper install inotify-tools'];
        yield 'openSUSE Tumbleweed' => [HostDistribution::OpenSuseTumbleweed, 'Install it with sudo zypper install inotify-tools'];
        yield 'EL8' => [HostDistribution::El8, 'Install it with sudo dnf install epel-release, then sudo dnf install inotify-tools'];
        yield 'RHEL 8' => [
            HostDistribution::Rhel8,
            'Install it with sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-8.noarch.rpm, then sudo dnf install inotify-tools',
        ];
        yield 'EL9' => [HostDistribution::El9, 'Install it with sudo dnf install epel-release, then sudo dnf install inotify-tools'];
        yield 'RHEL 9' => [
            HostDistribution::Rhel9,
            'Install it with sudo dnf install https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm, then sudo dnf install inotify-tools',
        ];
        yield 'the container image' => [
            HostDistribution::Container,
            'The published image includes inotify-tools, so pull it again or add it to your own image',
        ];
        yield 'EL10, not covered' => [
            HostDistribution::Uncovered,
            "Install inotify-tools with your system's package manager. Tabularr has no commands for " . self::ROCKY_10,
        ];
    }

    #[DataProvider('inotifyInstructions')]
    public function testTheWatcherNamesThisHostsCommandForInotifyTools(HostDistribution $distribution, string $sentence): void
    {
        $instruction = self::manager($distribution, self::ROCKY_10)->instruction([HostPackage::InotifyTools]);
        // Only Rocky, AlmaLinux, and RHEL add a repository for it, EPEL, whose key dnf asks about.
        $notes = $distribution->isEnterpriseLinux() ? [
            'dnf asks you to accept the signing key of EPEL, the repository these commands add. This question is expected, so answer y.',
            $distribution->isEnterpriseLinux8()
                ? 'The EPEL repository is signed by the Fedora EPEL 8 key 0x2F86D6A1, fingerprint 94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1.'
                : 'The EPEL repository is signed by the Fedora EPEL 9 key 0x3228467C, fingerprint FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C.',
        ] : [];

        self::assertSame([$sentence, $notes], [$instruction->sentence(), $instruction->notes]);
    }

    /** No host is handed another distribution's package manager. */
    public function testEachHostIsToldOnlyItsOwnPackageManager(): void
    {
        foreach (HostDistribution::cases() as $distribution) {
            $text = self::manager($distribution)->instruction(HostPackage::cases())->sentence()
                . ' ' . self::manager($distribution)->appUpdate()->sentence();

            self::assertSame($distribution === HostDistribution::Debian, str_contains($text, 'apt '), $distribution->name);
            self::assertSame($distribution->usesDnf(), str_contains($text, 'dnf '), $distribution->name);
            self::assertSame($distribution === HostDistribution::Arch, str_contains($text, 'pacman '), $distribution->name);
            self::assertSame($distribution->usesZypper(), str_contains($text, 'zypper '), $distribution->name);
        }
    }

    public function testFedoraNeedsRpmFusionOnlyForFfmpeg(): void
    {
        $fedora = self::manager(HostDistribution::Fedora);

        self::assertSame(['dnf install ' . self::RPM_FUSION_FEDORA, 'dnf install --allowerasing ffmpeg'], $fedora->commands([HostPackage::Ffmpeg]));
        self::assertSame(['dnf install mediainfo inotify-tools'], $fedora->commands([HostPackage::InotifyTools, HostPackage::MediaInfo]));
        self::assertSame(['ffmpeg comes from RPM Fusion'], $fedora->sources(HostPackage::cases()));
    }

    public function testOpenSuseNeedsPackmanOnlyForFfmpeg(): void
    {
        $leap = self::manager(HostDistribution::OpenSuseLeap);

        self::assertSame(
            [self::PACKMAN_LEAP, 'zypper install --from packman --allow-vendor-change ffmpeg'],
            $leap->commands([HostPackage::Ffmpeg]),
        );
        self::assertSame(['zypper install mediainfo inotify-tools'], $leap->commands([HostPackage::InotifyTools, HostPackage::MediaInfo]));
        self::assertSame(['ffmpeg comes from Packman'], $leap->sources(HostPackage::cases()));
        self::assertSame(self::PACKMAN_TUMBLEWEED, self::manager(HostDistribution::OpenSuseTumbleweed)->commands([HostPackage::Ffmpeg])[0]);
    }

    /**
     * A package whose program is an empty file is installed, so the command that installs it does
     * nothing, and each package manager's own command that writes its files again is named.
     */
    public function testAnInstalledPackageIsInstalledAgainWithEachHostsOwnCommand(): void
    {
        $expected = [
            HostDistribution::Debian->name             => ['sudo apt install --reinstall mediainfo mkvtoolnix'],
            HostDistribution::Fedora->name             => ['sudo dnf reinstall mediainfo mkvtoolnix'],
            HostDistribution::El8->name                => ['sudo dnf reinstall mediainfo mkvtoolnix'],
            HostDistribution::Rhel8->name              => ['sudo dnf reinstall mediainfo mkvtoolnix'],
            HostDistribution::El9->name                => ['sudo dnf reinstall mediainfo mkvtoolnix'],
            HostDistribution::Rhel9->name              => ['sudo dnf reinstall mediainfo mkvtoolnix'],
            HostDistribution::Arch->name               => ['sudo pacman -S mediainfo mkvtoolnix-cli'],
            HostDistribution::OpenSuseLeap->name       => ['sudo zypper install --force mediainfo mkvtoolnix'],
            HostDistribution::OpenSuseTumbleweed->name => ['sudo zypper install --force mediainfo mkvtoolnix'],
            HostDistribution::Homebrew->name           => ['brew reinstall media-info mkvtoolnix'],
        ];
        foreach (HostDistribution::cases() as $distribution) {
            $instruction = self::manager($distribution)->reinstallInstruction([HostPackage::MkvToolNix, HostPackage::MediaInfo]);
            self::assertSame($expected[$distribution->name] ?? [], $instruction->commands, $distribution->name);
            self::assertSame('Install them again with', $instruction->lead, $distribution->name);
            self::assertStringContainsString('again', $instruction->sentence(), $distribution->name);
        }
        self::assertSame(
            "Install mediainfo again with your system's package manager",
            self::manager(HostDistribution::Uncovered)->reinstallInstruction([HostPackage::MediaInfo])->sentence(),
        );
    }

    public function testNoPackagesNeedNoCommands(): void
    {
        foreach (HostDistribution::cases() as $distribution) {
            self::assertSame([], self::manager($distribution)->commands([]), $distribution->name);
        }
    }

    /** The opening of every package's commands: a new folder that only the person's own account can write to. */
    private const string CD = 'Run cd "$(mktemp -d)", then ';

    /** The SHA-256 that the signed feed names for the file, in the provider below. */
    private const string SHA = '2d711642b726b04401627ca9fbac32f5c8530fb1903cc4db02258717921a4881';

    /** @return iterable<string, array{HostDistribution, string, string, string}> */
    public static function appUpdates(): iterable
    {
        $url = 'https://example.test/v0.2.0-beta/';
        $page = AppVersion::DOWNLOAD_URL;
        $check = static fn(string $file): string => "echo '" . self::SHA . ' *' . $file . "' | sha256sum --check && ";
        yield 'Debian' => [HostDistribution::Debian, $url . 'Tabularr.0.2.0.5-beta.amd64.deb', self::SHA, self::CD . 'wget -O Tabularr.0.2.0.5-beta.amd64.deb ' . $url . 'Tabularr.0.2.0.5-beta.amd64.deb, then ' . $check('Tabularr.0.2.0.5-beta.amd64.deb') . 'sudo apt install ./Tabularr.0.2.0.5-beta.amd64.deb'];
        yield 'Debian with no file' => [HostDistribution::Debian, '', '', 'Download the new .deb package from ' . $page . ' and install it the way this one was installed'];
        yield 'a file named otherwise' => [HostDistribution::Debian, $url . 'next.deb', self::SHA, self::CD . 'wget -O next.deb ' . $url . 'next.deb, then ' . $check('next.deb') . 'sudo apt install ./next.deb'];
        yield 'a version with a tilde' => [HostDistribution::Debian, $url . 'tabularr_0.2.0~beta_amd64.deb', self::SHA, self::CD . 'wget -O tabularr_0.2.0~beta_amd64.deb ' . $url . 'tabularr_0.2.0~beta_amd64.deb, then ' . $check('tabularr_0.2.0~beta_amd64.deb') . 'sudo apt install ./tabularr_0.2.0~beta_amd64.deb'];
        foreach ([HostDistribution::Fedora, HostDistribution::El8, HostDistribution::El9, HostDistribution::Rhel9] as $dnf) {
            yield $dnf->name => [$dnf, $url . 'Tabularr.0.2.0.5-beta.x86_64.rpm', self::SHA, self::CD . 'curl -fLo Tabularr.0.2.0.5-beta.x86_64.rpm ' . $url . 'Tabularr.0.2.0.5-beta.x86_64.rpm, then ' . $check('Tabularr.0.2.0.5-beta.x86_64.rpm') . 'sudo dnf install ./Tabularr.0.2.0.5-beta.x86_64.rpm'];
        }
        yield 'Arch' => [HostDistribution::Arch, $url . 'Tabularr.0.2.0.5-beta.x86_64.pkg.tar.zst', self::SHA, self::CD . 'curl -fLo Tabularr.0.2.0.5-beta.x86_64.pkg.tar.zst ' . $url . 'Tabularr.0.2.0.5-beta.x86_64.pkg.tar.zst, then ' . $check('Tabularr.0.2.0.5-beta.x86_64.pkg.tar.zst') . 'sudo pacman -U ./Tabularr.0.2.0.5-beta.x86_64.pkg.tar.zst'];
        yield 'openSUSE' => [
            HostDistribution::OpenSuseTumbleweed,
            $url . 'Tabularr.0.2.0.5-beta.x86_64.rpm',
            self::SHA,
            self::CD . 'sudo rpm --import /usr/share/tabularr/archive-keyring/tabularr.asc, then curl -fLo Tabularr.0.2.0.5-beta.x86_64.rpm ' . $url . 'Tabularr.0.2.0.5-beta.x86_64.rpm, then ' . $check('Tabularr.0.2.0.5-beta.x86_64.rpm') . 'sudo zypper install ./Tabularr.0.2.0.5-beta.x86_64.rpm',
        ];
        // A record from before the hash was kept, or a hash that is not one, names no file to install.
        yield 'a file with no hash' => [HostDistribution::Fedora, $url . 'next.rpm', '', 'Download the new .rpm package from ' . $page . ' and install it the way this one was installed'];
        yield 'a hash that is not one' => [HostDistribution::Arch, $url . 'next.pkg.tar.zst', "abc' ; id ; '", 'Download the new .pkg.tar.zst package from ' . $page . ' and install it the way this one was installed'];
        yield 'a file name a shell would read' => [HostDistribution::Debian, $url . 'a%27b.deb', self::SHA, 'Download the new .deb package from ' . $page . ' and install it the way this one was installed'];
        yield 'the container image' => [HostDistribution::Container, '', '', 'In the folder that holds compose.yaml, run docker compose pull, then docker compose up -d'];
        yield 'Windows' => [HostDistribution::Windows, '', '', 'Download the new installer from ' . $page . ' and run it'];
        yield 'Homebrew' => [HostDistribution::Homebrew, '', '', 'Install the new release with brew update, then brew upgrade tabularr'];
        yield 'not covered' => [HostDistribution::Uncovered, '', '', 'Get the new release from ' . $page . ' and install it the way this one was installed'];
    }

    #[DataProvider('appUpdates')]
    public function testTheUpdateNoticeNamesThisHostsWay(HostDistribution $distribution, string $fileUrl, string $sha256, string $sentence): void
    {
        self::assertSame($sentence, self::manager($distribution)->appUpdate($fileUrl, $sha256)->sentence());
    }

    /** Each Linux package's commands say that a file other than the feed's installs nothing. */
    public function testTheCommandsSayThatTheFileIsCheckedFirst(): void
    {
        $note = 'The last command installs the package only when the downloaded file has the SHA-256 checksum that the signed update feed names. When the file is another one, sha256sum prints FAILED and nothing is installed.';
        foreach ([HostDistribution::Debian, HostDistribution::Fedora, HostDistribution::El9, HostDistribution::Arch, HostDistribution::OpenSuseLeap] as $distribution) {
            self::assertContains($note, self::manager($distribution)->appUpdate('https://example.test/a' . self::manager($distribution)->releaseFile()?->extension(), self::SHA)->notes, $distribution->name);
        }
    }

    /** Each Linux package's commands start in a new folder of their own, and a note says why. */
    public function testTheCommandsStartInAFolderNoOtherAccountCanWriteTo(): void
    {
        $note = 'The first command moves into a new, empty folder that only your account can write to, because in a folder that other accounts can write to, such as /tmp, another account could change the downloaded file after its checksum is checked and before it is installed.';
        foreach ([HostDistribution::Debian, HostDistribution::Fedora, HostDistribution::El9, HostDistribution::Arch, HostDistribution::OpenSuseLeap] as $distribution) {
            $instruction = self::manager($distribution)->appUpdate('https://example.test/a' . self::manager($distribution)->releaseFile()?->extension(), self::SHA);
            self::assertSame('cd "$(mktemp -d)"', $instruction->commands[0] ?? null, $distribution->name);
            self::assertSame($note, $instruction->notes[0] ?? null, $distribution->name);
        }
    }

    /** An install that skipped the releases between two keys holds only the old one. */
    public function testOpenSuseIsToldWhereAReplacedKeyIs(): void
    {
        self::assertSame(
            ['If zypper does not know the key, the signing key was replaced since this version. Import the new one with sudo rpm --import https://packages.tabularr.com/tabularr.asc.'],
            array_slice(self::manager(HostDistribution::OpenSuseLeap)->appUpdate('https://example.test/a.rpm', self::SHA)->notes, 2),
        );
        self::assertCount(2, self::manager(HostDistribution::Fedora)->appUpdate('https://example.test/a.rpm', self::SHA)->notes);
    }

    /** The repository's commands replace the file's, also where the feed names a file. */
    public function testAnInstallWithTheRepositoryIsToldToUseItsPackageManager(): void
    {
        $root = $this->createTemporaryDirectory('repository');
        foreach (['/opt/tabularr', '/etc/apt/sources.list.d', '/etc/yum.repos.d', '/etc/zypp/repos.d'] as $folder) {
            mkdir($root . $folder, 0o777, true);
        }
        $repository = new AppPackageRepository($root, $root . '/opt/tabularr');
        $fileUrl = 'https://example.test/Tabularr.0.2.0.5-beta.amd64.deb';
        $sentence = static fn(HostDistribution $distribution): string => new HostPackageManager($distribution, 'the host', AppInstall::Package, $repository)->appUpdate($fileUrl)->sentence();
        foreach (HostDistribution::cases() as $distribution) {
            self::assertSame(self::manager($distribution)->appUpdate($fileUrl)->sentence(), $sentence($distribution), $distribution->name);
        }

        // Read at each call, because the server runs on while a person adds the repository.
        file_put_contents($root . '/etc/apt/sources.list.d/tabularr.sources', "Types: deb\nURIs: https://packages.tabularr.com/apt\n");
        file_put_contents($root . '/etc/yum.repos.d/tabularr.repo', "[tabularr]\nbaseurl=https://packages.tabularr.com/rpm/\$basearch\n");
        file_put_contents($root . '/etc/zypp/repos.d/tabularr.repo', "[tabularr]\nbaseurl=https://packages.tabularr.com/rpm/\$basearch\n");

        self::assertSame('Run sudo apt update, then sudo apt install --only-upgrade tabularr', $sentence(HostDistribution::Debian));
        foreach ([HostDistribution::Fedora, HostDistribution::El8, HostDistribution::Rhel9] as $dnf) {
            self::assertSame('Run sudo dnf upgrade --refresh tabularr', $sentence($dnf));
        }
        foreach ([HostDistribution::OpenSuseLeap, HostDistribution::OpenSuseTumbleweed] as $zypper) {
            self::assertSame('Run sudo zypper refresh, then sudo zypper update tabularr', $sentence($zypper));
        }
        foreach ([HostDistribution::Arch, HostDistribution::Container, HostDistribution::Windows, HostDistribution::Homebrew, HostDistribution::Uncovered] as $other) {
            self::assertSame(self::manager($other)->appUpdate($fileUrl)->sentence(), $sentence($other), $other->name);
        }
        $linux = HostPlatform::fromFamily('Linux');
        self::assertSame($sentence(HostDistribution::Debian), HostPackageManager::forHost($linux, "ID=debian\n", false, repository: $repository)->appUpdate($fileUrl)->sentence());
        self::assertSame($sentence(HostDistribution::Container), HostPackageManager::forHost($linux, "ID=debian\n", true, AppInstall::Docker, $repository)->appUpdate($fileUrl)->sentence());
    }

    /** A Podman container and the Mac app update differently from Docker and Homebrew. */
    public function testPodmanAndTheMacAppHaveTheirOwnWay(): void
    {
        $podman = new HostPackageManager(HostDistribution::Container, 'the container image', AppInstall::Podman)->appUpdate();
        self::assertSame(['podman pull ' . AppVersion::IMAGE . ':' . AppVersion::IMAGE_TAG, 'systemctl --user restart tabularr'], $podman->commands);
        self::assertNotSame([], $podman->notes);

        $app = new HostPackageManager(HostDistribution::Homebrew, 'macOS', AppInstall::MacApp);
        self::assertSame(ReleaseFile::MacApp, $app->releaseFile());
        self::assertSame(
            'Quit Tabularr from its menu bar icon, download the disk image from https://example.test/Tabularr.dmg, open it, and drag Tabularr onto Applications',
            $app->appUpdate('https://example.test/Tabularr.dmg')->sentence(),
        );
        self::assertNull(self::manager(HostDistribution::Homebrew)->releaseFile());
        self::assertNull(self::manager(HostDistribution::Uncovered)->releaseFile());
    }

    public function testTheInstallIsReadFromTheContainerMarkersAndTheMacAppsAgent(): void
    {
        $mac = HostPlatform::fromFamily('Darwin');
        $linux = HostPlatform::fromFamily('Linux');
        $before = getenv(DesktopServer::MACOS_ENV);
        try {
            putenv(DesktopServer::MACOS_ENV . '=1');
            self::assertSame(AppInstall::MacApp, AppInstall::ofThisProcess($mac, false, false));
            self::assertSame(AppInstall::Package, AppInstall::ofThisProcess($linux, false, false));
            putenv(DesktopServer::MACOS_ENV . '=0');
            self::assertSame(AppInstall::Package, AppInstall::ofThisProcess($mac, false, false));
        } finally {
            putenv($before === false ? DesktopServer::MACOS_ENV : DesktopServer::MACOS_ENV . '=' . $before);
        }
        self::assertSame(AppInstall::Docker, AppInstall::ofThisProcess($linux, true, false));
        self::assertSame(AppInstall::Podman, AppInstall::ofThisProcess($linux, true, true));
        self::assertSame(AppInstall::Podman, HostPackageManager::forHost($linux, '', true, AppInstall::Podman)->install);
        self::assertSame(AppInstall::MacApp, HostPackageManager::forHost($mac, '', false, AppInstall::MacApp)->install);
    }
}
