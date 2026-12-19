<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * The command that reads the recovery code on the computer Tabularr runs on, for the page of data
 * from a newer version, which asks a browser on another computer for that code.
 *
 * The command names the real path of the code file, because a person who has never opened the
 * data folder cannot find "the runtime folder" by its description, and that path is the only folder
 * of this computer the page shows to another computer. A package on Linux keeps the file readable
 * by its service account alone, so the command reads it with sudo. In a container the path is the
 * one inside the container, so the command runs there through `docker exec` or `podman exec`, and
 * names the container by its ID, which is the host name a container gets when its compose file or
 * quadlet sets none, or by a placeholder when the host name is not such an ID.
 */
final readonly class RecoveryCodeCommand
{
    public const string CONTAINER_PLACEHOLDER = '<container name>';

    /**
     * @param string $where   where to run the command, which follows "read it in"
     * @param string $command the command, which shows the code
     */
    public function __construct(
        public string $where,
        public string $command,
    ) {}

    public static function forHost(HostPackageManager $host, string $codePath, string $hostName): self
    {
        return match (GoingBack::forHost($host)) {
            GoingBack::Windows => new self(
                'PowerShell run as administrator',
                'Get-Content -LiteralPath ' . self::powershellQuoted(str_replace('/', '\\', $codePath)),
            ),
            GoingBack::MacApp, GoingBack::Homebrew => new self('Terminal', 'cat ' . self::shellQuoted($codePath)),
            GoingBack::Docker => new self('a terminal', 'docker exec ' . self::container($hostName) . ' cat ' . self::shellQuoted($codePath)),
            GoingBack::Podman => new self('a terminal', 'podman exec ' . self::container($hostName) . ' cat ' . self::shellQuoted($codePath)),
            default => new self('a terminal', 'sudo cat ' . self::shellQuoted($codePath)),
        };
    }

    /**
     * The container's ID, which Docker and Podman give a container as its host name unless the
     * compose file or quadlet sets another, in its short form of 12 hexadecimal digits or in full.
     */
    private static function container(string $hostName): string
    {
        return preg_match('/^(?:[0-9a-f]{12}|[0-9a-f]{64})$/', $hostName) === 1 ? $hostName : self::CONTAINER_PLACEHOLDER;
    }

    /** A path as a POSIX shell reads it, in single quotes only when it holds more than plain characters. */
    private static function shellQuoted(string $path): string
    {
        return preg_match('#^[A-Za-z0-9/._-]+$#', $path) === 1 ? $path : "'" . str_replace("'", "'\\''", $path) . "'";
    }

    private static function powershellQuoted(string $path): string
    {
        return "'" . str_replace("'", "''", $path) . "'";
    }
}
