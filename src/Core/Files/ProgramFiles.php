<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The file name extensions a system runs as a program when someone opens the file, and the
 * folder names it opens as one.
 *
 * It is the one list of them. Upload Files refuses a name it holds while script tasks are
 * off, because a signed-in user is trusted with the library and not with the host. The
 * match is on the last extension, ignoring case, so `Film.mkv` passes and `run.CMD` does
 * not. A list is never complete, so the sign-in folder refusals in {@see SignInFolders}
 * and the script master switch stay the boundary. See docs/SECURITY.md "The script task
 * master switch". The desktop opener asks `App\Library\Extensions\OpenableFiles` instead,
 * which opens a short list of file types and refuses every other.
 */
final class ProgramFiles
{
    /**
     * Windows programs, scripts, installers and shortcuts, then the scripts and launchers
     * of Linux and macOS.
     *
     * @var list<string>
     */
    public const array EXTENSIONS = [
        'appref-ms', 'application', 'appx', 'appxbundle', 'bat', 'chm', 'cmd', 'com', 'cpl',
        'diagcab', 'exe', 'hta', 'inf', 'jar', 'js', 'jse', 'library-ms', 'lnk', 'msc', 'msi',
        'msix', 'msixbundle', 'msp', 'pif', 'ps1', 'psm1', 'reg', 'scf', 'scr', 'sct',
        'search-ms', 'settingcontent-ms', 'url', 'vbe', 'vbs', 'ws', 'wsc', 'wsf', 'wsh', 'xll',
        'app', 'appimage', 'bash', 'command', 'csh', 'desktop', 'fish', 'ksh', 'mpkg', 'pkg',
        'pl', 'py', 'pyw', 'rb', 'run', 'sh', 'terminal', 'tool', 'workflow', 'zsh',
    ];

    /**
     * The folder name extensions macOS runs or installs as a program bundle when someone
     * opens the folder.
     *
     * @var list<string>
     */
    public const array BUNDLE_EXTENSIONS = [
        'action', 'app', 'appex', 'bundle', 'component', 'framework', 'kext', 'mdimporter', 'mpkg',
        'osax', 'pkg', 'plugin', 'prefpane', 'qlgenerator', 'saver', 'scptd', 'service', 'wdgt',
        'workflow', 'xpc',
    ];

    /** Windows opens a folder named `name.{CLSID}` as the shell object the class id names. */
    private const string CLASS_ID_FOLDER = '/\.\{[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\}$/i';

    /** Whether `$name`, a file name without its folder, ends in a program extension. */
    public static function isProgram(string $name): bool
    {
        foreach (self::extensions($name) as $extension) {
            if (in_array($extension, self::EXTENSIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a folder named `$name` opens as a program: a macOS bundle or a Windows class id folder. */
    public static function isProgramFolder(string $name): bool
    {
        foreach (self::readings($name) as $reading) {
            if (preg_match(self::CLASS_ID_FOLDER, $reading) === 1
                || in_array(self::extensionOf($reading), self::BUNDLE_EXTENSIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last extension of each reading of `$name`, lowercase, or an empty string for a
     * reading with none. A caller judging the name asks about every reading.
     *
     * @return list<string>
     */
    public static function extensions(string $name): array
    {
        return array_map(self::extensionOf(...), self::readings($name));
    }

    /**
     * The name as Linux and macOS open it, then as Windows opens it, read twice.
     *
     * Windows opens `run.cmd.`, `run.cmd ` and the stream `run.cmd::$DATA` as `run.cmd`, so
     * the name is read without its trailing dots and spaces, and again without what follows
     * a colon. Linux and macOS keep the name as given, so `Film.mkv.` has no extension there.
     *
     * @return list<string>
     */
    private static function readings(string $name): array
    {
        $beforeColon = strstr($name, ':', true);

        return [$name, rtrim($name, '. '), rtrim($beforeColon === false ? $name : $beforeColon, '. ')];
    }

    private static function extensionOf(string $reading): string
    {
        $dot = strrpos($reading, '.');

        return $dot === false ? '' : strtolower(substr($reading, $dot + 1));
    }
}
