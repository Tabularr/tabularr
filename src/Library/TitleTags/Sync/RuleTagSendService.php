<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\RuleTagSend;

/**
 * Sends an Auto Tagging rule's tags to Sonarr, Radarr, and Lidarr from the rule dialog.
 *
 * A send is a link that pushes, the one the tag editor makes. A tag one of the app's own auto
 * tagging rules adds is never sent, whether or not that rule also removes it, because the two
 * rules would fight over the tag. TITLE_TAG_SYNC.md "Sending a rule's tags" states it.
 */
final class RuleTagSendService
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        private readonly TagLinkService $links,
    ) {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Every send the tags could have, one per tag and enabled Sonarr, Radarr, or Lidarr
     * connection, in the order of the tags given and then by connection name.
     *
     * `RuleTagSend::NEW_TAG_ID` among the ids stands for the tag the rule's save makes, which
     * `$newTagLabel` names, so its sends are listed by that name before the tag exists. Without
     * a name it has no send.
     *
     * @param list<int> $tagIds
     * @return Result<list<RuleTagSend>>
     */
    public function sends(array $tagIds, string $newTagLabel = ''): Result
    {
        $newTagLabel = trim($newTagLabel);
        $tagIds = array_values(array_unique(array_filter(
            $tagIds,
            static fn(int $id): bool => $id > 0 || ($id === RuleTagSend::NEW_TAG_ID && $newTagLabel !== ''),
        )));
        if ($tagIds === []) {
            return Result::successWithArray([], 'No tags to send.', LogLevel::Debug);
        }
        $rows = $this->sendRows(
            array_values(array_filter($tagIds, static fn(int $id): bool => $id > 0)),
            in_array(RuleTagSend::NEW_TAG_ID, $tagIds, true) ? $newTagLabel : '',
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byPair = [];
        foreach ($rows->getValue() as $row) {
            $key = RowCast::int($row['tag_id'] ?? null) . ':' . RowCast::int($row['connection_id'] ?? null);
            // A tag with several links on one connection is sent through the first that pushes.
            if (isset($byPair[$key]) && !in_array(RowCast::string($row['direction'] ?? null), ['bidirectional', 'outbound'], true)) {
                continue;
            }
            $send = $this->sendOf($row);
            if ($send->isFailure()) {
                return $send;
            }
            $byPair[$key] = $send->getValue();
        }
        $order = array_flip($tagIds);
        $sends = array_values($byPair);
        usort($sends, static fn(RuleTagSend $a, RuleTagSend $b): int => [$order[$a->tagId] ?? PHP_INT_MAX, $a->connectionName, $a->connectionId]
            <=> [$order[$b->tagId] ?? PHP_INT_MAX, $b->connectionName, $b->connectionId]);

        return Result::successWithArray($sends, 'Read the sends of the rule tags.', LogLevel::Debug);
    }

    /**
     * One row per saved tag, connection, and link, then one per connection for the tag the save
     * makes, which has no link yet, when `$newTagLabel` names one.
     *
     * @param list<int> $savedTagIds
     * @return Result<list<array<string, mixed>>>
     */
    private function sendRows(array $savedTagIds, string $newTagLabel): Result
    {
        $rows = [];
        if ($savedTagIds !== []) {
            $allocator = new SqlPlaceholderAllocator();
            $tags = SqlFragment::inList('t.id', $savedTagIds, $allocator);
            $types = SqlFragment::inList('c.type', ConnectionRole::MediaManager->types(), $allocator);
            /* sql-identifier: two placeholder lists from SqlFragment::inList, every value bound */
            $saved = $this->runner->fetchAll(
                'SELECT t.id AS tag_id, t.label, c.id AS connection_id, c.name AS connection_name, c.type,
                        m.id AS mapping_id, m.direction, m.enabled AS mapping_enabled, m.remote_key, m.remote_name
                   FROM tags t
                   JOIN connections c ON c.enabled = 1 AND c.deleted_at IS NULL AND ' . $types->sql . '
                   LEFT JOIN tag_mappings m ON m.tag_id = t.id AND m.connection_id = c.id
                  WHERE ' . $tags->sql . '
                  ORDER BY c.name COLLATE NOCASE, c.id, m.id',
                [...$tags->bindings, ...$types->bindings],
                'rule tag sends',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            $rows = $saved->getValue();
        }
        if ($newTagLabel !== '') {
            $types = SqlFragment::inList('c.type', ConnectionRole::MediaManager->types(), new SqlPlaceholderAllocator());
            /* sql-identifier: a placeholder list from SqlFragment::inList, every value bound */
            $new = $this->runner->fetchAll(
                'SELECT :tag_id AS tag_id, :label AS label, c.id AS connection_id, c.name AS connection_name, c.type,
                        NULL AS mapping_id, NULL AS direction, NULL AS mapping_enabled, NULL AS remote_key, NULL AS remote_name
                   FROM connections c
                  WHERE c.enabled = 1 AND c.deleted_at IS NULL AND ' . $types->sql . '
                  ORDER BY c.name COLLATE NOCASE, c.id',
                [':tag_id' => [RuleTagSend::NEW_TAG_ID, SQLITE3_INTEGER], ':label' => [$newTagLabel, SQLITE3_TEXT], ...$types->bindings],
                'rule tag sends of a new tag',
                LogCategory::forClass(self::class),
            );
            if ($new->isFailure()) {
                return $new;
            }
            $rows = [...$rows, ...$new->getValue()];
        }

        return Result::successWithArray($rows, 'Read the rule tag send rows.', LogLevel::Debug);
    }

    /**
     * The sends a rule's tags make today that the app's own rules stop.
     *
     * @param list<int> $tagIds
     * @return Result<list<RuleTagSend>>
     */
    public function stopped(array $tagIds): Result
    {
        $sends = $this->sends($tagIds);
        if ($sends->isFailure()) {
            return $sends;
        }

        return Result::successWithArray(
            array_values(array_filter($sends->getValue(), static fn(RuleTagSend $send): bool => $send->sends() && $send->blocked())),
            'Read the stopped sends of the rule tags.',
            LogLevel::Debug,
        );
    }

    /**
     * Refuses the wanted sends when an app's own rule adds one of their tags, naming that rule,
     * before anything is linked or sent.
     *
     * @param list<int> $tagIds
     * @param list<string> $wanted `tagId:connectionId` keys
     * @param string $newTagLabel the name of the tag the save makes, as {@see sends()} takes it
     * @return Result<list<RuleTagSend>> every send of the tags
     */
    public function check(array $tagIds, array $wanted, string $newTagLabel = ''): Result
    {
        $sends = $this->sends($tagIds, $newTagLabel);
        if ($sends->isFailure()) {
            return $sends;
        }
        foreach ($sends->getValue() as $send) {
            if ($send->blocked() && in_array($send->key(), $wanted, true) && !$send->sends()) {
                return Result::invalidArgumentFailure(self::refusal($send))->withCategory(LogCategory::forClass(self::class));
            }
        }

        return $sends;
    }

    /**
     * Links each wanted send that is not made yet to push, and sets each send that was made and
     * is no longer wanted to Pull. A send the app's own rule stops is neither made nor changed.
     *
     * @param list<RuleTagSend> $sends from {@see check()}
     * @param list<string> $wanted `tagId:connectionId` keys
     * @return Result<array{started: int, stopped: int}>
     */
    public function apply(array $sends, array $wanted): Result
    {
        $started = 0;
        $stopped = 0;
        foreach ($sends as $send) {
            // The dialog shows a stopped send and does not post it, so it is left as it is, and a
            // send of a tag the save has not made yet has no tag to link.
            if ($send->blocked() || $send->tagId === RuleTagSend::NEW_TAG_ID) {
                continue;
            }
            $wants = in_array($send->key(), $wanted, true);
            if ($wants && !$send->sends()) {
                $made = $send->mappingId === null
                    ? $this->links->link($send->tagId, $send->connectionId, $send->tagLabel, 'bidirectional')
                    : $this->links->enableToSend($send->mappingId);
                if ($made->isFailure()) {
                    return $made;
                }
                $started++;
            } elseif (!$wants && $send->sends() && $send->mappingId !== null) {
                $pulled = $this->links->setDirection($send->mappingId, 'inbound');
                if ($pulled->isFailure()) {
                    return $pulled;
                }
                $stopped++;
            }
        }

        return Result::successWithArray(
            ['started' => $started, 'stopped' => $stopped],
            sprintf('Started %s and stopped %s.', CountFormatter::withNoun($started, 'send', 'sends'), CountFormatter::withNoun($stopped, 'send', 'sends')),
            $started + $stopped === 0 ? LogLevel::Debug : LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** Why a send is not made, naming the app's own rules that add the tag. */
    public static function refusal(RuleTagSend $send): string
    {
        return sprintf(
            '%s is not sent to %s, because %s %s %s there. Two rules on one tag would undo each other.',
            $send->tagLabel,
            $send->connectionName,
            'its ' . CountFormatter::noun(count($send->blockingRules), 'auto tagging rule', 'auto tagging rules'),
            ListWords::joined(array_map(static fn(string $name): string => '“' . $name . '”', $send->blockingRules)),
            CountFormatter::noun(count($send->blockingRules), 'adds', 'add') . ' ' . $send->remoteName,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<RuleTagSend>
     */
    private function sendOf(array $row): Result
    {
        $tagId = RowCast::int($row['tag_id'] ?? null);
        $connectionId = RowCast::int($row['connection_id'] ?? null);
        $label = RowCast::string($row['label'] ?? null);
        $mappingId = $row['mapping_id'] === null ? null : RowCast::int($row['mapping_id']);
        $remoteKey = $mappingId === null ? null : RowCast::string($row['remote_key'] ?? null);
        $remoteName = $mappingId === null ? '' : RowCast::string($row['remote_name'] ?? null);
        $createsRemote = false;
        if ($mappingId === null) {
            $remoteName = ServarrTagName::fromLabel($label);
            $catalog = $this->runner->fetchOne(
                'SELECT remote_tag_id, name FROM mediamanager_tags
                  WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':name' => [$remoteName, SQLITE3_TEXT]],
                'rule tag send catalog entry',
                LogCategory::forClass(self::class),
            );
            if ($catalog->isFailure()) {
                return $catalog;
            }
            $entry = $catalog->getValue();
            $remoteKey = $entry === null ? null : RowCast::string($entry['remote_tag_id'] ?? null);
            $remoteName = $entry === null ? $remoteName : RowCast::string($entry['name'] ?? null);
            $createsRemote = $entry === null;
        }
        $blocking = [];
        if ($remoteKey !== null && $remoteKey !== '') {
            // The same test as TitleTagMappingScopeSql::appRuleAddsTag(), for one app tag.
            $rules = $this->runner->fetchAll(
                'SELECT app_rule.name FROM mediamanager_auto_tag_rules app_rule
                  WHERE app_rule.connection_id = :connection_id
                    AND EXISTS (SELECT 1 FROM json_each(app_rule.tag_ids_json) added WHERE CAST(added.value AS TEXT) = :remote_key)
                  ORDER BY app_rule.name',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_key' => [$remoteKey, SQLITE3_TEXT]],
                'connection rules that add the tag',
                LogCategory::forClass(self::class),
            );
            if ($rules->isFailure()) {
                return $rules;
            }
            $blocking = array_values(array_map(static fn(array $rule): string => RowCast::string($rule['name'] ?? null), $rules->getValue()));
        }

        return Result::successWithObject(new RuleTagSend(
            tagId: $tagId,
            tagLabel: $label,
            connectionId: $connectionId,
            connectionName: RowCast::string($row['connection_name'] ?? null),
            connectionType: RowCast::string($row['type'] ?? null),
            mappingId: $mappingId,
            direction: $mappingId === null ? null : RowCast::string($row['direction'] ?? null),
            mappingEnabled: $mappingId !== null && RowCast::int($row['mapping_enabled'] ?? null) === 1,
            remoteName: $remoteName,
            createsRemote: $createsRemote,
            blockingRules: $blocking,
        ), 'Read one rule tag send.', LogLevel::Debug);
    }
}
