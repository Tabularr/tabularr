<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * Reads the `.installed.json` a finished install leaves behind.
 *
 * Split out of {@see ToolInstaller} because two callers need the same answer. The installer
 * asks whether a package is already current before spending 34 MB of someone's bandwidth,
 * and the settings page asks what the host has on every render. Only the installer needs a
 * downloader and an extractor, so the settings page does not construct either to read one
 * JSON file.
 *
 * The marker is written last, after the tree is in place, so its presence describes a
 * complete install rather than an attempted one. That is what lets this read be trusted
 * without probing the filesystem for the executables.
 *
 * Static, like {@see ManagedToolPaths} beside it, because this is a file format rather than
 * a collaborator and it holds no state worth injecting.
 */
final class ToolInstallMarker
{
    /**
     * The version recorded for a package, or null when nothing is installed.
     *
     * Null also covers a marker that is unreadable or malformed. An install whose marker
     * cannot be read supports no claim about it, and treating it as absent leads to a
     * re-install rather than to an "up to date" label over a broken tree.
     */
    public static function version(ToolPackage $package, ?string &$problem): ?string
    {
        $problem = null;
        $raw = @file_get_contents(ManagedToolPaths::markerPath($package));
        if (!is_string($raw)) {
            return null;
        }

        $decoded = Json::decodeValue($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::file('Tool installation marker', ManagedToolPaths::markerPath($package), $jsonError ?? 'Expected an array or object.', 'no installed version');
        }
        if (!is_array($decoded)) {
            return null;
        }

        $version = $decoded['version'] ?? null;

        return is_string($version) && $version !== '' ? $version : null;
    }
}
