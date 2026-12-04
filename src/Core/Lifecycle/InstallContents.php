<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\Utils\Json;

/**
 * Whether an install holds what a person would lose with its data root: a library or a connection.
 *
 * `deploy/docker/entrypoint.sh` asks it, through `deploy/docker/holds-data.php`, before it tells a
 * container whose data goes with it what to do. A container that was restarted before anyone set it
 * up has a settings file and nothing in it, so it is given the line to add rather than the commands
 * that copy data out. Both live in config.json, so the answer reads that file alone, and needs neither
 * the database nor an extension beyond the core JSON functions.
 */
final class InstallContents
{
    private function __construct() {}

    /**
     * Whether the settings file at `$configPath` names a library or a connection, or null when it
     * cannot be read as a settings file, which a caller counts as holding data.
     */
    public static function holdsData(string $configPath): ?bool
    {
        $text = @file_get_contents($configPath);
        if ($text === false) {
            return is_file($configPath) ? null : false;
        }
        $error = null;
        $document = Json::decodeValue(Json::withoutBom($text), $error);
        if (!is_array($document)) {
            return null;
        }
        foreach (['libraries', 'connections'] as $key) {
            if (is_array($document[$key] ?? null) && $document[$key] !== []) {
                return true;
            }
        }

        return false;
    }
}
