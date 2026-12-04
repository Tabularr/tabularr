<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v99 to v100: each remote tag catalog row carries `title_count`, the number of titles here
 * that the app says carry the tag.
 *
 * The count is read from the satellite column, `mediamanager_titles.tags_json` for Sonarr,
 * Radarr and Lidarr and `mediaserver_titles.labels_json` for Plex, because Plex's label
 * endpoints return no count. The tag refresh keeps it current, and this step fills it once
 * so a catalog shows its counts before the first refresh. See
 * docs/TITLE_TAG_SYNC.md "Identity and catalog".
 */
final class V100TagCatalogTitleCounts implements MigrationStep
{
    private const string CATEGORY = self::class;

    /**
     * The Servarr count. A tag id is a JSON number and `remote_tag_id` is its text, so the
     * value is cast before the join.
     */
    private const string MEDIA_MANAGER_FILL = 'WITH counts(connection_id, remote_tag_id, n) AS MATERIALIZED ('
        . ' SELECT m.connection_id, CAST(j.value AS TEXT), COUNT(DISTINCT m.media_title_id)'
        . ' FROM mediamanager_titles m'
        . " JOIN json_each(CASE WHEN json_valid(m.tags_json) THEN m.tags_json ELSE '[]' END) j"
        . ' GROUP BY m.connection_id, CAST(j.value AS TEXT))'
        . ' UPDATE mediamanager_tags SET title_count = COALESCE((SELECT c.n FROM counts c'
        . ' WHERE c.connection_id = mediamanager_tags.connection_id AND c.remote_tag_id = mediamanager_tags.remote_tag_id), 0)';

    /** The Plex count. A label is stored by name, and Plex folds its case. */
    private const string MEDIA_SERVER_FILL = 'WITH counts(connection_id, name, n) AS MATERIALIZED ('
        . ' SELECT m.connection_id, j.value COLLATE NOCASE, COUNT(DISTINCT m.media_title_id)'
        . ' FROM mediaserver_titles m'
        . " JOIN json_each(CASE WHEN json_valid(m.labels_json) THEN m.labels_json ELSE '[]' END) j"
        . ' GROUP BY m.connection_id, j.value COLLATE NOCASE)'
        . ' UPDATE mediaserver_labels SET title_count = COALESCE((SELECT c.n FROM counts c'
        . ' WHERE c.connection_id = mediaserver_labels.connection_id AND c.name = mediaserver_labels.name COLLATE NOCASE), 0)';

    public function targetVersion(): int
    {
        return 100;
    }

    public function describe(): string
    {
        return 'Adding title_count to mediamanager_tags and mediaserver_labels, filled from the title columns';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $missing = !$ddl->columnExists('mediamanager_tags', 'title_count')
            || !$ddl->columnExists('mediaserver_labels', 'title_count');
        if (!$missing) {
            return Result::success('Title counts already present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $ddl->addColumnIfMissing('mediamanager_tags', 'title_count', 'INTEGER NOT NULL DEFAULT 0');
        $ddl->addColumnIfMissing('mediaserver_labels', 'title_count', 'INTEGER NOT NULL DEFAULT 0');
        $filled = $ddl->columnExists('mediamanager_tags', 'title_count')
            && $ddl->columnExists('mediaserver_labels', 'title_count')
            && $db->exec(self::MEDIA_MANAGER_FILL)
            && $db->exec(self::MEDIA_SERVER_FILL);
        if (!$filled) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not fill the tag title counts: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $tags = $db->querySingle('SELECT COUNT(*) FROM mediamanager_tags WHERE title_count > 0');
        $labels = $db->querySingle('SELECT COUNT(*) FROM mediaserver_labels WHERE title_count > 0');

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf(
            'Filled title counts: %s media manager tags and %d media server labels are carried by a title.',
            CountFormatter::format(is_int($tags) ? $tags : 0),
            is_int($labels) ? $labels : 0,
        ), LogCategory::forClass(self::CATEGORY));

        return Result::success('Title counts added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
