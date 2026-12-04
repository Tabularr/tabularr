<?php

declare(strict_types=1);

namespace PresetSite\Collections;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\People;
use PresetSite\Accounts\Person;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Kind;
use PresetSite\Database\Database;
use PresetSite\Reviews\Blocks;
use PresetSite\Reviews\Decided;
use PresetSite\Reviews\Decisions;
use PresetSite\Reviews\Reason;
use PresetSite\Reviews\Verdict;
use PresetSite\Submissions\About;
use PresetSite\Submissions\License;

/**
 * Collections: a named set of public presets that an author sends and the operator approves, or that the operator
 * makes for the project. A collection shows only once approved, and shows only those of its presets still public. One
 * left with fewer than two of them is hidden, but its rows are kept, so it shows again when its presets come back.
 */
final readonly class Collections
{
    /** How many presets a collection holds. */
    public const int FEWEST = 2;
    public const int MOST = 24;

    /** How many of one person's wait at once. */
    public const int MOST_WAITING = 3;

    /** What makes a preset a member that shows: one of Tabularr's own, or one a person made that is public and not hidden. */
    private const string SHOWN = '(m.community IS NULL OR EXISTS (SELECT 1 FROM presets p WHERE p.id = m.community AND p.public_number IS NOT NULL AND p.hidden_at IS NULL))';

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private Limits $limits,
        private Blocks $blocks,
        private Decisions $decisions,
        private int $now,
    ) {}

    /**
     * Takes a collection, which waits for the review, or one the operator makes for the project, which shows at once.
     *
     * @param list<string> $ids The presets, as checked by `presetsOf()`.
     * @return string|array<string, string> Its id, or what is wrong for each field.
     */
    public function send(Person $person, bool $isProjects, string $name, string $description, array $ids): string|array
    {
        return $this->database->together(function () use ($person, $isProjects, $name, $description, $ids): string|array {
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person->id]);
            $waiting = (int) ($this->database->row('SELECT COUNT(*) AS found FROM collections WHERE author = ? AND state = ?', [$person->id, Collection::WAITING])['found'] ?? 0);
            $refusal = match (true) {
                $this->blocks->find($person->id) !== null                                   => 'This account cannot send collections. Your account page says why.',
                !$isProjects && $waiting >= self::MOST_WAITING                              => 'Three of your collections wait already. Send this one when one of them was looked at.',
                !$isProjects && !$this->limits->allowsPerson(Limit::Collection, $person->id) => 'Three collections a day are taken from one person. Send this one tomorrow, after midnight UTC.',
                default                                                                     => null,
            };
            if ($refusal !== null) {
                return ['send' => $refusal];
            }
            $id  = $this->newId();
            $now = gmdate('Y-m-d H:i:s', $this->now);
            $this->database->change(
                'INSERT INTO collections (id, author, name, description, state, made_at, decided_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $isProjects ? null : $person->id, $name, $description, $isProjects ? Collection::APPROVED : Collection::WAITING, $now, $isProjects ? $now : null],
            );
            foreach ($ids as $position => $preset) {
                $this->database->change(
                    'INSERT INTO collection_presets (collection, preset, community, position) VALUES (?, ?, (SELECT id FROM presets WHERE id = ?), ?)',
                    [$id, $preset, $preset, $position + 1],
                );
            }
            if ($isProjects) {
                $this->decisions->aboutCollection(Decided::Collect, null, $name);
            }

            return $id;
        });
    }

    /**
     * What is wrong with a name and a description, by field. The rules are a preset's.
     *
     * @param list<string> $banned
     * @return array<string, string>
     */
    public static function problems(string $name, string $description, array $banned): array
    {
        return array_intersect_key((new About($name, '', $description, '', License::Zero, true))->problems([''], $banned), [About::NAME => true, About::DESCRIPTION => true]);
    }

    /**
     * The presets a text names, one on each line, by address or id, and what is wrong with them.
     *
     * @return array{ids: list<string>, problem: string}
     */
    public function presetsOf(string $text): array
    {
        $ids     = [];
        $unknown = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $id = preg_match('~(?:^|/p/)([0-9a-f]{8})(?:$|[/?#])~D', $line, $m) === 1 ? $m[1] : '';
            if ($id === '' || !$this->isPublic($id)) {
                $unknown[] = mb_strimwidth($line, 0, 60, '…', 'UTF-8');
            } elseif (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return ['ids' => $ids, 'problem' => match (true) {
            $unknown !== []                => 'No public preset is at ' . implode(', ', $unknown) . '.',
            count($ids) < self::FEWEST     => 'A collection holds at least ' . self::FEWEST . ' presets.',
            count($ids) > self::MOST       => 'A collection holds at most ' . self::MOST . ' presets.',
            default                        => '',
        }];
    }

    /** An approved one with the presets of it that still show, or null, also when fewer than two of them show. */
    public function find(string $id): ?Collection
    {
        $collection = $this->one($id, Collection::APPROVED);

        return $collection !== null && self::shows($collection) ? $collection : null;
    }

    /** One in any state, with all its presets, for the review and its author. */
    public function any(string $id): ?Collection
    {
        return $this->one($id, null);
    }

    /**
     * The newest approved ones that show, each with at least two of its presets that still show. They are read a batch
     * at a time, because a collection that is hidden is known only once its presets are, and the release decides
     * whether one of Tabularr's own is still there.
     *
     * @return list<Collection>
     */
    public function approved(int $most = 200): array
    {
        $shown = [];
        for ($skip = 0; count($shown) < $most; $skip += $most) {
            $batch = $this->many('c.state = ? ORDER BY c.decided_at DESC, c.id LIMIT ' . $most . ' OFFSET ' . $skip, [Collection::APPROVED], true);
            array_push($shown, ...array_filter($batch, self::shows(...)));
            if (count($batch) < $most) {
                break;
            }
        }

        return array_slice($shown, 0, $most);
    }

    /**
     * Those that wait for the review, the oldest first.
     *
     * @return list<Collection>
     */
    public function waiting(): array
    {
        return $this->many('c.state = ? ORDER BY c.made_at, c.id', [Collection::WAITING], false);
    }

    /**
     * The ids of those of some collections that were approved and are hidden, because fewer than two of their presets
     * still show, for their author's list.
     *
     * @param list<Collection> $collections
     * @return list<string>
     */
    public function hiddenOf(array $collections): array
    {
        return array_values(array_map(
            static fn(Collection $collection): string => $collection->id,
            array_filter($collections, fn(Collection $collection): bool => $collection->state === Collection::APPROVED && $this->find($collection->id) === null),
        ));
    }

    public function countWaiting(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM collections WHERE state = ?', [Collection::WAITING])['found'] ?? 0);
    }

    /**
     * Every one a person sent, the newest first.
     *
     * @return list<Collection>
     */
    public function of(int $person): array
    {
        return $this->many('c.author = ? ORDER BY c.made_at DESC, c.id', [$person], false);
    }

    /** Approves one that waits, which then shows. Answers whether one waited. */
    public function approve(string $id): bool
    {
        return $this->decide($id, Collection::APPROVED, Decided::Collect, null, [Collection::WAITING]);
    }

    /** Refuses one that waits, with a reason its author reads. */
    public function refuse(string $id, Verdict $verdict): bool
    {
        return $this->decide($id, Collection::REFUSED, Decided::CollectRefuse, $verdict, [Collection::WAITING]);
    }

    /** Takes an approved one down, with a reason its author reads. */
    public function remove(string $id, Verdict $verdict): bool
    {
        return $this->decide($id, Collection::REFUSED, Decided::CollectRemove, $verdict, [Collection::APPROVED]);
    }

    /**
     * What a block does to a person's collections, within its transaction: those that wait are refused as blocked,
     * as their presets that wait are, and with a block that removes, those that show are taken down for its reason.
     */
    public function block(int $person, Verdict $verdict, bool $removes): void
    {
        foreach ($this->database->rows('SELECT id, state FROM collections WHERE author = ? AND state IN (?, ?) ORDER BY id', [$person, Collection::WAITING, Collection::APPROVED]) as $row) {
            if ($row['state'] === Collection::WAITING) {
                $this->refuse((string) $row['id'], new Verdict(Reason::Blocked));
            } elseif ($removes) {
                $this->remove((string) $row['id'], $verdict);
            }
        }
    }

    /** Deletes one of a person's own. */
    public function delete(int $person, string $id): bool
    {
        return $this->database->change('DELETE FROM collections WHERE id = ? AND author = ?', [$id, $person]) === 1;
    }

    /**
     * @param list<string> $from The states it may be decided from.
     */
    private function decide(string $id, string $state, Decided $what, ?Verdict $verdict, array $from): bool
    {
        return $this->database->together(function () use ($id, $state, $what, $verdict, $from): bool {
            $row = $this->database->row('SELECT author, name, state FROM collections WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || !in_array((string) $row['state'], $from, true)) {
                return false;
            }
            $this->database->change('UPDATE collections SET state = ?, decided_at = ?, note = ? WHERE id = ?', [$state, gmdate('Y-m-d H:i:s', $this->now), $verdict === null ? '' : trim(($verdict->reason?->sentence() ?? '') . ' ' . $verdict->note), $id]);
            $this->decisions->aboutCollection($what, isset($row['author']) ? (int) $row['author'] : null, (string) $row['name'], $verdict);

            return true;
        });
    }

    /** Whether an approved one shows, which takes at least two of its presets that still show. */
    private static function shows(Collection $collection): bool
    {
        return count($collection->presets) >= self::FEWEST;
    }

    private function one(string $id, ?string $state): ?Collection
    {
        return $this->many('c.id = ?' . ($state === null ? '' : ' AND c.state = ?'), $state === null ? [$id] : [$id, $state], $state !== null)[0] ?? null;
    }

    /**
     * @param list<string|int|null> $values
     * @param bool                  $isShown Whether to keep only the presets that still show.
     * @return list<Collection>
     */
    private function many(string $where, array $values, bool $isShown): array
    {
        $rows = $this->database->rows('SELECT c.*, ' . People::SHOWN_LOGIN . ' AS login FROM collections c LEFT JOIN people a ON a.github_id = c.author WHERE ' . $where, $values);
        if ($rows === []) {
            return [];
        }
        $ids     = array_map(static fn(array $row): string => (string) $row['id'], $rows);
        $members = [];
        $kinds   = [];
        foreach ($this->database->rows('SELECT m.collection, m.preset, m.community, p.kind FROM collection_presets m LEFT JOIN presets p ON p.id = m.community WHERE m.collection IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')' . ($isShown ? ' AND ' . self::SHOWN : '') . ' ORDER BY m.collection, m.position', $ids) as $row) {
            $own = $row['community'] === null ? $this->catalog->find((string) $row['preset']) : null;
            // One of Tabularr's own that the release shown does not carry is gone, as one taken down is.
            if ($isShown && $row['community'] === null && $own === null) {
                continue;
            }
            $collection             = (string) $row['collection'];
            $kind                   = (string) ($row['kind'] ?? $own?->kind->value ?? '');
            $members[$collection][] = (string) $row['preset'];
            $kinds[$collection][$kind] = ($kinds[$collection][$kind] ?? 0) + 1;
        }

        return array_map(static fn(array $row): Collection => Collection::fromRow($row, $members[(string) $row['id']] ?? [], $kinds[(string) $row['id']] ?? []), $rows);
    }

    /**
     * The name and kind of each preset some collections name, by id, for the review. One that is gone has none.
     *
     * @param list<Collection> $collections
     * @return array<string, array{name: string, kind: string}>
     */
    public function namesOf(array $collections): array
    {
        $ids = [];
        foreach ($collections as $collection) {
            foreach ($collection->presets as $id) {
                $ids[$id] = true;
            }
        }
        $ids   = array_map(strval(...), array_keys($ids));
        $names = [];
        foreach ($ids as $id) {
            $own = $this->catalog->find($id);
            if ($own !== null) {
                $names[$id] = ['name' => $own->name, 'kind' => $own->kind->label()];
            }
        }
        $others = array_values(array_diff($ids, array_keys($names)));
        if ($others !== []) {
            foreach ($this->database->rows('SELECT p.id, p.kind, v.name FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE p.id IN (' . implode(', ', array_fill(0, count($others), '?')) . ')', $others) as $row) {
                $names[(string) $row['id']] = ['name' => (string) $row['name'], 'kind' => (Kind::tryFrom((string) $row['kind']) ?? Kind::Filter)->label()];
            }
        }

        return $names;
    }

    private function isPublic(string $id): bool
    {
        return $this->catalog->find($id) !== null
            || $this->database->row('SELECT 1 AS found FROM presets WHERE id = ? AND public_number IS NOT NULL AND hidden_at IS NULL', [$id]) !== null;
    }

    private function newId(): string
    {
        do {
            $id = bin2hex(random_bytes(4));
        } while ($this->database->row('SELECT 1 AS found FROM collections WHERE id = ?', [$id]) !== null);

        return $id;
    }
}
