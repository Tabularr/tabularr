<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The reads and writes that move one title's files onto another title's items, and carry a
 * person's choices from one title to another, for {@see TitleMerge} and
 * {@see EmptiedTitleHandover}. It moves `media_files.media_item_id` alone, so every version keeps
 * its row, its path and its satellites, and carries the manual tags, hidden tag links, kept
 * folder name, provider choices, and episode matches to the kept title where it holds none.
 */
class TitleFoldRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Each item of the title that holds a file, with what finds its counterpart on another
     * title: its kind, part, extra key and ordered season and episode numbers, with each disc's edition.
     *
     * @return Result<list<array{id: int, kind: string, part: int, extraKey: ?string, video: ?int, film: bool, entries: list<array{volume: ?int, edition: string, entry: int}>}>>
     */
    public function findItemsWithFiles(int $titleId): Result
    {
        $read = $this->runner->fetchAll(
            'SELECT mi.id, mi.kind, mi.part_number, mi.extra_key, mi.video_item_id, mv.number AS volume_number, mv.edition AS edition, me.number AS entry_number,
                    (SELECT mt.kind FROM media_titles mt WHERE mt.id = mi.media_title_id) AS title_kind
               FROM media_items mi
               LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
               LEFT JOIN media_entries me ON me.id = mei.media_entry_id
               LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mi.media_title_id = :title
                AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.media_item_id = mi.id)
              ORDER BY mi.kind = \'companion\', mi.id, mei.position',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'findItemsWithFiles',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        /** @var array<int, array{id: int, kind: string, part: int, extraKey: ?string, video: ?int, film: bool, entries: list<array{volume: ?int, edition: string, entry: int}>}> $items */
        $items = [];
        foreach ($read->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $items[$id] ??= [
                'id'       => $id,
                'kind'     => RowCast::string($row['kind'] ?? null),
                'part'     => max(1, RowCast::int($row['part_number'] ?? null)),
                'extraKey' => RowCast::nullableString($row['extra_key'] ?? null),
                'video'    => RowCast::nullableInt($row['video_item_id'] ?? null),
                'film'     => RowCast::string($row['title_kind'] ?? null) === MediaKind::Movie->titleKind(),
                'entries'  => [],
            ];
            $entry = RowCast::nullableInt($row['entry_number'] ?? null);
            if ($entry !== null) {
                $items[$id]['entries'][] = ['volume' => RowCast::nullableInt($row['volume_number'] ?? null), 'edition' => RowCast::string($row['edition'] ?? null), 'entry' => $entry];
            }
        }

        return Result::successWithArray(array_values($items));
    }

    /**
     * Moves every file version of one item onto another item.
     *
     * @return Result<int> The versions moved.
     */
    public function moveFiles(int $fromItemId, int $toItemId): Result
    {
        return $this->runner->execute(
            'UPDATE media_files SET media_item_id = :to WHERE media_item_id = :from',
            [':from' => [$fromItemId, SQLITE3_INTEGER], ':to' => [$toItemId, SQLITE3_INTEGER]],
            'moveFilesToFoldedItem',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The tags a person turned on for the title folded into another, or Tabularr on their behalf,
     * that are off for the kept title. The fold carries them as Tabularr's own change through
     * `TitleTagChanges`, so the kept title's links then owe what differs. A tag a connection or a
     * rule turned on stays for that connection's next read or that rule's next run.
     *
     * @return Result<list<int>>
     */
    public function tagsToCarry(int $fromTitleId, int $toTitleId): Result
    {
        $read = $this->runner->fetchAll(
            "SELECT f.tag_id FROM media_title_tags f
              WHERE f.media_title_id = :from AND f.source_kind IN ('person', 'tabularr')
                AND NOT EXISTS (SELECT 1 FROM media_title_tags k WHERE k.media_title_id = :to AND k.tag_id = f.tag_id)
              ORDER BY f.tag_id",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'tags to carry',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['tag_id'] ?? null), $read->getValue()));
    }

    /**
     * Gives the kept title the links hidden on the title folded into it, so a link someone kept
     * from asserting its tag there asserts it on the kept title neither, in either direction.
     *
     * @return Result<int> The hidden links carried.
     */
    public function carryHiddenLinks(int $fromTitleId, int $toTitleId): Result
    {
        return $this->runner->execute(
            'INSERT OR IGNORE INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at)
             SELECT mapping_id, :to, created_at FROM tag_mapping_exclusions WHERE media_title_id = :from',
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carryHiddenTagLinks',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the kept title the tag rules someone took off the title folded into it, with their
     * reasons, so a rule taken off a title stays off when its files fold into the kept title. An
     * exclusion the kept title holds of the same rule stays as it is. The key is the one
     * {@see \App\Library\TitleTags\TitleTagRuleRepository} writes, `excl:<rule>:<title>`.
     *
     * @return Result<int> The exclusions carried.
     */
    public function carryRuleExclusions(int $fromTitleId, int $toTitleId): Result
    {
        return $this->runner->execute(
            "INSERT OR IGNORE INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, reason, created_at)
             SELECT definition_id, :to, 'exclusion', 'excl:' || definition_id || ':' || :to, reason, created_at
               FROM tag_definition_titles WHERE media_title_id = :from AND kind = 'exclusion'",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carryRuleExclusions',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the kept title the folder name kept on purpose on the title folded into it, when it
     * keeps none itself. Both titles carry the same folder name, and the kept title takes the
     * folder.
     *
     * @return Result<int> The keeps carried, one or none.
     */
    public function carryFolderChoice(int $fromTitleId, int $toTitleId): Result
    {
        return $this->runner->execute(
            'INSERT OR IGNORE INTO media_title_folder_choices (media_title_id, folder_name, manager_id, kept_at, reason)
             SELECT :to, folder_name, manager_id, kept_at, reason FROM media_title_folder_choices WHERE media_title_id = :from',
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carryTitleFolderChoice',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the kept title each part of the metadata choices of the title folded into it that the kept
     * title did not choose itself, so a first source chosen on one and a language chosen on the other
     * both stay.
     *
     * @return Result<int> The rows written, one or none.
     */
    public function carryMetadataChoices(int $fromTitleId, int $toTitleId): Result
    {
        return $this->runner->execute(
            'INSERT INTO media_title_metadata_choices
                (media_title_id, first_source, provider_language, certification_country, use_original_title, chosen_at)
             SELECT :to, c.first_source, c.provider_language, c.certification_country, c.use_original_title, c.chosen_at
               FROM media_title_metadata_choices c WHERE c.media_title_id = :from
             ON CONFLICT(media_title_id) DO UPDATE SET
                first_source = COALESCE(first_source, excluded.first_source),
                provider_language = COALESCE(provider_language, excluded.provider_language),
                certification_country = COALESCE(certification_country, excluded.certification_country),
                use_original_title = COALESCE(use_original_title, excluded.use_original_title)',
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]],
            'carryMetadataChoices',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the kept title each part of the provider choices of the title folded into it that the kept
     * title holds none of, for each provider. The parts are the match decision, which is a confirmed
     * match or the decision that the provider does not hold the title, the episode order, and the hiding
     * from Metadata Matches, and a part the kept title holds wins. The match decision is carried first,
     * because the episode order is carried only when the kept title's confirmed record is then the record
     * the order was chosen for, or none, since an order's group belongs to one record. The record of an
     * order on a title nobody confirmed is the one record its matches name. Hiding the episode orders or
     * the next episode is carried only for a provider the kept title has no row for.
     *
     * @return Result<int> The rows that took a part.
     */
    public function carryProviderChoices(int $fromTitleId, int $toTitleId): Result
    {
        return $this->carryProviderChoiceParts($fromTitleId, $toTitleId, true);
    }

    /**
     * Gives the new title the parts of the provider choices of the title it took some files of that
     * belong to every title made from it: the episode order and the hidings, as
     * {@see carryProviderChoices()} carries them. The match decision stays behind, because a chosen
     * match names one work and "not on the provider" was decided for the whole title, so a title
     * that holds only some of the files is left for the provider to search. A row that would hold
     * nothing but the match decision is not written.
     *
     * @return Result<int> The rows that took a part.
     */
    public function carryProviderChoicesButTheMatch(int $fromTitleId, int $toTitleId): Result
    {
        return $this->carryProviderChoiceParts($fromTitleId, $toTitleId, false);
    }

    /**
     * Carries the provider choices of one title onto another, with the match decision or without it.
     *
     * @return Result<int> The rows that took a part.
     */
    private function carryProviderChoiceParts(int $fromTitleId, int $toTitleId, bool $withMatch): Result
    {
        $bindings = [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER]];
        $noMatch = 'provider_id IS NULL AND confirmed_at IS NULL AND not_on_provider_at IS NULL';
        // Without the match decision the new row takes none of its four columns, a row with no
        // other part is left out, and a row the title holds takes only the hiding.
        [$chosenId, $notOnProvider, $source, $takeMatch, $takesMatch] = $withMatch
            ? [
                'c.provider_id, c.confirmed_at',
                'c.not_on_provider_at, c.not_on_provider_folder',
                'c.media_title_id = :from',
                "provider_id = CASE WHEN $noMatch THEN excluded.provider_id ELSE provider_id END,
                    confirmed_at = CASE WHEN $noMatch THEN excluded.confirmed_at ELSE confirmed_at END,
                    not_on_provider_at = CASE WHEN $noMatch THEN excluded.not_on_provider_at ELSE not_on_provider_at END,
                    not_on_provider_folder = CASE WHEN $noMatch THEN excluded.not_on_provider_folder ELSE not_on_provider_folder END,",
                "($noMatch AND (excluded.provider_id IS NOT NULL OR excluded.not_on_provider_at IS NOT NULL)) OR ",
            ]
            : [
                'NULL, NULL',
                'NULL, NULL',
                'c.media_title_id = :from AND (c.episode_order IS NOT NULL OR c.hidden_at IS NOT NULL
                    OR c.episode_orders_hidden_at IS NOT NULL OR c.next_episode_hidden_at IS NOT NULL)',
                '',
                '',
            ];
        $decisions = $this->runner->execute(
            "INSERT INTO metadataprovider_title_choices
                (media_title_id, service, provider_id, confirmed_at, episode_order, episode_order_group, episode_order_name,
                 episode_order_chosen_at, not_on_provider_at, not_on_provider_folder, hidden_at, episode_orders_hidden_at, next_episode_hidden_at)
             SELECT :to, c.service, $chosenId, c.episode_order, c.episode_order_group, c.episode_order_name,
                    c.episode_order_chosen_at, $notOnProvider, c.hidden_at, c.episode_orders_hidden_at, c.next_episode_hidden_at
               FROM metadataprovider_title_choices c
              WHERE $source
             ON CONFLICT(media_title_id, service) DO UPDATE SET
                    $takeMatch
                    hidden_at = COALESCE(hidden_at, excluded.hidden_at)
              WHERE {$takesMatch}(hidden_at IS NULL AND excluded.hidden_at IS NOT NULL)",
            $bindings,
            $withMatch ? 'carryProviderMatchDecisions' : 'carryProviderChoicesButTheMatch',
            LogCategory::forClass(self::class),
        );
        if ($decisions->isFailure()) {
            return $decisions;
        }

        $orderRecord = "COALESCE(f.provider_id, (SELECT CASE WHEN COUNT(DISTINCT t.provider_id) = 1 THEN MIN(t.provider_id) END
                                                   FROM metadataprovider_titles t WHERE t.media_title_id = :from AND t.service = f.service))";
        $from = "FROM metadataprovider_title_choices f
                  WHERE f.media_title_id = :from AND f.service = k.service AND f.episode_order IS NOT NULL
                    AND (k.provider_id IS NULL OR k.provider_id = $orderRecord)";
        $orders = $this->runner->execute(
            "UPDATE metadataprovider_title_choices AS k
                SET (episode_order, episode_order_group, episode_order_name, episode_order_chosen_at) =
                    (SELECT f.episode_order, f.episode_order_group, f.episode_order_name, f.episode_order_chosen_at $from)
              WHERE k.media_title_id = :to AND k.episode_order IS NULL AND EXISTS (SELECT 1 $from)",
            $bindings,
            'carryProviderEpisodeOrders',
            LogCategory::forClass(self::class),
        );
        if ($orders->isFailure()) {
            return $orders;
        }

        return Result::successWithInt($decisions->getValue() + $orders->getValue(), 'Provider choices carried.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives the kept title's episodes the matches a person made for the same episodes of the title
     * folded into it, where the kept title holds none of a person's, and the answers set aside for
     * the files Sonarr manages there, which stay set aside until the next build of the kept title's
     * episode map reads them.
     *
     * @return Result<int> The matches carried.
     */
    public function carryEpisodeMatches(int $fromTitleId, int $toTitleId, string $now): Result
    {
        return $this->runner->execute(
            "INSERT INTO metadataprovider_entry_matches
                (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, set_aside_answer_json, created_at, updated_at)
             SELECT ke.id, m.service, m.state, m.provider_id, m.provider_ids_json, m.proofs_json, m.joined, m.set_aside_answer_json, m.created_at, :now
               FROM media_entries fe
               JOIN media_volumes fv ON fv.id = fe.media_volume_id
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = fe.id AND (m.state = 'person' OR m.set_aside_answer_json IS NOT NULL)
               JOIN media_volumes kv ON kv.media_title_id = :to AND kv.number IS fv.number AND kv.edition = fv.edition
               JOIN media_entries ke ON ke.media_volume_id = kv.id AND ke.number = fe.number
              WHERE fe.media_title_id = :from
             ON CONFLICT (media_entry_id, service) DO UPDATE SET state = excluded.state, provider_id = excluded.provider_id,
                    provider_ids_json = excluded.provider_ids_json, proofs_json = excluded.proofs_json, joined = excluded.joined,
                    set_aside_answer_json = excluded.set_aside_answer_json, updated_at = excluded.updated_at
              WHERE metadataprovider_entry_matches.state <> 'person'",
            [':from' => [$fromTitleId, SQLITE3_INTEGER], ':to' => [$toTitleId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'carryEpisodeMatches',
            LogCategory::forClass(self::class),
        );
    }
}
