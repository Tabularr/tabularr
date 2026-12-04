<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Config\Config;
use App\Core\Files\AppDirectories;
use App\Core\Files\AppFileBoundary;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProgramFolders;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\UnicodeLower;

/**
 * The folders a task may never run on outside every library, whatever the user allowed.
 *
 * It refuses a filesystem root, the operating system's own directories, the app's
 * directories and the trash directory. It is asked about a target outside every library
 * before that target becomes a work folder. See docs/LIBRARY_ACCESS.md "The refusal list".
 *
 * Its own lists read paths without resolving them on disk, for the reason
 * {@see LibraryPathGuard::isInsideLibrary()} gives. {@see AppFileBoundary::folderRefusal()} then
 * asks the disk, because a loopback share or a subst drive names the same folder another way.
 * Every comparison is case-folded whatever the host, because a refusal list that errs refuses
 * rather than allows.
 */
class TaskTargetRefusalList
{
    /** The words a refusal uses for each {@see AppDirectories::configured()} label. */
    private const array APP_DIRECTORY_WORDS = [
        'Log'       => 'log directory',
        'Db'        => 'database directory',
        'DbBackup'  => 'backup directory',
        'Temp'      => 'temp directory',
        'Transcode' => 'transcode directory',
    ];

    public function __construct(private readonly Config $config) {}

    /** The sentence refusing a task on $path, or null when a task may run there. */
    public function refusal(string $path): ?string
    {
        // `/` alone normalizes to the empty string, which isAbsolute() does not accept.
        $unix = PathNormalizer::toUnix(trim($path));
        if (!str_starts_with($unix, '/') && preg_match('#^[A-Za-z]:#', $unix) !== 1) {
            return $path . ' is not an absolute path, so a task cannot run on it.';
        }

        $candidate = PathNormalizer::collapseTraversal($unix);

        if (self::isFilesystemRoot($candidate)) {
            return 'A task cannot run on ' . $path . ', because it is the root of a filesystem.';
        }

        foreach ($this->systemDirectories() as $directory) {
            if (self::isInsideOrEqual($candidate, $directory)) {
                return 'A task cannot run on ' . $path . ', because it is inside the operating system directory ' . $directory . '.';
            }
        }

        foreach ($this->custodyDirectories() as $words => $directory) {
            if (self::isInsideOrEqual($candidate, $directory)) {
                return 'A task cannot run on ' . $path . ', because it is inside ' . $words . ' ' . $directory . '.';
            }
            // A walk of a folder that holds one of these reaches it too.
            if (self::isInsideOrEqual($directory, $candidate)) {
                return 'A task cannot run on ' . $path . ', because it holds ' . $words . ' ' . $directory . '.';
            }
        }

        return AppFileBoundary::folderRefusal($path, $this->config, 'A task');
    }

    /**
     * The operating system directories on both path styles, so a path is judged by its own
     * form rather than by the host's.
     *
     * @return list<string>
     */
    private function systemDirectories(): array
    {
        $directories = [...ProgramFolders::POSIX_SYSTEM_DIRECTORIES, ...ProgramFolders::WINDOWS_SYSTEM_DIRECTORIES];
        foreach (ProgramFolders::WINDOWS_SYSTEM_VARIABLES as $variable) {
            $value = PathNormalizer::collapseTraversal(ProcessEnvironment::get($variable) ?? '');
            if ($value !== '' && !self::isFilesystemRoot($value)) {
                $directories[] = $value;
            }
        }

        return array_values(array_unique($directories));
    }

    /**
     * The directories holding Tabularr's own files or the user's files in its custody, keyed
     * by the words a refusal names them with.
     *
     * @return array<string, string>
     */
    private function custodyDirectories(): array
    {
        $directories = ["Tabularr's data root" => $this->config->getDataDir()];
        foreach (AppDirectories::configured($this->config) as $label => $directory) {
            $words = $label === 'Trash' ? 'the trash directory' : "Tabularr's " . (self::APP_DIRECTORY_WORDS[$label] ?? strtolower($label) . ' directory');
            $directories[$words] = $directory;
        }

        $normalized = [];
        foreach ($directories as $words => $directory) {
            $collapsed = PathNormalizer::collapseTraversal($directory);
            // A blank key means the feature is off or resolves under the data root, which is
            // already listed. A root here would refuse every path, and nothing configures one.
            if ($collapsed !== '' && !self::isFilesystemRoot($collapsed)) {
                $normalized[$words] = $collapsed;
            }
        }

        return $normalized;
    }

    /**
     * Whether a collapsed path is `/`, a drive root or a UNC share root.
     *
     * A collapsed `/` is the empty string, because the canonical form strips the trailing
     * separator.
     */
    private static function isFilesystemRoot(string $collapsed): bool
    {
        return $collapsed === ''
            || $collapsed === '/'
            || preg_match('#^[A-Za-z]:/?$#', $collapsed) === 1
            || preg_match('#^//[^/]+(?:/[^/]+)?$#', $collapsed) === 1;
    }

    /** Whether $path is $directory or sits under it, both collapsed, compared case-folded. */
    private static function isInsideOrEqual(string $path, string $directory): bool
    {
        $path = UnicodeLower::lower($path);
        $directory = rtrim(UnicodeLower::lower($directory), '/');
        if ($directory === '') {
            return false;
        }

        return $path === $directory || str_starts_with($path, $directory . '/');
    }
}
