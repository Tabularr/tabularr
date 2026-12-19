<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\AppVersion;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Platform\HostPlatform;
use App\Core\ReleaseFile;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The single authority on which commands install a package on the host this app runs on.
 *
 * The `.rpm` install report, Settings → Media Tools, the watcher's inotify hint and the update
 * notices all ask it, so no two of them can name different package managers. It reads the
 * host from `/etc/os-release` and the container markers once, when it is built.
 *
 * The commands are the ones measured on a lab guest: Debian 13, Fedora 44, Rocky 9.8, and Arch
 * as of 2026-11-04, since Arch is a rolling release with no version to name. Homebrew's were
 * measured on macOS 27 on 2026-11-10, openSUSE's on Leap 15.6, Leap 16.0 and Tumbleweed
 * 20261110 on 2026-11-12, and EL8's on Rocky 8.10 and AlmaLinux 8.10 on 2026-11-13. A host
 * whose commands were not measured gets a sentence that says so rather than another
 * distribution's commands.
 */
final readonly class HostPackageManager
{
    /** The bunkus.org RPM signing key that signs the MKVToolNix repository and its packages. */
    public const string MKVTOOLNIX_KEY_FINGERPRINT = 'EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6';

    /**
     * The keys that sign EPEL and RPM Fusion, which dnf asks a person to accept. Each signer is
     * the key's name and its short id as dnf prints them, and each fingerprint was read from
     * https://fedoraproject.org/security/ for EPEL and from RPM Fusion's release packages for
     * RPM Fusion, then compared with the key a Rocky 9 and a Fedora clone import.
     *
     * @var array<string, array{signer: string, fingerprint: string}>
     */
    private const array KEYS = [
        'EPEL 8'            => ['signer' => 'the Fedora EPEL 8 key 0x2F86D6A1', 'fingerprint' => '94E2 79EB 8D8F 25B2 1810 ADF1 21EA 45AB 2F86 D6A1'],
        'EPEL 9'            => ['signer' => 'the Fedora EPEL 9 key 0x3228467C', 'fingerprint' => 'FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C'],
        'RPM Fusion EL 8'   => ['signer' => 'the RPM Fusion free key for EL 8, 0x158B3811', 'fingerprint' => '8379 35CD 19E1 23AA 7F8A 8E69 979F 0C69 158B 3811'],
        'RPM Fusion EL 9'   => ['signer' => 'the RPM Fusion free key for EL 9, 0x296458F3', 'fingerprint' => 'EDC0 0FE7 418C 9DF7 EF49 91A4 7403 EA33 2964 58F3'],
        'RPM Fusion Fedora' => ['signer' => 'the RPM Fusion free key for Fedora (2020), 0xD651FF2E', 'fingerprint' => 'E9A4 91A3 DE24 7814 E7E0 67EA E06F 8ECD D651 FF2E'],
        'MKVToolNix'        => ['signer' => 'the bunkus.org RPM signing key 0x10C052A6', 'fingerprint' => self::MKVTOOLNIX_KEY_FINGERPRINT],
    ];

    /** RPM Fusion's release package for Fedora, with rpm's own macro left for the shell to expand. */
    private const string RPM_FUSION_FEDORA = 'https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm';

    private const string RPM_FUSION_EL8 = 'https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-8.noarch.rpm';

    private const string RPM_FUSION_EL9 = 'https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm';

    /**
     * Upstream's repository package, which installs the repository file and the signing key.
     * The repository file names `$releasever`, so one package serves EL8 and EL9.
     */
    private const string MKVTOOLNIX_EL = 'https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm';

    /**
     * Packman's tree for Leap, where zypper itself expands `$releasever` to the Leap version.
     * The command quotes it, so the shell leaves it alone.
     */
    private const string PACKMAN_LEAP = 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Leap_$releasever/';

    private const string PACKMAN_TUMBLEWEED = 'https://ftp.gwdg.de/pub/linux/misc/packman/suse/openSUSE_Tumbleweed/';

    /** The project's public keys as the installed `.rpm` ships them. */
    private const string PACKAGED_KEY = '/usr/share/tabularr/archive-keyring/tabularr.asc';

    /** RHEL's own repositories do not carry `epel-release`, so it comes from EPEL's URL. */
    private const string EPEL_RHEL8 = 'https://dl.fedoraproject.org/pub/epel/epel-release-latest-8.noarch.rpm';

    private const string EPEL_RHEL9 = 'https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm';

    /**
     * @param string $hostName The distribution's own name, such as "Rocky Linux 8.10 (Green Obsidian)",
     *                         which the sentence for an uncovered host names.
     * @param AppPackageRepository|null $repository Asked at each update text. Null is a host that never has it.
     */
    public function __construct(
        public HostDistribution $distribution,
        public string $hostName,
        public AppInstall $install = AppInstall::Package,
        private ?AppPackageRepository $repository = null,
    ) {}

    /** The package manager of the machine this process runs on. */
    public static function forThisHost(): self
    {
        $osRelease = '';
        foreach (['/etc/os-release', '/usr/lib/os-release'] as $candidate) {
            if (@is_readable($candidate)) {
                $osRelease = (string) @file_get_contents($candidate);
                break;
            }
        }

        $inContainer = false;
        foreach (FolderAccessAdvice::CONTAINER_MARKERS as $marker) {
            $inContainer = $inContainer || @file_exists($marker);
        }

        return self::forHost(
            HostPlatform::current(),
            $osRelease,
            $inContainer,
            AppInstall::ofThisProcess(HostPlatform::current(), $inContainer, @file_exists(AppInstall::PODMAN_MARKER)),
            new AppPackageRepository(),
        );
    }

    /** The package manager of a host described by its platform, os-release file, container marker and install. */
    public static function forHost(HostPlatform $platform, string $osRelease, bool $inContainer, AppInstall $install = AppInstall::Package, ?AppPackageRepository $repository = null): self
    {
        if ($platform->isWindows()) {
            return new self(HostDistribution::Windows, 'Windows');
        }
        if ($platform === HostPlatform::MacOs) {
            return new self(HostDistribution::Homebrew, 'macOS', $install);
        }
        if ($platform !== HostPlatform::Linux) {
            return new self(HostDistribution::Uncovered, $platform->familyName());
        }
        if ($inContainer) {
            return new self(HostDistribution::Container, 'the container image', $install);
        }

        $fields = HostDistribution::osReleaseFields($osRelease);
        $name = $fields['PRETTY_NAME'] ?? trim(($fields['NAME'] ?? '') . ' ' . ($fields['VERSION_ID'] ?? ''));

        return new self(HostDistribution::fromOsRelease($osRelease), $name !== '' ? $name : 'this distribution', $install, $repository);
    }

    /**
     * The commands that install these packages, in order and run as root, or an empty list when
     * this host has none.
     *
     * @param list<HostPackage> $packages
     * @return list<string>
     */
    public function commands(array $packages): array
    {
        $packages = HostPackage::ordered($packages);
        if ($packages === []) {
            return [];
        }

        $distribution = $this->distribution;
        $names = implode(' ', array_map(static fn(HostPackage $package): string => $package->nameOn($distribution), $packages));
        $hasFfmpeg = in_array(HostPackage::Ffmpeg, $packages, true);

        if ($this->distribution === HostDistribution::Debian) {
            return ['apt install ' . $names];
        }
        if ($this->distribution === HostDistribution::Homebrew) {
            return ['brew install ' . $names];
        }
        // -Syu, because Arch supports no partial upgrade and a package index older than the
        // mirrors names files they no longer carry.
        if ($this->distribution === HostDistribution::Arch) {
            return ['pacman -Syu --needed ' . $names];
        }
        // --allowerasing lets RPM Fusion's ffmpeg-libs replace Fedora's libavcodec-free family.
        // WebKitGTK brings that family through libheif-ffmpeg, and without the flag dnf refuses
        // the conflict, measured on Fedora 44.
        if ($this->distribution === HostDistribution::Fedora) {
            return $hasFfmpeg
                ? ['dnf install ' . self::RPM_FUSION_FEDORA, 'dnf install --allowerasing ' . $names]
                : ['dnf install ' . $names];
        }
        if ($this->distribution->usesZypper()) {
            return $this->zypperCommands($packages);
        }
        if (!$this->distribution->isEnterpriseLinux()) {
            return [];
        }
        if (!array_any($packages, $this->needsEpel(...))) {
            return ['dnf install ' . $names];
        }

        $el8 = $this->distribution->isEnterpriseLinux8();
        $commands = ['dnf install ' . match (true) {
            $this->distribution === HostDistribution::Rhel8 => self::EPEL_RHEL8,
            $this->distribution === HostDistribution::Rhel9 => self::EPEL_RHEL9,
            default                                         => 'epel-release',
        }];
        if (array_filter($packages, $this->needsCrb(...)) !== []) {
            $commands[] = 'crb enable';
        }
        if ($hasFfmpeg) {
            $commands[] = 'dnf install ' . ($el8 ? self::RPM_FUSION_EL8 : self::RPM_FUSION_EL9);
        }
        if (in_array(HostPackage::MkvToolNix, $packages, true)) {
            $commands[] = 'dnf install ' . self::MKVTOOLNIX_EL;
        }
        $commands[] = 'dnf install ' . $names;

        return $commands;
    }

    /**
     * Where each package comes from when it is not in the base repositories, one line each.
     *
     * @param list<HostPackage> $packages
     * @return list<string>
     */
    public function sources(array $packages): array
    {
        $lines = [];
        foreach (HostPackage::ordered($packages) as $package) {
            $source = $this->source($package);
            if ($source !== '') {
                $lines[] = $package->value . ' comes from ' . $source;
            }
        }

        return $lines;
    }

    /**
     * The repositories whose signing key dnf asks the user to accept on the way to these
     * packages, in the order the commands add them. On Rocky, AlmaLinux, and RHEL the commands
     * always add EPEL, and add RPM Fusion for FFmpeg and the MKVToolNix repository for
     * MKVToolNix. On Fedora they add RPM Fusion for FFmpeg alone.
     *
     * @param list<HostPackage> $packages
     * @return list<string>
     */
    public function askedKeys(array $packages): array
    {
        $ffmpeg = in_array(HostPackage::Ffmpeg, $packages, true);
        if ($this->distribution === HostDistribution::Fedora) {
            return $ffmpeg ? ['RPM Fusion'] : [];
        }
        if (!$this->distribution->isEnterpriseLinux() || !array_any($packages, $this->needsEpel(...))) {
            return [];
        }

        return [
            'EPEL',
            ...($ffmpeg ? ['RPM Fusion'] : []),
            ...(in_array(HostPackage::MkvToolNix, $packages, true) ? ['MKVToolNix'] : []),
        ];
    }

    /**
     * The key dnf shows for each repository {@see askedKeys()} names, in the same order, as its
     * signer and its fingerprint, so a person can compare what dnf prints before answering y.
     *
     * @param list<HostPackage> $packages
     * @return array<string, array{signer: string, fingerprint: string}> By the repository's name.
     */
    public function keyFingerprints(array $packages): array
    {
        $release = $this->distribution === HostDistribution::Fedora
            ? 'Fedora'
            : ($this->distribution->isEnterpriseLinux8() ? 'EL 8' : 'EL 9');
        $keys = [];
        foreach ($this->askedKeys($packages) as $repository) {
            $keys[$repository] = match ($repository) {
                'EPEL'       => self::KEYS[$release === 'EL 8' ? 'EPEL 8' : 'EPEL 9'],
                'RPM Fusion' => self::KEYS['RPM Fusion ' . $release],
                default      => self::KEYS['MKVToolNix'],
            };
        }

        return $keys;
    }

    /**
     * The sentences that say which signing keys dnf asks about and that the questions are
     * expected, or '' when it asks about none.
     *
     * @param list<HostPackage> $packages
     */
    public function keyQuestions(array $packages): string
    {
        $keys = $this->askedKeys($packages);

        return match (count($keys)) {
            0 => '',
            1 => 'dnf asks you to accept the signing key of ' . $keys[0] . ', the repository these commands add.'
                . ' This question is expected, so answer y.',
            default => 'dnf asks you to accept the signing key of each repository these commands add, which are those of '
                . ListWords::joined($keys) . '. These questions are expected, so answer y to each of them.',
        };
    }

    /**
     * What a user reads to install these packages, with sudo before each command except
     * Homebrew's, which refuses to run as root.
     *
     * @param list<HostPackage> $packages
     */
    public function instruction(array $packages): InstallInstruction
    {
        $packages = HostPackage::ordered($packages);
        $pronoun = count($packages) === 1 ? 'it' : 'them';
        $list = ListWords::joined(array_map(static fn(HostPackage $package): string => $package->value, $packages));

        $otherwise = match ($this->distribution) {
            HostDistribution::Container => 'The published image includes ' . $list . ', so pull it again or add ' . $pronoun . ' to your own image',
            HostDistribution::Windows   => 'Install ' . $list . ' from ' . NameMark::of(SettingsPath::Tools->value),
            default                     => 'Install ' . $list . " with your system's package manager. Tabularr has no commands for " . $this->hostName,
        };

        $questions = $this->keyQuestions($packages);
        $notes = $questions === '' ? [] : [$questions];
        foreach ($this->keyFingerprints($packages) as $repository => $key) {
            $notes[] = 'The ' . $repository . ' repository is signed by ' . $key['signer'] . ', fingerprint ' . $key['fingerprint'] . '.';
        }

        return new InstallInstruction(
            'Install ' . $pronoun . ' with',
            $this->distribution === HostDistribution::Homebrew
                ? $this->commands($packages)
                : array_map(static fn(string $command): string => 'sudo ' . $command, $this->commands($packages)),
            $otherwise,
            $notes,
        );
    }

    /**
     * What a user reads to install these packages again, for packages that are installed but
     * whose program is an empty file, as an antivirus leaves one it removed. The command that
     * installs a package does nothing for one that is installed, so each package manager's own
     * command that writes an installed package's files again is named, with sudo as in
     * {@see instruction()}.
     *
     * @param list<HostPackage> $packages
     */
    public function reinstallInstruction(array $packages): InstallInstruction
    {
        $packages = HostPackage::ordered($packages);
        $pronoun = count($packages) === 1 ? 'it' : 'them';
        $distribution = $this->distribution;
        $names = implode(' ', array_map(static fn(HostPackage $package): string => $package->nameOn($distribution), $packages));
        $list = ListWords::joined(array_map(static fn(HostPackage $package): string => $package->value, $packages));
        $command = match (true) {
            $packages === []                                     => null,
            $distribution === HostDistribution::Debian           => 'apt install --reinstall ' . $names,
            $distribution === HostDistribution::Homebrew         => 'brew reinstall ' . $names,
            $distribution === HostDistribution::Arch             => 'pacman -S ' . $names,
            $distribution === HostDistribution::Fedora,
            $distribution->isEnterpriseLinux()                   => 'dnf reinstall ' . $names,
            $distribution->usesZypper()                          => 'zypper install --force ' . $names,
            default                                              => null,
        };

        return new InstallInstruction(
            'Install ' . $pronoun . ' again with',
            $command === null ? [] : [$distribution === HostDistribution::Homebrew ? $command : 'sudo ' . $command],
            match ($distribution) {
                HostDistribution::Container => 'The published image includes ' . $list . ', so pull it again or add ' . $pronoun . ' to your own image again',
                default                     => 'Install ' . $list . " again with your system's package manager",
            },
        );
    }

    /** The file of a release that updates this host, or null where no file does. */
    public function releaseFile(): ?ReleaseFile
    {
        return match (true) {
            $this->distribution === HostDistribution::Windows   => ReleaseFile::Windows,
            $this->distribution === HostDistribution::Homebrew  => $this->install === AppInstall::MacApp ? ReleaseFile::MacApp : null,
            $this->distribution === HostDistribution::Debian    => ReleaseFile::Deb,
            $this->distribution === HostDistribution::Arch      => ReleaseFile::Arch,
            $this->distribution->usesDnf(),
            $this->distribution->usesZypper()                   => ReleaseFile::Rpm,
            default                                             => null,
        };
    }

    /**
     * What a user does to install a newer release of this app, where the app cannot do it itself.
     *
     * An install that gets its updates from the package repository is told to use its package
     * manager. With the file's URL and SHA-256 from the signed feed, any other Linux package's
     * commands fetch that exact file, and the last command compares it with the SHA-256 and runs
     * the install only when they match, because `&&` joins the two, so a host that serves another
     * file installs nothing even for a person who pastes the lines one by one. Without both, or
     * with a file name that a shell would read as more than a name, no file can be named, so the
     * sentence sends the reader to the download page. Debian's installs carry wget and not curl,
     * and the others carry curl.
     *
     * @param string $fileSha256 The file's SHA-256 as the signed feed names it, in lower-case hex.
     */
    public function appUpdate(string $fileUrl = '', string $fileSha256 = ''): InstallInstruction
    {
        $file = basename((string) parse_url($fileUrl, PHP_URL_PATH));
        $from = $fileUrl === '' ? AppVersion::DOWNLOAD_URL : $fileUrl;
        if (preg_match('~^[0-9a-f]{64}$~', $fileSha256) !== 1 || preg_match('#^[\w.+\-][\w.+~\-]*$#', $file) !== 1) {
            $file = '';
        }
        [$install, $package] = match ($this->releaseFile()) {
            ReleaseFile::Deb  => ['sudo apt install ./', '.deb'],
            ReleaseFile::Rpm  => [$this->distribution->usesZypper() ? 'sudo zypper install ./' : 'sudo dnf install ./', '.rpm'],
            ReleaseFile::Arch => ['sudo pacman -U ./', '.pkg.tar.zst'],
            default           => ['', ''],
        };

        if ($install !== '' && $this->repository?->isUsedOn($this->distribution) === true) {
            return new InstallInstruction('Run', match (true) {
                $this->distribution === HostDistribution::Debian => ['sudo apt update', 'sudo apt install --only-upgrade tabularr'],
                $this->distribution->usesZypper()                => ['sudo zypper refresh', 'sudo zypper update tabularr'],
                default                                          => ['sudo dnf upgrade --refresh tabularr'],
            }, '');
        }
        if ($install !== '') {
            if ($file === '') {
                return new InstallInstruction('', [], 'Download the new ' . $package . ' package from ' . AppVersion::DOWNLOAD_URL . ' and install it the way this one was installed');
            }
            $fetch = $this->distribution === HostDistribution::Debian ? 'wget -O ' : 'curl -fLo ';

            // zypper refuses a file signed with a key it does not know, and dnf does not ask.
            $trust = $this->distribution->usesZypper() ? ['sudo rpm --import ' . self::PACKAGED_KEY] : [];
            // The download is checked and then installed by its name, so the commands start in a new
            // folder that only the person's account can write to, which keeps the checked file the
            // installed one.
            $notes = [
                'The first command moves into a new, empty folder that only your account can write to, because in a folder that other accounts can write to, such as /tmp, another account could change the downloaded file after its checksum is checked and before it is installed.',
                'The last command installs the package only when the downloaded file has the SHA-256 checksum that the signed update feed names. When the file is another one, sha256sum prints FAILED and nothing is installed.',
            ];
            if ($trust !== []) {
                $notes[] = 'If zypper does not know the key, the signing key was replaced since this version. Import the new one with sudo rpm --import https://' . AppVersion::PACKAGE_HOST . '/tabularr.asc.';
            }

            return new InstallInstruction(
                'Run',
                ['cd "$(mktemp -d)"', ...$trust, $fetch . $file . ' ' . $fileUrl, "echo '" . $fileSha256 . ' *' . $file . "' | sha256sum --check && " . $install . $file],
                '',
                $notes,
            );
        }

        return match (true) {
            $this->install === AppInstall::Podman => new InstallInstruction(
                'Run',
                ['podman pull ' . AppVersion::IMAGE . ':' . AppVersion::IMAGE_TAG, 'systemctl --user restart tabularr'],
                '',
                ['A quadlet that names a version, or an image built on this machine, needs the published image in its Image line first.'],
            ),
            $this->distribution === HostDistribution::Container => new InstallInstruction(
                'In the folder that holds compose.yaml, run',
                ['docker compose pull', 'docker compose up -d'],
                '',
                ['A compose.yaml that names a version, or an image built on this machine, needs the published image in its image line first.'],
            ),
            $this->distribution === HostDistribution::Windows => new InstallInstruction(
                '',
                [],
                'Download the new installer from ' . $from . ' and run it',
            ),
            $this->install === AppInstall::MacApp => new InstallInstruction(
                '',
                [],
                'Quit Tabularr from its menu bar icon, download the disk image from ' . $from . ', open it, and drag Tabularr onto Applications',
            ),
            $this->distribution === HostDistribution::Homebrew => new InstallInstruction(
                'Install the new release with',
                ['brew update', 'brew upgrade tabularr'],
                '',
            ),
            default => new InstallInstruction(
                '',
                [],
                'Get the new release from ' . AppVersion::DOWNLOAD_URL . ' and install it the way this one was installed',
            ),
        };
    }

    /**
     * openSUSE's commands: ffmpeg from Packman, which replaces openSUSE's codec libraries and so
     * needs a vendor change, and the rest from the base repositories. The base repositories'
     * ffmpeg has no libx264, HEVC decoder or E-AC-3.
     *
     * @param list<HostPackage> $packages Already ordered.
     * @return list<string>
     */
    private function zypperCommands(array $packages): array
    {
        $commands = [];
        $others = [];
        foreach ($packages as $package) {
            if ($package !== HostPackage::Ffmpeg) {
                $others[] = $package->nameOn($this->distribution);
            }
        }
        if (in_array(HostPackage::Ffmpeg, $packages, true)) {
            $url = $this->distribution === HostDistribution::OpenSuseTumbleweed ? self::PACKMAN_TUMBLEWEED : self::PACKMAN_LEAP;
            $commands[] = "zypper addrepo --refresh --priority 90 '" . $url . "' packman";
            $commands[] = 'zypper install --from packman --allow-vendor-change ffmpeg';
        }
        if ($others !== []) {
            $commands[] = 'zypper install ' . implode(' ', $others);
        }

        return $commands;
    }

    /** The repository a package comes from on this host, or '' when its base repositories carry it. */
    private function source(HostPackage $package): string
    {
        if ($this->distribution === HostDistribution::Fedora) {
            return $package === HostPackage::Ffmpeg ? 'RPM Fusion' : '';
        }
        if ($this->distribution->usesZypper()) {
            return $package === HostPackage::Ffmpeg ? 'Packman' : '';
        }
        if (!$this->distribution->isEnterpriseLinux() || !$this->needsEpel($package)) {
            return '';
        }

        return match (true) {
            $package === HostPackage::Ffmpeg     => 'RPM Fusion, which needs EPEL and CRB',
            $package === HostPackage::MkvToolNix => 'the MKVToolNix repository, which needs EPEL',
            $this->needsCrb($package)            => 'EPEL, which needs CRB',
            default                              => 'EPEL',
        };
    }

    /**
     * Whether a package on EL8 or EL9 comes from EPEL or a repository that needs it, as every one
     * does but bzip2, which is in BaseOS, and Tesseract, which is in AppStream.
     */
    private function needsEpel(HostPackage $package): bool
    {
        return $package !== HostPackage::Bzip2 && $package !== HostPackage::Tesseract;
    }

    /**
     * Whether a package on EL8 or EL9 needs a library from CRB, which Rocky and AlmaLinux 8
     * name PowerTools. FFmpeg needs it on both. MediaInfo needs it on EL8 only, where
     * libmediainfo's tinyxml2 is in PowerTools, measured on Rocky 8.10.
     */
    private function needsCrb(HostPackage $package): bool
    {
        return $package === HostPackage::Ffmpeg
            || ($package === HostPackage::MediaInfo && $this->distribution->isEnterpriseLinux8());
    }
}
