<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Utils\Json;

/**
 * Whether an install holds what a person would lose with its data root: a library or a connection.
 *
 * `deploy/docker/entrypoint.sh` asks it, through `deploy/docker/holds-data.php`, before it tells a
 * container whose data goes with it what to do. A container that was restarted before anyone set it
 * up has a settings file and nothing in it, so it is given the line to add rather than the commands
 * that copy data out. The database is the one store of the libraries and the connections, and the
 * copy Tabularr writes beside config.json after every change of them says what it holds, while
 * config.json names them only in a version that kept them there too. The answer reads those two
 * files, so it needs neither the database nor an extension beyond the core JSON functions.
 */
final class InstallContents
{
    private function __construct() {}

    /**
     * Whether the settings file at `$configPath`, or the copy of the libraries and the connections
     * beside it, names a library or a connection, or null when either cannot be read, which a caller
     * counts as holding data.
     */
    public static function holdsData(string $configPath): ?bool
    {
        foreach ([$configPath, LibrariesAndConnectionsCopy::pathBeside($configPath)] as $path) {
            $named = self::namesALibraryOrAConnection($path);
            if ($named !== false) {
                return $named;
            }
        }

        return false;
    }

    private static function namesALibraryOrAConnection(string $path): ?bool
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            return is_file($path) ? null : false;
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
