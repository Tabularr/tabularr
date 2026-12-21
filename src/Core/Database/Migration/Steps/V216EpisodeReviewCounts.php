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
 * v215 to v216: how many files of a series a person has to judge, and the event that names a file a
 * media server shows wrong.
 *
 * A series whose files all fit has none to judge. Any other is counted by the merge this step owes,
 * which the next scan repays, and its count is null until then. It deletes nothing.
 */
final class V216EpisodeReviewCounts implements MigrationStep
{
    /**
     * The columns this step adds, copied from {@see CurrentSchema::EPISODE_REVIEW_COLUMNS} when
     * V372EpisodeMapTitles moved `episodes_to_review` to a table of its own, so this step still adds
     * it to the provider row, where this step and the ones after it read it.
     *
     * @var array<string, array<string, string>>
     */
    private const array COLUMNS = [
        'metadataprovider_titles' => [
            'episodes_to_review' => 'INTEGER',
        ],
        'mediaserver_entries' => [
            'shown_episode_event_id' => 'TEXT',
        ],
    ];

    public function targetVersion(): int
    {
        return 216;
    }

    public function describe(): string
    {
        return 'Counting the files whose episode needs a review, and keeping which event names a wrong episode';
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
            'UPDATE metadataprovider_titles SET episodes_to_review = 0 WHERE episodes_fit = 1 AND episodes_to_review IS NULL',
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM metadataprovider_titles WHERE episodes_fit IS NOT NULL AND episodes_to_review IS NULL)
             ON CONFLICT (job_id) DO NOTHING",
        ] as $sql) {
            /* sql-identifier: literal SQL of this class */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the episode review counts: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Episode review counts added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
