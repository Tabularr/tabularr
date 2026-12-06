<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v141 to v142: what each Servarr tag drives, each app's auto tagging rules, and per-title hides.
 *
 * `roles_json` and `mediamanager_auto_tag_rules` arrive empty, and the connection's next tag
 * refresh fills them. `tag_mapping_exclusions` starts empty. See
 * docs/TITLE_TAG_SYNC.md "Editing an app's tags on one title".
 */
final class V142AppTagRolesRulesAndHides implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string AUTO_TAG_RULES_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS mediamanager_auto_tag_rules (
    connection_id INTEGER NOT NULL,
    remote_rule_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    remove_automatically INTEGER NOT NULL CHECK (remove_automatically IN (0, 1)),
    tag_ids_json TEXT NOT NULL,
    PRIMARY KEY (connection_id, remote_rule_id),
    FOREIGN KEY (connection_id) REFERENCES connections(id)
)
SQL;

    public const string MAPPING_EXCLUSIONS_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS tag_mapping_exclusions (
    mapping_id INTEGER NOT NULL,
    media_title_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (mapping_id, media_title_id),
    FOREIGN KEY (mapping_id) REFERENCES tag_mappings(id) ON DELETE CASCADE,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
)
SQL;

    public const string MAPPING_EXCLUSIONS_TITLE_INDEX = 'CREATE INDEX IF NOT EXISTS idx_tag_mapping_exclusions_title ON tag_mapping_exclusions(media_title_id)';

    public function targetVersion(): int
    {
        return 142;
    }

    public function describe(): string
    {
        return 'Storing what each app tag drives, the apps\' auto tagging rules, and app tags hidden on one title';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediamanager_tags', 'roles_json', "TEXT NOT NULL DEFAULT '{}'");
        if (!$ddl->columnExists('mediamanager_tags', 'roles_json')) {
            return Result::databaseFailure('Could not add roles_json to mediamanager_tags: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ([
            'mediamanager_auto_tag_rules' => self::AUTO_TAG_RULES_DDL,
            'tag_mapping_exclusions' => self::MAPPING_EXCLUSIONS_DDL,
            'idx_tag_mapping_exclusions_title' => self::MAPPING_EXCLUSIONS_TITLE_INDEX,
        ] as $name => $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create ' . LogText::name($name) . ': ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Tag roles, auto tagging rules, and tag hides are present.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
