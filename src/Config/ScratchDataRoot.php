<?php

declare(strict_types=1);

namespace App\Config;

/**
 * The config.json of a data root a tool makes for itself, such as a benchmark snapshot or a test's
 * own root, which names a port no Tabularr serves on.
 *
 * Tabularr publishes its events to the Mercure hub at the port its config.json names, and the
 * runner's idle memory release calls that port too. A copy of a config.json that names no port takes
 * the default, 7676, which is the port of the Tabularr installed on the same computer, so a script
 * booting Tabularr on such a root sends its task events to that install's hub. Port 1 is reserved,
 * nothing listens on it, and a call to it is refused at once.
 */
final class ScratchDataRoot
{
    public const int PORT = 1;

    private function __construct() {}

    /**
     * The config.json document with `server.port` set to {@see PORT}, `development_mode` and
     * `skip_update_backup` on, and everything else kept.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function config(array $document): array
    {
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $global['server.port'] = self::PORT;
        // The root holds throwaway data, so an update on it makes no backup first, which
        // skip_update_backup does only while development_mode is on.
        $global['development_mode'] = true;
        $global['skip_update_backup'] = true;
        $document['global_config'] = $global;

        return $document;
    }
}
