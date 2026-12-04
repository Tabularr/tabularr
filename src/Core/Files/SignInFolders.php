<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\PathNormalizer;

/**
 * The folders and files the operating system runs or trusts when someone signs in, which no
 * write through {@see AppFileBoundary} reaches.
 *
 * A program in a Startup folder, a PowerShell or shell profile, a launch agent, a Linux
 * desktop's autostart entry or user service, or an SSH key acts as the person who signs in
 * next. A library may still sit in one and be read, and every
 * write into it is refused. See docs/SECURITY.md "Folders that run programs at sign-in".
 *
 * A folder run matches wherever it appears in a path, so one rule covers every account's
 * profile without listing them. {@see hostFolders()} adds this account's own spellings, which
 * {@see AppFileBoundary::diskRefusal()} also compares by identity.
 */
final class SignInFolders
{
    /** The end of every refusal sentence this list gives. */
    public const string REASON = 'the system runs or trusts what it holds when someone signs in';

    /** Folder runs refused wherever they appear, in {@see AppFileBoundary::comparisonKey()} form. */
    private const array FOLDER_RUNS = [
        'microsoft/windows/start menu/programs/startup',
        'documents/windowspowershell',
        'documents/powershell',
        '.ssh',
        'library/launchagents',
        '.config/autostart',
        '.config/systemd/user',
    ];

    /** The startup files a login or interactive shell reads from a home folder. */
    private const array SHELL_PROFILES = [
        '.profile',
        '.bash_profile',
        '.bash_login',
        '.bashrc',
        '.zshenv',
        '.zprofile',
        '.zshrc',
        '.zlogin',
    ];

    private function __construct() {}

    /** Whether $key, in {@see AppFileBoundary::comparisonKey()} form, is in or under a sign-in folder by its spelling. */
    public static function holdsSpelling(string $key): bool
    {
        if ($key === '' || $key === '/') {
            return false;
        }

        $padded = '/' . trim($key, '/') . '/';
        foreach (self::FOLDER_RUNS as $run) {
            if (str_contains($padded, '/' . $run . '/')) {
                return true;
            }
        }

        foreach (explode('/', trim($key, '/')) as $segment) {
            if (in_array($segment, self::SHELL_PROFILES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * This account's and this machine's sign-in folders and files, as the environment names them.
     *
     * The folder runs already match these spellings. The list exists for the folders no run
     * covers, such as `C:\ProgramData\ssh`, and for an identity comparison that sees another
     * name for the same folder.
     *
     * @return list<string>
     */
    public static function hostFolders(): array
    {
        $folders = [];
        foreach (self::programDataFolders() as $programData) {
            $folders[] = $programData . '/ssh';
            $folders[] = $programData . '/Microsoft/Windows/Start Menu/Programs/StartUp';
        }

        $appData = self::variable('APPDATA');
        if ($appData !== null) {
            $folders[] = $appData . '/Microsoft/Windows/Start Menu/Programs/Startup';
        }

        foreach (self::homeFolders() as $home) {
            $folders[] = $home . '/.ssh';
            $folders[] = $home . '/Documents/WindowsPowerShell';
            $folders[] = $home . '/Documents/PowerShell';
            $folders[] = $home . '/Library/LaunchAgents';
            $folders[] = $home . '/.config/autostart';
            $folders[] = $home . '/.config/systemd/user';
            foreach (self::SHELL_PROFILES as $profile) {
                $folders[] = $home . '/' . $profile;
            }
        }

        return array_values(array_unique($folders));
    }

    /**
     * The machine-wide program data folder under its default name and its configured one.
     *
     * @return list<string>
     */
    private static function programDataFolders(): array
    {
        $folders = ['C:/ProgramData'];
        $configured = self::variable('ProgramData');
        if ($configured !== null) {
            $folders[] = $configured;
        }

        return array_values(array_unique($folders));
    }

    /**
     * The account's home folder as Windows and POSIX each name it.
     *
     * @return list<string>
     */
    public static function homeFolders(): array
    {
        $folders = [];
        foreach (['USERPROFILE', 'HOME'] as $name) {
            $folder = self::variable($name);
            if ($folder !== null) {
                $folders[] = $folder;
            }
        }

        return array_values(array_unique($folders));
    }

    /** An absolute folder an environment variable names, in collapsed form, or null. */
    private static function variable(string $name): ?string
    {
        $folder = PathNormalizer::collapseTraversal(trim(ProcessEnvironment::get($name) ?? '', " \t\""));
        if ($folder === '' || $folder === '/' || preg_match('#^[A-Za-z]:/?$#', $folder) === 1) {
            return null;
        }

        return str_starts_with($folder, '/') || preg_match('#^[A-Za-z]:/#', $folder) === 1 ? $folder : null;
    }
}
