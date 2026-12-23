<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;

/**
 * Asks the disk whether a media manager's files, none of which matched a file in the library, are
 * there at the paths Tabularr looks for them at.
 *
 * A file that is there has a right path mapping and was not added by a library scan yet, and one
 * that is not there is what a wrong path mapping looks like. The first file found answers for all
 * of them, so the disk is asked in small groups and about no more files than that takes. At most
 * {@see SettingsRegistry::SERVARR_DISK_CHECK_FILES} are asked about, because a connection can list
 * hundreds of thousands, and a wrong path mapping moves all of them.
 */
final readonly class ServarrFilesOnDisk
{
    /** How many paths one question to the disk names. */
    private const int GROUP = 50;

    public function __construct(private UnreachableRootGuard $guard) {}

    /**
     * True when one of the files is on the disk, false when none of them is, and the first path
     * the disk gave no answer for when none was found and one was not answered.
     *
     * @param list<list<string>> $files each file's local paths, as the path mappings give them
     */
    public function anyIsThere(array $files): bool|string
    {
        $silent = null;
        foreach (array_chunk(array_merge(...array_slice($files, 0, SettingsRegistry::SERVARR_DISK_CHECK_FILES)), self::GROUP) as $paths) {
            $answers = $this->guard->ask(array_map(static fn(string $path): array => [DiskOps::IS_FILE, $path], $paths));
            if (in_array(true, $answers, true)) {
                return true;
            }
            foreach ($paths as $index => $path) {
                $silent ??= array_key_exists($index, $answers) ? null : $path;
            }
        }

        return $silent ?? false;
    }
}
