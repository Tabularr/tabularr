<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Net\IpRange;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProgramFolders;
use App\Core\Process\ToolPathSettings;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\UnicodeLower;

/**
 * The line between the user's files and the files that decide what the install runs.
 *
 * config.json holds the script task master switch, the tasks and scripts folders hold programs,
 * the tools folder holds the binaries every task starts, the rendered Caddyfile decides what the
 * server serves, and the program folder is the app. {@see ProgramFolders} and the folders listed
 * under `tools.trusted_folders` hold the programs a tool path may name. A web request that could
 * write any of them could run code the install never chose, so no library or import names them,
 * and the write doors docs/SECURITY.md "The script task master switch" lists refuse them.
 *
 * Two questions, because one path has many spellings. On Windows `\\localhost\C$\`, the machine's
 * own address, a local share and a subst drive all reach the same folder as `C:\`, and the service
 * runs as SYSTEM, so all of them write. {@see writeRefusal()} reads the spelling alone, because a
 * table asks it per row. {@see diskRefusal()} and {@see folderRefusal()} also ask the disk: they
 * follow links and compare each folder's device and inode with the protected folders', which is
 * the one answer no spelling changes. A library is judged when it is saved, and a write when it
 * happens.
 *
 * A library inside the data root stays allowed, as `/data/media` is in a container. A write
 * into one of the {@see SignInFolders} is refused, while a library there stays readable.
 * Every comparison is case-folded on every host, as a refusal list that errs should refuse.
 */
final class AppFileBoundary
{
    /** The computer's own name, read by {@see ownName()} once per process. */
    private static ?string $ownName = null;

    /** The top-level entries of the data root that only the app or a person at the server fills. */
    private const array APP_ENTRIES = ['config.json', 'tools', 'cache', '.config', '.local'];

    /** Where to stop walking up a path, which no real folder tree reaches. */
    private const int MAX_DEPTH = 64;

    private function __construct() {}

    /** The sentence refusing a write at $path by its spelling, or null when this boundary allows it. */
    public static function writeRefusal(string $path, Config $config): ?string
    {
        return self::writeBoundary($config)->refusal($path);
    }

    /**
     * The folders {@see writeRefusal()} compares against, built once for many paths.
     *
     * It holds what {@see writeBoundaryKey()} names and what the environment names. Nothing in
     * the app changes the environment while a process runs, as {@see ProgramFolders} says, so a
     * value kept under its key answers exactly as a fresh one would.
     */
    public static function writeBoundary(Config $config): WriteBoundary
    {
        $roots = self::dataRoots();
        $dataRoots = [];
        foreach ($roots as $root) {
            $dataRoots[] = ['root' => $root, 'entries' => self::withPrefixes(self::neverWritten($root))];
        }

        $exempt = [...$roots, self::comparisonKey(sys_get_temp_dir())];
        $installed = [];
        foreach (self::installedPrograms($config) as $folder) {
            $folderKey = self::comparisonKey($folder);
            if ($folderKey === '' || isset($installed[$folderKey])) {
                continue;
            }

            $inside = array_filter(
                $exempt,
                static fn(string $inner): bool => $inner !== $folderKey && self::isInsideOrEqual($inner, $folderKey),
            );
            $installed[$folderKey] = ['prefix' => rtrim($folderKey, '/') . '/', 'exempt' => self::withPrefixes($inside)];
        }

        $signIn = array_map(self::comparisonKey(...), SignInFolders::hostFolders());

        return new WriteBoundary($dataRoots, self::withPrefixes(self::programFolders()), $installed, self::withPrefixes($signIn));
    }

    /**
     * What {@see writeBoundary()} reads that can change while a process runs, as one cache key.
     *
     * The data root, the program folder, what each resolves to on disk, the temp folder and
     * `tools.trusted_folders` are all in it, so a value kept under an older key is never served.
     */
    public static function writeBoundaryKey(Config $config): string
    {
        $root = AppDataRoot::resolve();
        $program = AppDataRoot::programRoot();

        return hash('xxh128', implode("\0", [
            $root,
            (string) PathNormalizer::landingPath($root),
            $program,
            (string) PathNormalizer::landingPath($program),
            sys_get_temp_dir(),
            ...ToolPathSettings::trustedFoldersIn($config),
        ]));
    }

