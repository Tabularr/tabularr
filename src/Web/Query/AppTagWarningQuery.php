<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\RemoteTagRole;

/** Reads a connection's warning sources from the last catalog refresh. */
final class AppTagWarningQuery
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($main->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * Every tag's warning sources on one connection, keyed by the tag's remote id, so the title
     * tag editor reads its whole catalog in one query. Each tag's sources come in role order and
     * then by the setting's or rule's remote id. A tag no setting or rule uses has no entry.
     *
     * @return Result<array<array-key, list<AppTagWarningSource>>>
     */
    public function forConnection(int $connectionId): Result
    {
        $read = $this->runner->fetchAll(
            'WITH uses AS (
                SELECT tag.remote_tag_id AS tag_key, role.key AS role, json_extract(setting.value, \'$.id\') AS remote_id,
                       json_extract(setting.value, \'$.name\') AS name
                  FROM mediamanager_tags tag, json_each(tag.roles_json) role, json_each(role.value) setting
                 WHERE tag.connection_id = :connection_id
             )
             SELECT tag_key, role, remote_id, name, 0 AS remove_automatically FROM uses WHERE role != :auto_role
             UNION ALL
             SELECT tag.remote_tag_id AS tag_key, :auto_role AS role, rule.remote_rule_id AS remote_id, rule.name, rule.remove_automatically
               FROM mediamanager_auto_tag_rules rule
               JOIN json_each(rule.tag_ids_json) member
               JOIN mediamanager_tags tag ON tag.connection_id = rule.connection_id AND tag.remote_tag_id = CAST(member.value AS TEXT)
              WHERE rule.connection_id = :connection_id
             UNION ALL
             SELECT tag_key, role, remote_id, \'\' AS name, 0 AS remove_automatically FROM uses
              WHERE role = :auto_role AND NOT EXISTS (
                  SELECT 1 FROM mediamanager_auto_tag_rules rule
                   WHERE rule.connection_id = :connection_id AND rule.remote_rule_id = uses.remote_id
              )
             ORDER BY tag_key, role, remote_id',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':auto_role' => [RemoteTagRole::AutoTagRule->value, SQLITE3_TEXT],
            ],
            'app tag warning sources',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $sources = [];
        foreach ($read->getValue() as $row) {
            $source = AppTagWarningSource::fromRow($row);
            if ($source !== null) {
                $sources[RowCast::string($row['tag_key'] ?? null)][] = $source;
            }
        }

        return Result::successWithArray($sources);
    }
}
