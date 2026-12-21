<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v209 to v210: each provider's episode orders with how the files fit them, and the episodes a
 * media server shows wrong.
 *
 * Every table and column arrives empty. The step owes a merge of the library where a provider
 * holds episodes, which the next scan repays, because the merge finds the wrong episodes. A chat
 * or push target receives the new event and a webhook or a script does not, so no receiver a
 * person wrote gets a type it does not know. It deletes nothing.
 */
final class V210EpisodeOrders implements MigrationStep
{
    /**
     * The columns this step adds, copied from {@see CurrentSchema::EPISODE_ORDER_COLUMNS} when
     * V372EpisodeMapTitles moved `newest_episode_fits` to a table of its own, so this step still adds
     * it to the provider row, where the steps after this one read it.
     *
     * @var array<string, array<string, string>>
     */
    private const array COLUMNS = [
        'metadataprovider_titles' => [
            'episode_lists_fetched_at' => 'TEXT',
            'newest_episode_fits'      => 'INTEGER CHECK (newest_episode_fits IN (0, 1))',
        ],
        'metadataprovider_title_choices' => [
            'episode_orders_hidden_at' => 'TEXT',
        ],
        'mediaserver_titles' => [
            'remote_episode_orders_json' => 'TEXT',
        ],
        'mediaserver_entries' => [
            'shown_episode'             => 'TEXT',
            'shown_episode_since'       => 'TEXT',
            'shown_episode_notified_at' => 'TEXT',
            'shown_episode_hidden_at'   => 'TEXT',
        ],
    ];

    /**
     * The index of the entries a media server shows wrong as this step made it. V285 replaces it
     * with one that holds the columns Metadata Matches sorts by, so this step keeps its own copy.
     */
    private const string SHOWN_EPISODE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_shown_episode
        ON mediaserver_entries(shown_episode, connection_id) WHERE shown_episode IS NOT NULL';

    public function targetVersion(): int
    {
        return 210;
    }

    public function describe(): string
    {
        return 'Storing each episode order with how the files fit it, and the episodes a media server shows wrong';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        foreach ([
            self::SHOWN_EPISODE_INDEX,
            CurrentSchema::episodeOrdersDdl(),
            CurrentSchema::METADATA_PROVIDER_EPISODE_ORDERS_INDEX,
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM metadataprovider_titles WHERE episodes_fetched_at IS NOT NULL)
             ON CONFLICT (job_id) DO NOTHING",
            "INSERT OR IGNORE INTO notification_subscriptions (target_id, event_kind, conditions_json)
             SELECT id, 'episode.mismatch', '{}' FROM notification_targets WHERE kind IN ('discord', 'ntfy', 'apprise')",
        ] as $sql) {
            /* sql-identifier: literal SQL of this class and CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the episode orders: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Episode orders added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
