<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * The one command that prints a fresh install's claim code again, as each kind of install takes it.
 *
 * The closing report of a package, provisioning's own lines, and the claim page all name the
 * command through this class, so a person reads the same command wherever they look for the
 * code. `deploy/docker/entrypoint.sh` and the last page of Windows Setup cannot call PHP, so
 * they spell the same commands themselves, and `InstallTextsFollowTheCodeTest` holds them to
 * the ones built here.
 *
 * It stays extension-free, because provisioning and the closing report run on a bare bundle
 * with no php.ini.
 */
final readonly class ClaimCodeCommand
{
    /** The name that the shipped `compose.yaml` and quadlet give the container. */
    public const string CONTAINER_NAME = 'tabularr';

    /** Where the `.deb`, the `.rpm`, and the Arch package keep the file. */
    public const string LINUX_PACKAGE_FILE = '/var/lib/tabularr/claim-code.txt';

    private function __construct() {}

    /**
     * The command for an install that runs on the computer itself.
     *
     * @param string $home The home folder the server runs with, which shortens a Mac's path to `~`.
     */
    public static function forFile(string $file, HostPlatform $platform, string $home): string
    {
        return match ($platform) {
            HostPlatform::Windows => 'Get-Content ' . self::powershell(PathNormalizer::forDisplay($file)),
            HostPlatform::MacOs   => 'cat ' . self::shell($file, $home),
            default               => 'sudo cat ' . self::shell($file, ''),
        };
    }

    /**
     * The command for a container, which is run on the computer that runs the container.
     *
     * It reads the file rather than the log, because the file holds the code alone, and the
     * same command works in a Linux shell, on a Mac, and in PowerShell.
     */
    public static function forContainer(string $file, bool $podman): string
    {
        return ($podman ? 'podman' : 'docker') . ' exec ' . self::CONTAINER_NAME . ' cat ' . self::shell($file, '');
    }

    /**
     * Whether the command for this file tells a stranger nothing about the computer.
     *
     * The claim page answers every visitor of a fresh install, and a path can name an account or
     * a folder of the user's. The place where a package keeps the file is in every guide, and
     * a Mac's path is shortened to `~`, so those two name nothing.
     *
     * @param string $programData Windows' folder for program data, which the installer puts the data root in.
     */
    public static function namesNothingPrivate(string $file, HostPlatform $platform, string $home, string $programData): bool
    {
        $file = PathNormalizer::toUnix($file);

        return match ($platform) {
            HostPlatform::Windows => $programData !== ''
                && strtolower($file) === strtolower(PathNormalizer::stripTrailingSlash(PathNormalizer::toUnix($programData)) . '/Tabularr/claim-code.txt'),
            HostPlatform::MacOs   => rtrim($home, '/') !== '' && str_starts_with($file, rtrim($home, '/') . '/'),
            default               => $file === self::LINUX_PACKAGE_FILE,
        };
    }

    /**
     * The path as PowerShell takes it, quoted only when it has to be. PowerShell also ends a quoted
     * text at the four quotation marks Unicode has beside the apostrophe.
     */
    private static function powershell(string $path): string
    {
        return preg_match('~^[\w:\\\\.\-]+$~', $path) === 1 ? $path : "'" . preg_replace("~['\u{2018}-\u{201B}]~u", '$0$0', $path) . "'";
    }

    /**
     * The path as a shell takes it, under `~` where it is in the home folder.
     *
     * A backslash keeps the character after it, except a line break, which a shell then reads as a
     * line that goes on, so a line break stands inside single quotes, which keep every byte as it is.
     * The command is also pasted into a terminal, which reads every other control character as a
     * key: a carriage return becomes a line break, and a byte such as Ctrl+C or Delete is never
     * typed at all. Each of those is therefore written as the text `"$(printf '\r')"`, which both
     * sh and bash read as that one byte. Debian's sh is dash, which cannot read `$'\r'`.
     */
    private static function shell(string $path, string $home): string
    {
        $home = rtrim($home, '/');
        $tilde = $home !== '' && str_starts_with($path, $home . '/') ? '~' : '';
        $rest = $tilde === '' ? $path : substr($path, strlen($home));

        // A letter of any language needs no backslash. A path that is not UTF-8 is escaped byte by byte.
        return $tilde . (preg_replace_callback('~(\p{Cc}+)|([^\w/.\-])~u', self::quoted(...), $rest)
            ?? preg_replace_callback('~([\x00-\x1F\x7F]+)|([^\w/.\-])~', self::quoted(...), $rest));
    }

    /**
     * One match of shell()'s pattern as a shell takes it: a run of control characters, the first
     * group, and any other character, the second, after a backslash. In the run, a line break and
     * a control character of more than one byte stand inside single quotes, and every other byte
     * is printed by `printf`.
     *
     * @param array<array-key, string> $match
     */
    private static function quoted(array $match): string
    {
        if (isset($match[2])) {
            return '\\' . $match[2];
        }

        $pieces = preg_split('~([\x00-\x09\x0B-\x1F\x7F]+)~', $match[1], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $out = '';
        foreach ($pieces === false ? [$match[1]] : $pieces as $piece) {
            $out .= preg_match('~^[\x00-\x09\x0B-\x1F\x7F]~', $piece) === 1
                ? '"$(printf \'' . implode('', array_map(self::printfEscape(...), str_split($piece))) . '\')"'
                : "'" . $piece . "'";
        }

        return $out;
    }

    /** One control byte as `printf` writes it in its format: `\r` and `\t` by name, any other in octal. */
    private static function printfEscape(string $byte): string
    {
        return match ($byte) {
            "\r"    => '\r',
            "\t"    => '\t',
            default => sprintf('\%03o', ord($byte)),
        };
    }
}
