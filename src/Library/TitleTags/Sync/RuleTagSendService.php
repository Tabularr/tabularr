<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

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
use App\MediaServer\MediaServerService;

/**
 * Sends an Auto Tagging rule's tags from the rule dialog to every enabled connection that carries
 * tags: Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby.
 *
 * The connections are the ones the tag editor's Link a Connection Tag lists, read from the same
 * {@see TagSyncSettingsService::connections()}, so the two lists never disagree. A send is a link
 * that pushes, the one the tag editor makes. A tag one of a Sonarr, Radarr, or Lidarr app's own
 * auto tagging rules adds is never sent there, whether or not that rule also removes it, because
 * the two rules would fight over the tag, and a media server has no such rules.
 * TITLE_TAG_SYNC.md "Sending a rule's tags" states it.
 */
final class RuleTagSendService
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        private readonly TagLinkService $links,
        private readonly TagSyncSettingsService $settings,
    ) {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Every send the tags could have, one per tag and enabled connection that carries tags, in
     * the order of the tags given and then in the tag editor's order of the connections.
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
        $places = array_column($rows->getValue(), 'connection_place', 'connection_id');
        usort($sends, static fn(RuleTagSend $a, RuleTagSend $b): int => [$order[$a->tagId] ?? PHP_INT_MAX, $places[$a->connectionId] ?? PHP_INT_MAX]
            <=> [$order[$b->tagId] ?? PHP_INT_MAX, $places[$b->connectionId] ?? PHP_INT_MAX]);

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
        $connections = $this->settings->connections();
        if ($connections->isFailure()) {
            return $connections;
        }
        $connectionIds = array_map(static fn(TagSyncConnection $connection): int => $connection->connectionId, $connections->getValue());
        if ($connectionIds === []) {
            return Result::successWithArray([], 'No connection carries tags.', LogLevel::Debug);
        }
        $rows = [];
        if ($savedTagIds !== []) {
            $allocator = new SqlPlaceholderAllocator();
            $tags = SqlFragment::inList('t.id', $savedTagIds, $allocator);
            $ids = SqlFragment::inList('c.id', $connectionIds, $allocator);
            /* sql-identifier: two placeholder lists from SqlFragment::inList, every value bound */
            $saved = $this->runner->fetchAll(
                'SELECT t.id AS tag_id, t.label, c.id AS connection_id, c.name AS connection_name, c.type,
                        m.id AS mapping_id, m.direction, m.enabled AS mapping_enabled, m.remote_key, m.remote_name
                   FROM tags t
                   JOIN connections c ON ' . $ids->sql . '
                   LEFT JOIN tag_mappings m ON m.tag_id = t.id AND m.connection_id = c.id
                  WHERE ' . $tags->sql . '
                  ORDER BY c.id, m.id',
                [...$tags->bindings, ...$ids->bindings],
                'rule tag sends',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            $rows = $saved->getValue();
        }
        $places = array_flip($connectionIds);
        foreach ($rows as $index => $row) {
            $rows[$index]['connection_place'] = $places[RowCast::int($row['connection_id'] ?? null)] ?? PHP_INT_MAX;
        }
        if ($newTagLabel !== '') {
            foreach ($connections->getValue() as $connection) {
                $rows[] = [
                    'tag_id' => RuleTagSend::NEW_TAG_ID, 'label' => $newTagLabel,
                    'connection_id' => $connection->connectionId, 'connection_name' => $connection->name, 'type' => $connection->type,
                    'mapping_id' => null, 'direction' => null, 'mapping_enabled' => null, 'remote_key' => null, 'remote_name' => null,
                    'connection_place' => $places[$connection->connectionId] ?? PHP_INT_MAX,
                ];
            }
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
        $mediaServer = MediaServerService::tryFrom(RowCast::string($row['type'] ?? null)) !== null;
        if ($mappingId === null) {
            // A media server's link uses the tag's label as it is, and a Sonarr, Radarr, or
            // Lidarr link the dashed name, as the tag editor suggests and TagLinkService links.
            $remoteName = $mediaServer ? trim($label) : ServarrTagName::fromLabel($label);
            $catalog = $this->runner->fetchOne(
                $mediaServer
                    ? 'SELECT name AS remote_tag_id, name FROM mediaserver_labels
                        WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id'
                    : 'SELECT remote_tag_id, name FROM mediamanager_tags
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
        // Only Sonarr, Radarr, and Lidarr have auto tagging rules of their own.
        if (!$mediaServer && $remoteKey !== null && $remoteKey !== '') {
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
