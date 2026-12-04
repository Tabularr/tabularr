<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\ProcessOwner;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * The folders an administrator installs programs in, which no web request may write.
 *
 * {@see \App\Core\Files\AppFileBoundary} refuses a write or a library in {@see protectedFolders()},
 * and {@see ToolPathTrust} lets a tool run from {@see pathFolders()} and {@see installFolders()}.
 * The two lists stand together, because a folder counts as proof of an administrator's choice
 * only when the app refuses to write it.
 *
 * Every entry is in the unix form {@see PathNormalizer::collapseTraversal()} gives. The answer
 * reads the environment each time, because nothing in the app changes these variables.
 */
final class ProgramFolders
{
    /** The POSIX directories a service account may hold more rights over than its user. */
    public const array POSIX_SYSTEM_DIRECTORIES = ['/etc', '/usr', '/bin', '/sbin', '/boot', '/proc', '/sys', '/dev'];

    /** The Windows directories under their default names, refused whatever the environment says. */
    public const array WINDOWS_SYSTEM_DIRECTORIES = ['C:/Windows', 'C:/Program Files', 'C:/Program Files (x86)'];

    /** The environment variables naming the Windows directories on an install that moved them. */
    public const array WINDOWS_SYSTEM_VARIABLES = ['SystemRoot', 'windir', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432'];

    /** The variables naming the Windows folders that hold installed programs and no system files. */
    private const array WINDOWS_PROGRAM_VARIABLES = ['ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432'];

    /** The Windows folder default, for the machine that sets none of those variables. */
    private const array WINDOWS_PROGRAM_DIRECTORIES = ['C:/Program Files', 'C:/Program Files (x86)'];

    /** The POSIX directories a package manager installs a program in. */
    private const array POSIX_PROGRAM_DIRECTORIES = ['/usr', '/bin', '/sbin', '/snap'];

    private function __construct() {}

    /**
     * Whether this account can write to the system folders, so its write permission proves nothing.
     *
     * The Windows service runs as SYSTEM and a Windows user may be an administrator, and PHP's
     * is_writable() answers from the file's attributes there, so Windows always counts.
     */
    public static function accountWritesEverything(): bool
    {
        return HostPlatform::current()->isWindows() || ProcessOwner::effectiveUid() === 0;
    }

    /**
     * The folders no write and no library may reach.
     *
     * The system folders apply only where the account could write them, because on any other host
     * the operating system already refuses, and a library at `/usr/share/media` is not a danger.
     * A folder on PATH applies on every host, because a blank tool setting runs what it finds there.
     *
     * @return list<string>
     */
    public static function protectedFolders(): array
    {
        $system = [];
        if (self::accountWritesEverything()) {
            $system = HostPlatform::current()->isWindows()
                ? [...self::windowsSystemFolders(), ...self::installFolders()]
                : [...self::POSIX_SYSTEM_DIRECTORIES, ...self::installFolders()];
        }

        return self::unique([...$system, ...self::pathFolders()]);
    }

    /**
     * The Windows system folders under their default names and their configured ones.
     *
     * @return list<string>
     */
    public static function windowsSystemFolders(): array
    {
        return self::unique([...self::WINDOWS_SYSTEM_DIRECTORIES, ...self::fromVariables(self::WINDOWS_SYSTEM_VARIABLES)]);
    }

    /**
     * The absolute folders on PATH, without a filesystem root, which would protect every path.
     *
     * @return list<string>
     */
    public static function pathFolders(): array
    {
        $folders = [];
        foreach (explode(PATH_SEPARATOR, ProcessEnvironment::get('PATH') ?? '') as $entry) {
            $folder = PathNormalizer::collapseTraversal(trim($entry, " \t\""));
            if (self::isAbsoluteFolder($folder)) {
                $folders[] = $folder;
            }
        }

        return $folders;
    }

    /**
     * Where programs are installed, which is where a tool may run from on a host whose write
     * permission proves nothing.
     *
     * @return list<string>
     */
    public static function installFolders(): array
    {
        if (!HostPlatform::current()->isWindows()) {
            return self::POSIX_PROGRAM_DIRECTORIES;
        }

        $folders = [...self::WINDOWS_PROGRAM_DIRECTORIES, ...self::fromVariables(self::WINDOWS_PROGRAM_VARIABLES)];
        $programData = ProcessEnvironment::get('ProgramData');
        if ($programData !== null && $programData !== '') {
            $folders[] = PathNormalizer::collapseTraversal($programData) . '/chocolatey';
        }

        return $folders;
    }

    /**
     * @param list<string> $variables
     * @return list<string>
     */
    private static function fromVariables(array $variables): array
    {
        $folders = [];
        foreach ($variables as $variable) {
            $folder = PathNormalizer::collapseTraversal(ProcessEnvironment::get($variable) ?? '');
            if (self::isAbsoluteFolder($folder)) {
                $folders[] = $folder;
            }
        }

        return $folders;
    }

    /** Whether a collapsed path names an absolute folder that is not a filesystem root. */
    private static function isAbsoluteFolder(string $folder): bool
    {
        if ($folder === '' || $folder === '/' || preg_match('#^[A-Za-z]:/?$#', $folder) === 1) {
            return false;
        }

        return str_starts_with($folder, '/') || preg_match('#^[A-Za-z]:/#', $folder) === 1;
    }

    /**
     * @param list<string> $folders
     * @return list<string>
     */
    private static function unique(array $folders): array
    {
        return array_values(array_unique($folders));
    }
}
