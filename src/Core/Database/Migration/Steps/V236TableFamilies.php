<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\SchemaRenames;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v235 to v236: every table's name starts with its family, and no name is a service's.
 *
 * Each table and column is renamed in place, so every row stays. See CODING_STANDARDS
 * "Schema naming".
 */
final class V236TableFamilies implements MigrationStep
{
    /** @var array<string, string> */
    public const array TABLES = [
        'servarr_custom_formats'    => 'mediamanager_custom_formats',
        'metadata_merge_debts'      => 'scan_owed_merges',
        'owed_title_merges'         => 'media_title_owed_merges',
        'tag_pushes'                => 'tag_owed_pushes',
        'title_folder_keeps'        => 'media_title_folder_choices',
        'moved_title_pairs'         => 'media_title_move_pairs',
        'rejected_staged_outputs'   => 'staged_output_rejections',
        'mediamanager_title_probes' => 'mediamanager_title_absences',
    ];

    /** @var array<string, array<string, string>> */
    public const array COLUMNS = [
        'mediamanager_custom_formats'      => ['custom_format_id' => 'remote_id'],
        'mediamanager_file_custom_formats' => ['servarr_custom_format_id' => 'mediamanager_custom_format_id'],
        'scan_owed_merges'                 => ['recorded_at' => 'owed_at'],
        'connection_versions'              => ['connection_key' => 'connection_config_key'],
        'triggers'                         => ['connection_key' => 'connection_config_key'],
        'people'                           => ['plex_person_key' => 'mediaserver_person_key'],
    ];

    /** @var array<string, array{name: string, create: string}> */
    public const array INDEXES = [
        'idx_tag_pushes_ready' => [
            'name'   => 'idx_tag_owed_pushes_ready',
            'create' => 'CREATE INDEX idx_tag_owed_pushes_ready ON tag_owed_pushes(available_at, mapping_id)',
        ],
        'idx_moved_title_pairs_new_title' => [
            'name'   => 'idx_media_title_move_pairs_new_title',
            'create' => 'CREATE INDEX idx_media_title_move_pairs_new_title ON media_title_move_pairs(new_media_title_id)',
        ],
        'idx_mediamanager_title_probes_held_by' => [
            'name'   => 'idx_mediamanager_title_absences_held_by',
            'create' => 'CREATE INDEX idx_mediamanager_title_absences_held_by ON mediamanager_title_absences(held_by_media_title_id) WHERE held_by_media_title_id IS NOT NULL',
        ],
        'idx_people_plex_person_key' => [
            'name'   => 'idx_people_mediaserver_person_key',
            'create' => 'CREATE INDEX idx_people_mediaserver_person_key ON people(mediaserver_person_key)',
        ],
    ];

    public function targetVersion(): int
    {
        return 236;
    }

    public function describe(): string
    {
        return 'Renaming the tables and columns outside their family';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $renamed = (new SchemaRenames())->apply($db, 'main', self::TABLES, self::COLUMNS, self::INDEXES);
        if ($renamed->isFailure()) {
            return $renamed;
        }

        return Result::success('Tables and columns carry their family.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
