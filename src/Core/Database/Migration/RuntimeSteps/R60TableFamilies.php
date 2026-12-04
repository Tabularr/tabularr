<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\SchemaRenames;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Every runtime table's name starts with its family, and no name is a service's. Each table and
 * column is renamed in place, so every row stays. See CODING_STANDARDS "Schema naming".
 */
final class R60TableFamilies implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array TABLES = [
        'mediaserver_pending_reads'          => 'mediaserver_owed_reads',
        'job_file_list'                      => 'job_listed_files',
        'lidarr_artist_folders'              => 'mediamanager_artist_folders',
        'metadataprovider_conversion_misses' => 'metadataprovider_conversion_absences',
        'mediaserver_match_misses'           => 'mediaserver_unmatched_syncs',
        'embedded_subtitle_analysis_results' => 'cache_embedded_subtitle_analyses',
        'library_statistics'                 => 'cache_library_statistics',
        'recent_change_cursors'              => 'connection_change_cursors',
        'title_folder_tagged_subfolders'     => 'scan_tagged_subfolders',
        'title_folder_root_reads'            => 'mediamanager_root_reads',
    ];

    /** @var array<string, array<string, string>> */
    public const array COLUMNS = [
        'mediaserver_owed_reads'      => ['recorded_at' => 'owed_at', 'rescan_requested_at' => 'rescan_asked_at'],
        'mediamanager_artist_folders' => ['artist_id' => 'remote_artist_id'],
        'connection_change_cursors'   => ['connection_key' => 'connection_config_key'],
        'mediamanager_root_reads'     => ['root_folders' => 'root_folders_json'],
    ];

    /** @var array<string, array{name: string, create: string}> */
    public const array INDEXES = [
        'idx_job_file_list_media' => [
            'name'   => 'idx_job_listed_files_media',
            'create' => 'CREATE UNIQUE INDEX runtime.idx_job_listed_files_media ON job_listed_files(media_file_id, job_id) WHERE media_file_id > 0',
        ],
        'idx_job_file_list_state' => [
            'name'   => 'idx_job_listed_files_state',
            'create' => 'CREATE INDEX runtime.idx_job_listed_files_state ON job_listed_files(job_id, state, seq)',
        ],
        'idx_job_file_list_path' => [
            'name'   => 'idx_job_listed_files_path',
            'create' => 'CREATE INDEX runtime.idx_job_listed_files_path ON job_listed_files(job_id, job_file_id) WHERE media_file_id = 0',
        ],
        'idx_lidarr_artist_folders_artist' => [
            'name'   => 'idx_mediamanager_artist_folders_artist',
            'create' => 'CREATE INDEX runtime.idx_mediamanager_artist_folders_artist ON mediamanager_artist_folders(connection_id, remote_artist_id, checked_at)',
        ],
        'idx_mediaserver_pending_reads_next' => [
            'name'   => 'idx_mediaserver_owed_reads_next',
            'create' => 'CREATE INDEX runtime.idx_mediaserver_owed_reads_next ON mediaserver_owed_reads(next_read_at)',
        ],
        'idx_mediaserver_pending_reads_library' => [
            'name'   => 'idx_mediaserver_owed_reads_library',
            'create' => 'CREATE INDEX runtime.idx_mediaserver_owed_reads_library ON mediaserver_owed_reads(connection_id, remote_library_id) WHERE remote_library_id IS NOT NULL',
        ],
    ];

    public function targetVersion(): int
    {
        return 60;
    }

    public function describe(): string
    {
        return 'Renaming the tables and columns outside their family';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $renamed = (new SchemaRenames())->apply($main, RuntimeDatabase::SCHEMA_ALIAS, self::TABLES, self::COLUMNS, self::INDEXES);
        if ($renamed->isFailure()) {
            return $renamed;
        }

        return Result::success('Runtime tables and columns carry their family.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
