<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Core\Utils\PathNormalizer;

/**
 * The one list of the directories the app owns.
 *
 * It holds the data root with its fixed subdirectories, and the configured log, database,
 * backup, temp and transcode directories, which a deployment may point anywhere. Two
 * consumers read it. {@see \App\Config\Loading\DirectoryValidator} checks at boot that each
 * one exists, and {@see WritePolicy} treats a path inside one as always writable, because
 * read only is about the user's files rather than the app's own state.
 *
 * The trash directory is in {@see configured()} and not in {@see ownedPaths()}. It holds the
 * user's files on the user's media filesystem, so a read-only install must neither move more
 * of them into it nor delete them out of it on a retention timer. It is still a configured
 * directory that has to exist, which is what the boot check asks.
 *
 * Containment is a prefix test against each named directory rather than against the data
 * root as a whole. A library at `/data/media` inside a Docker data root is a normal layout,
 * so a data root that owned everything beneath it would make read-only access inert on that
 * install. A library that holds the data root is refused when it is saved, through
 * {@see AppFileBoundary}, and a hand-edited one still finds the app
 * directory prefix the longer one, which wins.
 *
 * It is static and takes {@see Config} as an argument, like {@see \App\Config\AppDataRoot}
 * and {@see \App\Config\LibraryPathMatcher}, because `DirectoryValidator` runs before the
 * container exists.
 */
final class AppDirectories
{
    /**
     * The fixed subdirectories created under the data root.
     *
     * There is no `trash` here. Trash defaults to a folder inside each library, so a trash move
     * stays on the media filesystem.
     */
    public const array DATA_SUBDIRS = ['logs', 'databases', 'temp', 'transcode', 'backups', 'runtime'];

    /**
     * The subdirectories of the data root the app owns.
     *
     * It is {@see DATA_SUBDIRS} plus `support`, which holds sanitized support exports and is
     * created on demand rather than at boot, so the two lists are not one.
     */
    private const array OWNED_SUBDIRS = [...self::DATA_SUBDIRS, 'support'];

    /**
     * The {@see probed()} labels whose directory the app cannot run correctly without.
     *
     * @var list<string>
     */
    private const array CRITICAL_LABELS = ['Db', 'Runtime'];

    private function __construct() {}

    /**
     * The directories a deployment configured, keyed by the label a boot message uses.
     *
     * A value may be empty, meaning the deployment left the key blank and the app resolved
     * a default under the data root, or, for trash, that each library supplies its own root.
     *
     * @return array<string, string>
     */
    public static function configured(Config $config): array
    {
        return [
            'Log'       => $config->getLogDir(),
            'Db'        => $config->getDbDir(),
            'DbBackup'  => $config->getDbBackupDir(),
            'Trash'     => $config->getTrashDir(),
            'Temp'      => $config->getTempDir(),
            'Transcode' => $config->getTranscodeDir(),
        ];
    }

    /**
     * The directories a boot-time write probe visits, keyed by the label a boot message and
     * a health row use.
     *
     * It is {@see configured()} plus the runtime subdirectory of the data root. Runtime is
     * not configurable, so it is absent from that list, and it holds the sessions, the pid
     * markers and the detached workers' logs, which makes it one of the two the app cannot
     * run correctly without.
     *
     * The runtime path is derived from {@see Config::getDataDir()} rather than from
     * {@see \App\Config\AppDataRoot} directly, because that is the root the boot check
     * creates the subdirectories under, and probing a directory nothing created would report
     * a fault about a path this install does not use.
     *
     * A value may be empty, meaning the deployment uses trash inside each library.
     * The caller skips those, because there is no directory to probe.
     *
     * @return array<string, string>
     */
    public static function probed(Config $config): array
    {
        $dataDir = $config->getDataDir();

        return self::configured($config) + [
            'Runtime' => $dataDir === '' ? '' : PathNormalizer::normalize($dataDir . '/runtime'),
        ];
    }

    /**
     * Whether the installation is broken rather than one feature degraded when the directory
     * behind $label cannot be written.
     *
     * The line is about the app rather than about how annoyed the user should be, which is
     * the rule {@see \App\Core\Health\HealthSeverity} states. Databases and runtime carry
     * the state every part of the app reads, so an install that cannot write them is in a bad
     * state as a whole. Logs, backups, temp, transcode and trash each stop one feature, and
     * the row names which.
     */
    public static function isCritical(string $label): bool
    {
        return in_array($label, self::CRITICAL_LABELS, true);
    }

    /**
     * Every directory the app may write into whatever the library access setting says,
     * normalized and deduplicated.
     *
     * @return list<string>
     */
    public static function ownedPaths(Config $config): array
    {
        // The data root itself is not in this list. Everything beneath it is not the app's:
        // a library configured at `<data root>/media` is the user's, and treating the root
        // as owned would let every task write there while the install said read only.
        $paths = [];
        foreach (self::OWNED_SUBDIRS as $subdirectory) {
            $paths[] = PathNormalizer::normalize($config->getDataDir() . '/' . $subdirectory);
        }

        foreach (self::configured($config) as $label => $directory) {
            if ($label === 'Trash' || $directory === '') {
                continue;
            }
            $paths[] = PathNormalizer::normalize($directory);
        }

        return array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== '')));
    }

    /**
     * The app directories an edit in place may reach: the temp and the transcode directory.
     *
     * A tool edits the app's own copies of a media file there, and nothing else the app owns is
     * a media or subtitle file, so a library link into a database or a log is refused.
     *
     * @return list<string>
     */
    public static function inPlaceEditPaths(Config $config): array
    {
        $paths = array_map(PathNormalizer::normalize(...), [$config->getTempDir(), $config->getTranscodeDir()]);

        return array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== '')));
    }

    /** Whether $path is one of the app's own directories or sits inside one. */
    public static function contains(Config $config, string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return false;
        }

        foreach (self::ownedPaths($config) as $owned) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($owned, $normalized)) {
                return true;
            }
        }

        return false;
    }
}