    /**
     * The sentence refusing a write at $path once the disk has been asked, or null.
     *
     * It is for the moment of a write, and for a directory a setting names. It resolves the
     * deepest part of the path that exists, then compares each folder's identity upward.
     */
    public static function diskRefusal(string $path, Config $config): ?string
    {
        $spelled = self::writeRefusal($path, $config);
        if ($spelled !== null) {
            return $spelled;
        }

        $real = self::resolvedSpelling($path);
        if ($real === false) {
            return 'Tabularr cannot write to ' . $path . ', because Tabularr cannot name the place it leads to.';
        }
        $resolved = $real === null ? null : self::writeRefusal($real, $config);
        if ($resolved !== null) {
            return $resolved;
        }

        if (self::reachesByIdentity($path, self::writeGuarded($config), self::dataRootIdentities())) {
            return 'Tabularr cannot write to ' . $path . ', because it reaches Tabularr\'s own files or a folder of installed programs by another name.';
        }

        return self::reachesByIdentity($path, self::identities(SignInFolders::hostFolders()), [])
            ? 'Tabularr cannot write to ' . $path . ', because it reaches a folder where ' . SignInFolders::REASON . '.'
            : null;
    }

    /**
     * The sentence refusing $path as something Import Files reads, or null when it may read it.
     *
     * It adds what an import may not read to {@see folderRefusal()}: anything in the data root,
     * and the {@see PrivateFolders}. $resolve also asks the disk for the real path, which a file a
     * walk found under a resolved source does not need, because the walk follows no link.
     */
    public static function importReadRefusal(string $path, bool $resolve = true): ?string
    {
        $spellings = [self::comparisonKey($path)];
        $real = $resolve ? self::resolvedSpelling($path) : null;
        if ($real === false) {
            return 'An import cannot use ' . $path . ', because Tabularr cannot name the place it leads to.';
        }
        if ($real !== null) {
            $spellings[] = self::comparisonKey($real);
        }

        foreach ($spellings as $spelling) {
            foreach (self::dataRoots() as $root) {
                if (self::isInsideOrEqual($spelling, $root)) {
                    return 'An import cannot use ' . $path . ', because it is inside Tabularr\'s data folder.';
                }
            }
            if (PrivateFolders::holds($spelling)) {
                return 'An import cannot use ' . $path . ', because it is in ' . PrivateFolders::REASON . '.';
            }
        }

        return null;
    }

