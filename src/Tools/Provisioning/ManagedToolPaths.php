<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Process\ExternalTool;

/**
 * Where app-installed tools live, and the single authority on that layout.
 *
 * Everything sits under `<data root>/tools/` rather than under the program directory, for
 * three reasons. The data root survives upgrade and uninstall, so a 68 MB download is not
 * repeated every time the app is updated. The program directory is under `%ProgramFiles%`
 * and is not writable by the service account, while the data root is. It keeps state the
 * user could delete and re-fetch with every other piece of installation state.
 *
 * Layout, per package:
 *
 *     <data root>/tools/<package>/            the activated install
 *     <data root>/tools/<package>/.installed.json
 *     <data root>/tools/.staging/<package>-<unique>/   in-flight, read by nothing
 *     <data root>/tools/.downloads/<package>-<sha256>.part   what the next install goes on with
 *
 * Staging, as the unfinished downloads, is a sibling of the activated directories rather than a child of one, so a
 * half-extracted tree cannot be mistaken for an install. Discovery looks only at
 * `<package>/`, and an interrupted run leaves nothing there. The sibling placement also
 * guarantees staging and target share a volume, which makes activation a `rename()`, so a
 * reader sees either the previous install or the new one and never a mixture.
 */
final class ManagedToolPaths
{
    /**
     * Marker filename, written last, after the tree is in place.
     *
     * The dot prefix keeps it out of the way of the package's own files. Its content records
     * version, source and hash, so the installed version and its origin are answerable
     * offline. Its presence makes a re-run a no-op, which makes the installer safe to invoke
     * from an installer checkbox, a button and a command line without coordinating between
     * them.
     */
    public const string MARKER_FILE = AppDataRoot::TOOL_RECORD_FILE;

    /** The root of every managed tool install. */
    public static function root(): string
    {
        return AppDataRoot::resolve() . DIRECTORY_SEPARATOR . AppDataRoot::TOOLS_FOLDER;
    }

    /** The activated directory for one package. */
    public static function packageDir(ToolPackage $package): string
    {
        return self::root() . DIRECTORY_SEPARATOR . $package->value;
    }

    /** The install marker for one package. */
    public static function markerPath(ToolPackage $package): string
    {
        return self::packageDir($package) . DIRECTORY_SEPARATOR . self::MARKER_FILE;
    }

    /** The parent of all in-flight extractions. */
    public static function stagingRoot(): string
    {
        return self::root() . DIRECTORY_SEPARATOR . AppDataRoot::TOOL_STAGING_FOLDER;
    }

    /** Where {@see UnfinishedDownloads} keeps what an install has not finished yet. */
    public static function downloadsRoot(): string
    {
        return self::root() . DIRECTORY_SEPARATOR . AppDataRoot::TOOL_DOWNLOADS_FOLDER;
    }

    /**
     * The absolute path a managed copy of `$tool` would occupy, or null when the tool is
     * not something this catalog installs.
     *
     * This answers a question about layout, not about the filesystem. Callers that need to
     * know whether the file is there, chiefly {@see \App\Core\Process\ToolLocator}, do their
     * own runnable check, because a path that exists and a path that will execute are
     * different questions.
     */
    public static function executablePath(ExternalTool $tool, ToolDownloadCatalog $catalog): ?string
    {
        $package = ToolPackage::forTool($tool);
        if ($package === null) {
            return null;
        }

        $relative = $catalog->find($package)?->executablePath($tool);
        if ($relative === null) {
            return null;
        }

        return self::packageDir($package) . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
