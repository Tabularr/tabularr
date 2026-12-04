<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\InstallShape;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;

/**
 * The kind of install whose steps Settings → Script Tasks shows while script tasks are off.
 *
 * It decides the command that opens config.json for a person at the server. A Docker container
 * cannot tell a folder at its data root from a volume, so that kind shows the steps for both.
 */
enum ScriptTaskInstall
{
    case LinuxPackage;

    case Docker;

    case DockerDesktop;

    case Podman;

    case WindowsService;

    case TabularrDesktop;

    case Mac;

    /** A checkout, an install with no known launcher, and any install that nothing supervises. */
    case Other;

    /**
     * @param bool $isPackaged   {@see \App\Core\AppVersion::isPackaged()}
     * @param bool $isSupervised {@see \App\Core\Lifecycle\LifecycleSupervision::isSupervised()}
     */
    public static function of(HostPackageManager $host, ?InstallShape $shape, ?ContainerRuntime $runtime, bool $isPackaged, bool $isSupervised): self
    {
        return match (true) {
            !$isSupervised                                     => self::Other,
            $runtime === ContainerRuntime::DockerDesktop       => self::DockerDesktop,
            $host->install === AppInstall::Docker              => self::Docker,
            $host->install === AppInstall::Podman              => self::Podman,
            !$isPackaged                                       => self::Other,
            $host->distribution === HostDistribution::Homebrew => self::Mac,
            $host->distribution !== HostDistribution::Windows  => self::LinuxPackage,
            $shape === InstallShape::Service                   => self::WindowsService,
            $shape === InstallShape::Desktop                   => self::TabularrDesktop,
            default                                            => self::Other,
        };
    }

    /** The install's name beside the section title, or '' where there is none to give. */
    public function label(): string
    {
        return match ($this) {
            self::LinuxPackage    => 'Linux package',
            self::Docker          => 'Docker',
            self::DockerDesktop   => 'Docker Desktop',
            self::Podman          => 'Podman',
            self::WindowsService  => 'Windows service',
            self::TabularrDesktop => InstallShape::Desktop->label(),
            self::Mac             => 'Mac',
            self::Other           => '',
        };
    }

    /** Whether the app's paths are inside a container. */
    public function isContainer(): bool
    {
        return match ($this) {
            self::Docker, self::DockerDesktop, self::Podman => true,
            default                                         => false,
        };
    }

    /**
     * The command that opens config.json, or the path alone where no command is known.
     *
     * Docker's is the one for a folder, run beside compose.yaml. {@see copyOutCommand()} is the
     * one for a volume, which is all Docker Desktop has.
     *
     * @param string $configPath config.json, as the user reads it
     */
    public function openCommand(string $configPath): string
    {
        return match ($this) {
            self::LinuxPackage                          => 'sudoedit ' . self::shellWord($configPath),
            self::Docker                                => 'nano data/config.json',
            self::DockerDesktop                         => self::copyOutCommand($configPath),
            self::Podman                                => 'podman unshare nano "$(podman volume inspect tabularr-data --format \'{{.Mountpoint}}\')/config.json"',
            self::WindowsService, self::TabularrDesktop => 'notepad ' . self::powerShellWord($configPath),
            self::Mac                                   => 'open -e ' . self::shellWord($configPath),
            self::Other                                 => $configPath,
        };
    }

    /** Copies config.json out of a container whose data root is a volume. */
    public static function copyOutCommand(string $configPath): string
    {
        return 'docker cp tabularr:' . self::shellWord($configPath) . ' config.json';
    }

    /**
     * Copies config.json back, restarts the container, and deletes the copy.
     *
     * `docker cp` leaves the file owned by root and readable by everyone, and only the
     * entrypoint gives it back to the app's account. The app's own restart does not run it.
     *
     * @return list<string>
     */
    public static function copyBackCommands(string $configPath): array
    {
        return [
            'docker cp config.json tabularr:' . self::shellWord($configPath),
            'docker restart tabularr',
            'rm config.json',
        ];
    }

    private static function shellWord(string $path): string
    {
        return self::isPlain($path) ? $path : "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /** In double quotes, where a backtick escapes `$` and a backtick. No Windows path holds `"`. */
    private static function powerShellWord(string $path): string
    {
        return self::isPlain($path) ? $path : '"' . preg_replace('/[`$]/', '`$0', $path) . '"';
    }

    /** Whether a path reads the same quoted and bare in a POSIX shell and in PowerShell. */
    private static function isPlain(string $path): bool
    {
        return preg_match('~^[A-Za-z0-9_.:/\\\\-]+$~D', $path) === 1;
    }
}