    /**
     * The sentence refusing $path as a library, a work folder or an import source, or null when it
     * may be one. $subject names what is being refused.
     */
    public static function folderRefusal(string $path, Config $config, string $subject = 'A library or an import'): ?string
    {
        $spellings = [self::comparisonKey($path)];
        $real = self::resolvedSpelling($path);
        if ($real === false) {
            return $subject . ' cannot use ' . $path . ', because Tabularr cannot name the place it leads to.';
        }
        if ($real !== null) {
            $spellings[] = self::comparisonKey($real);
        }

        foreach ($spellings as $spelling) {
            $refusal = self::spelledFolderRefusal($spelling, $path, $config, $subject);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        if (self::holdsByIdentity($path, $config)) {
            return $subject . ' cannot use ' . $path . ', because it holds Tabularr\'s data folder or program folder under another name.';
        }

        return self::reachesByIdentity($path, self::folderGuarded($config), self::dataRootIdentities())
            ? $subject . ' cannot use ' . $path . ', because it reaches Tabularr\'s own files or a folder of installed programs by another name.'
            : null;
    }

    /**
     * $path in the form every comparison uses: forward slashes, `.` and `..` read out, lowercase,
     * without the `\\?\` and `\\.\` device prefixes, with a loopback admin share read as its drive,
     * and each segment without an NTFS stream or the trailing dots and spaces Windows drops.
     */
    public static function comparisonKey(string $path): string
    {
        $unix = PathNormalizer::toUnix(trim($path));
        $collapsed = PathNormalizer::collapseTraversal(self::withoutDevicePrefix($unix));
        $key = UnicodeLower::lower($collapsed);
        $key = self::loopbackShareAsDrive($key);
        $key = (string) preg_replace('#(?<!^[a-z]):[^/]*#', '', $key);
        $key = rtrim((string) preg_replace('#[. ]+(?=/|$)#', '', $key), '/');

        // A filesystem root collapses to nothing, and it holds every other path.
        return $key === '' && str_starts_with($unix, '/') ? '/' : $key;
    }

    /**
     * The folder entries refused by spelling, for one spelling of the candidate.
     */
    private static function spelledFolderRefusal(string $spelling, string $path, Config $config, string $subject): ?string
    {
        foreach (self::dataRoots() as $root) {
            if (self::isInsideOrEqual($root, $spelling)) {
                return $subject . ' cannot use ' . $path . ', because it holds Tabularr\'s data folder.';
            }
            foreach (self::appEntries($root) as $entry) {
                if (self::isInsideOrEqual($spelling, $entry)) {
                    return $subject . ' cannot use ' . $path . ', because it is inside Tabularr\'s own files in the data folder.';
                }
            }
        }
        foreach (self::programFolders() as $program) {
            if (self::isInsideOrEqual($program, $spelling)) {
                return $subject . ' cannot use ' . $path . ', because it holds Tabularr\'s program folder.';
            }
        }
        if (self::isInsideProgramFolder($spelling)) {
            return $subject . ' cannot use ' . $path . ', because it is inside Tabularr\'s program folder.';
        }
        foreach (self::trustedToolFolders($config) as $folder) {
            if (self::isInsideOrEqual($folder, $spelling)) {
                return $subject . ' cannot use ' . $path . ', because it holds a folder listed under tools.trusted_folders.';
            }
        }

        return self::isInsideInstalledPrograms($spelling, $config)
            ? $subject . ' cannot use ' . $path . ', because it is inside a folder of installed programs.'
            : null;
    }

    /**
     * Whether $path or a folder above it is one of $guarded by identity, stopping at the data root
     * or the system temp folder, which sit inside a guarded folder on some installs. Each stops by
     * spelling too, because a data root that boot has not created yet has no identity.
     *
     * @param array<string, true> $guarded
     * @param array<string, true> $stopAt
     */
    private static function reachesByIdentity(string $path, array $guarded, array $stopAt): bool
    {
        $current = PathNormalizer::toUnix(trim($path));
        $stopKeys = [...self::dataRoots(), self::comparisonKey(sys_get_temp_dir())];
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            if (in_array(self::comparisonKey($current), $stopKeys, true)) {
                return false;
            }

            $identity = self::identity($current);
            if ($identity !== null) {
                if (isset($stopAt[$identity]) && !isset($guarded[$identity])) {
                    return false;
                }
                if (isset($guarded[$identity])) {
                    return true;
                }
            }

            $parent = PathNormalizer::toUnix(dirname($current));
            if ($parent === $current || $parent === '.' || $parent === '') {
                return false;
            }
            $current = $parent;
        }

        return false;
    }

    /** Whether $path is, by identity, a folder holding the data root, the program folder or a listed folder. */
    private static function holdsByIdentity(string $path, Config $config): bool
    {
        $identity = self::identity(PathNormalizer::toUnix(trim($path)));
        if ($identity === null) {
            return false;
        }

        $held = [AppDataRoot::resolve(), AppDataRoot::programRoot(), ...self::trustedToolFolders($config)];
        foreach ($held as $folder) {
            $current = PathNormalizer::toUnix($folder);
            for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
                if (self::identity($current) === $identity) {
                    return true;
                }
                $parent = PathNormalizer::toUnix(dirname($current));
                if ($parent === $current || $parent === '.' || $parent === '') {
                    break;
                }
                $current = $parent;
            }
        }

