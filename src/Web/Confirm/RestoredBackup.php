<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/**
 * What restoring a backup replaces, as its dialog lists it. The database is swapped whole, and
 * `config.<key>` names a key of config.json that the backup's copy replaces.
 */
enum RestoredBackup implements Consequence
{
    case Database;
    case Libraries;
    case Connections;
    case Preferences;

    /** What the restore keeps, above the list of what it replaces. */
    public const string DETAIL = 'No library file is touched, and folders, ports, and sign-in rules stay as they are now.'
        . ' The permissions of each connection stay as they are now too, and are off for a connection that comes back or moves to another address.'
        . ' Tasks that waited in the backup come back canceled, and a restore does not start while a task runs.'
        . ' A backup of the current state is made first unless ' . NameMark::OPEN . 'Backup Before Restore' . NameMark::CLOSE . ' is off.';

    public function text(): string
    {
        return match ($this) {
            self::Database => 'The database, with its titles, tags, presets, schedules, task history, sign-in account, and API tokens',
            self::Libraries => 'Libraries and their paths',
            self::Connections => 'Connections and their API keys',
            self::Preferences => 'Path mappings, and preferences such as log levels and worker counts',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Database => ['database'],
            self::Libraries => ['libraries'],
            self::Connections => ['connections'],
            self::Preferences => [
                'config.global_config.library_cache_size_mb', 'config.global_config.mediainfo_workers', 'config.global_config.minimum_log_level',
                'config.global_config.scan.parallel_enrichment_processes', 'config.global_config.skip_hidden', 'config.global_config.task_log_level',
                'config.global_config.tasks.max_parallel_workers', 'config.global_config.tdarr_cache_ttl', 'config.path_mappings',
            ],
        };
    }
}