        return false;
    }

    /**
     * The identities no write reaches.
     *
     * @return array<string, true>
     */
    private static function writeGuarded(Config $config): array
    {
        $paths = [AppDataRoot::programRoot(), ...self::installedPrograms($config)];
        foreach (self::dataRoots() as $root) {
            array_push($paths, ...self::neverWritten($root));
        }

        return self::identities($paths);
    }

    /**
     * The identities no library or import reaches.
     *
     * @return array<string, true>
     */
    private static function folderGuarded(Config $config): array
    {
        $paths = [AppDataRoot::programRoot(), ...self::installedPrograms($config)];
        foreach (self::dataRoots() as $root) {
            array_push($paths, ...self::appEntries($root));
        }

        return self::identities($paths);
    }

    /**
     * The data root and the system temp folder, where a walk upward stops.
     *
     * @return array<string, true>
     */
    private static function dataRootIdentities(): array
    {
        return self::identities([AppDataRoot::resolve(), sys_get_temp_dir()]);
    }

    /**
     * @param list<string> $paths
     * @return array<string, true>
     */
    private static function identities(array $paths): array
    {
        $identities = [];
        foreach ($paths as $path) {
            $identity = self::identity($path);
            if ($identity !== null) {
                $identities[$identity] = true;
            }
        }

        return $identities;
    }

    /**
     * The device and inode of $path, or null when it is absent or the filesystem reports no inode.
     * Measured on Windows as SYSTEM, every spelling of one folder reports the same pair, local
     * drive, subst drive, junction and loopback share alike.
     */
    private static function identity(string $path): ?string
    {
        clearstatcache(true, $path);
        $stat = @stat(WindowsLongPath::forPhp($path));
        if ($stat === false || $stat['ino'] === 0) {
            return null;
        }

        return $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Where the deepest existing part of $path lands, with the missing part put back, null when
     * nothing of it exists, or false when a part exists whose landing cannot be named.
     */
    private static function resolvedSpelling(string $path): string|false|null
    {
        $missing = '';
        $current = PathNormalizer::toUnix(trim($path));
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $real = PathNormalizer::landingPath($current);
            if ($real !== false) {
                return PathNormalizer::toUnix($real) . $missing;
            }
            if (file_exists(WindowsLongPath::forPhp($current))) {
                return false;
            }

            $parent = PathNormalizer::toUnix(dirname($current));
            if ($parent === $current || $parent === '.' || $parent === '') {
                return null;
            }
            $missing = '/' . basename($current) . $missing;
            $current = $parent;
        }

        return null;
    }

    /** The path without a Win32 device prefix, so `\\?\C:\x` reads as `C:\x`. */
    private static function withoutDevicePrefix(string $unix): string
    {
        $stripped = preg_replace('#^//[?.]/unc/#i', '//', $unix, 1, $count);
        if ($count === 1 && is_string($stripped)) {
            return $stripped;
        }

        return (string) preg_replace('#^//[?.]/(?=[a-z]:)#i', '', $unix);
    }

    /** `//localhost/c$/x` as `c:/x`, for the loopback names known without asking a resolver. */
    private static function loopbackShareAsDrive(string $key): string
    {
        if (!str_starts_with($key, '//')) {
            return $key;
        }

        if (preg_match('#^//([^/]+)/([a-z])\$(/.*)?$#', $key, $match) !== 1) {
            return $key;
        }

        return IpRange::isLoopbackHost($match[1]) || $match[1] === self::ownName()
            ? $match[2] . ':' . ($match[3] ?? '/')
            : $key;
    }

    /**
     * The computer's own name in lower case, read once per process. On Windows it is the name
     * GetComputerName gives, because gethostname() loads Winsock, and a run over paths on an
     * administrative share that had loaded it ended with 0xC0000409 after its work, one in six.
     */
    private static function ownName(): string
    {
        return self::$ownName ??= mb_strtolower(
            HostPlatform::current()->isWindows() ? php_uname('n') : (string) gethostname(),
            'UTF-8',
        );
    }

    /**
     * The data root as the app spells it and as the disk resolves it, since either can arrive.
     *
     * @return list<string>
     */
    private static function dataRoots(): array
    {
        $root = AppDataRoot::resolve();
        $real = PathNormalizer::landingPath($root);

        return array_values(array_unique($real === false ? [self::comparisonKey($root)] : [self::comparisonKey($root), self::comparisonKey($real)]));
    }

    /**
     * The program folder as the app spells it and as the disk resolves it.
     *
     * @return list<string>
     */
    private static function programFolders(): array
    {
        $root = AppDataRoot::programRoot();
        $real = PathNormalizer::landingPath($root);

        return array_values(array_unique($real === false ? [self::comparisonKey($root)] : [self::comparisonKey($root), self::comparisonKey($real)]));
    }

    /**
     * The paths under $root that no write through this boundary touches.
     *
     * @return list<string>
     */
    private static function neverWritten(string $root): array
    {
        return [
            $root . '/config.json',
            $root . '/tools',
            $root . '/runtime/caddyfile',
            ...array_map(static fn(string $folder): string => $root . '/' . $folder, AppDataRoot::HAND_FILLED_FOLDERS),
        ];
    }

    /**
     * Every top-level entry of $root the app keeps its own files in.
     *
     * @return list<string>
     */
    private static function appEntries(string $root): array
    {
        return array_map(
            static fn(string $entry): string => $root . '/' . $entry,
            [...self::APP_ENTRIES, ...AppDirectories::DATA_SUBDIRS, 'support', ...AppDataRoot::HAND_FILLED_FOLDERS],
        );
    }

    /**
     * The folders {@see ProgramFolders} protects and the ones listed by hand.
     *
     * @return list<string>
     */
    private static function installedPrograms(Config $config): array
    {
        return [...ProgramFolders::protectedFolders(), ...ToolPathSettings::trustedFoldersIn($config)];
    }

    /** @return list<string> */
    private static function trustedToolFolders(Config $config): array
    {
        return array_map(self::comparisonKey(...), ToolPathSettings::trustedFoldersIn($config));
    }

    /**
     * Whether $key sits in a folder of installed programs. The data root and the system temp folder
     * win over a folder that holds them, because the Windows service keeps its temp files under
     * `C:\Windows`, and a folder listed inside either still counts.
     */
    private static function isInsideInstalledPrograms(string $key, Config $config): bool
    {
        $exempt = [...self::dataRoots(), self::comparisonKey(sys_get_temp_dir())];
        foreach (self::installedPrograms($config) as $folder) {
            $folderKey = self::comparisonKey($folder);
            if (!self::isInsideOrEqual($key, $folderKey)) {
                continue;
            }

            $moreSpecific = array_filter(
                $exempt,
                static fn(string $inner): bool => $inner !== $folderKey
                    && self::isInsideOrEqual($inner, $folderKey)
                    && self::isInsideOrEqual($key, $inner),
            );
            if ($moreSpecific === []) {
                return true;
            }
        }

        return false;
    }

    /** Whether $key sits in the program folder. A data root kept beside `web/` and `bin/` is not program. */
    private static function isInsideProgramFolder(string $key): bool
    {
        foreach (self::dataRoots() as $root) {
            if (self::isInsideOrEqual($key, $root)) {
                return false;
            }
        }
        foreach (self::programFolders() as $program) {
            if (self::isInsideOrEqual($key, $program)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each folder keyed to itself with one trailing slash, without an empty folder, which holds nothing.
     *
     * @param array<array-key, string> $folders
     * @return array<string, string>
     */
    private static function withPrefixes(array $folders): array
    {
        $prefixes = [];
        foreach ($folders as $folder) {
            if ($folder !== '') {
                $prefixes[$folder] = rtrim($folder, '/') . '/';
            }
        }

        return $prefixes;
    }

    /** Whether $path is $directory or sits under it, both in {@see comparisonKey()} form. */
    private static function isInsideOrEqual(string $path, string $directory): bool
    {
        return $directory !== '' && ($path === $directory || str_starts_with($path, rtrim($directory, '/') . '/'));
    }
}
