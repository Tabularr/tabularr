<?php

declare(strict_types=1);

namespace PresetSite\Community;

use PresetSite\Accounts\People;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Entry;
use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Published;
use PresetSite\Catalog\Query;
use PresetSite\Catalog\Slug;
use PresetSite\Database\Database;
use PresetSite\Releases\Redrawing;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Releases\ShownRelease;
use PresetSite\Submissions\License;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\VersionState;

/**
 * The presets people made, as everyone sees them: each one's public version alone, and none that reports
 * hide.
 */
final readonly class PublicPresets
{
    private const string JOINED = 'presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number LEFT JOIN people a ON a.github_id = p.author';

    /** The author's login as these pages show it, which is empty for a former user. */
    private const string LOGIN = People::SHOWN_LOGIN . ' AS login';

    /** What is public and not hidden. */
    private const string SHOWN = 'p.public_number IS NOT NULL AND p.hidden_at IS NULL';

    public function __construct(
        private Database $database,
        private ShownRelease $release,
    ) {}

    /** The release whose results and previews are shown. */
    public function release(): string
    {
        return $this->release->name();
    }

    public function count(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM presets p WHERE ' . self::SHOWN)['found'] ?? 0);
    }

    /**
     * Every one that holds the words asked for, as the list counts and sorts it. The server looks for the
     * words, so that no page reads the texts of every preset.
     *
     * @return list<Entry>
     */
    public function entries(Query $query): array
    {
        $values = [];
        $sql    = 'SELECT p.id, p.kind, p.public_since, v.name, v.category, v.decided_at, t.downloads, t.ratings, t.stars FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number LEFT JOIN totals t ON t.preset = p.id';
        if ($query->works) {
            $sql    .= ' LEFT JOIN release_results r ON r.preset = p.id AND r.number = v.number AND r.drawn_with = ? AND r.result IN (?, ?)';
            $values  = [$this->release->name(), ReleaseResult::Loses->value, ReleaseResult::Refused->value];
        }
        $sql .= ' WHERE ' . self::SHOWN . ($query->works ? ' AND r.preset IS NULL' : '') . str_repeat(' AND INSTR(v.search, ?) > 0', count($query->words));

        return array_map(Entry::fromRow(...), $this->database->rows($sql, [...$values, ...$query->words]));
    }

    /**
     * A login as GitHub writes it now, found in any case because GitHub logins ignore case, or null when no account
     * holds it. Of accounts that share one, it is that of the one that holds it, `People::HOLDS_FIRST`.
     */
    public function holder(string $login): ?string
    {
        $row = $this->database->row('SELECT login FROM people WHERE LOWER(login) = LOWER(?) ORDER BY ' . People::HOLDS_FIRST . ' LIMIT 1', [$login]);

        return $row === null ? null : (string) $row['login'];
    }

    /**
     * Every public one of the account that holds a login, in any case, as the list counts and sorts it. Of accounts
     * that share the login, it is the one `holder()` names, so that a page never adds two people together.
     *
     * @return list<Entry>
     */
    public function ofAuthor(string $login): array
    {
        return array_map(Entry::fromRow(...), $this->database->rows(
            'SELECT p.id, p.kind, p.public_since, v.name, v.category, v.decided_at, t.downloads, t.ratings, t.stars FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number LEFT JOIN totals t ON t.preset = p.id
             WHERE p.author = (SELECT github_id FROM people WHERE LOWER(login) = LOWER(?) ORDER BY ' . People::HOLDS_FIRST . ' LIMIT 1) AND ' . self::SHOWN,
            [$login],
        ));
    }

    /**
     * What the cards of the list show of some.
     *
     * @param list<string> $ids
     * @return array<string, Preset> By id.
     */
    public function cards(array $ids): array
    {
        $cards = [];
        if ($ids !== []) {
            $rows = $this->database->rows('SELECT p.id, p.kind, ' . self::LOGIN . ', v.number, v.name, v.category, v.description, v.license, v.made_with, v.decided_at FROM ' . self::JOINED . ' WHERE ' . self::SHOWN . ' AND p.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids);
            foreach ($rows as $row) {
                $cards[(string) $row['id']] = self::preset($row, Facts::fromArray([]), new Published((string) ($row['login'] ?? ''), License::from((string) $row['license']), (int) $row['number'], updated: (string) ($row['decided_at'] ?? '')));
            }
        }

        return $cards;
    }

    /**
     * The latest ones in the order of the list for the app, each with its version, the length of its file, and the
     * `[` and `{` of its file and texts, which an app counts. Both numbers are kept with the version, which its
     * approval writes, so that a request for a part of the list reads none of the files.
     *
     * A version that holds a size of 0 was approved by the code that wrote neither number, after
     * `009-the-lists-counts.sql` ran and before the upload. Its numbers are read from its file and
     * texts in a second statement for those versions alone, as 009 counts them, because a part of the
     * list that reckoned such a version at nothing could pass what an app accepts.
     *
     * @return list<array{id: string, number: int, size: int, brackets: int}>
     */
    public function listed(int $most): array
    {
        $listed = array_map(
            static fn(array $row): array => ['id' => (string) $row['id'], 'number' => (int) $row['number'], 'size' => (int) $row['size'], 'brackets' => (int) $row['brackets']],
            $this->database->rows(
                'SELECT p.id, v.number, v.size, v.brackets FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE ' . self::SHOWN . ' ORDER BY v.decided_at DESC, p.id LIMIT ' . $most,
            ),
        );
        $unkept = array_values(array_column(array_filter($listed, static fn(array $entry): bool => $entry['size'] === 0), 'id'));
        if ($unkept === []) {
            return $listed;
        }
        $texts = 'CONCAT(v.json, v.name, v.category, v.description, v.words, v.made_with, v.changes)';
        $counted = array_column($this->database->rows(
            'SELECT p.id, LENGTH(v.json) AS size, LENGTH(' . $texts . ") - LENGTH(REPLACE(REPLACE(" . $texts . ", '[', ''), '{', '')) AS brackets
             FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE p.id IN (" . implode(', ', array_fill(0, count($unkept), '?')) . ')',
            $unkept,
        ), null, 'id');

        // The counted numbers replace the kept ones in their places, so each entry keeps the order of its shape.
        return array_map(
            static fn(array $entry): array => isset($counted[$entry['id']])
                ? [...$entry, 'size' => (int) $counted[$entry['id']]['size'], 'brackets' => (int) $counted[$entry['id']]['brackets']]
                : $entry,
            $listed,
        );
    }

    /**
     * Everything the list for the app says of some, with their files and what people did with them, in the order asked for.
     * One that is no longer public is left out.
     *
     * @param list<string> $ids
     * @return list<array<string, string|int|null>>
     */
    public function listRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->database->rows(
            'SELECT p.id, p.kind, p.public_since, ' . self::LOGIN . ', v.number, v.name, v.category, v.description, v.words, v.license, v.made_with, v.json, v.decided_at, v.changes,
                    COALESCE(t.downloads, 0) AS downloads, COALESCE(t.saves, 0) AS saves, COALESCE(t.ratings, 0) AS ratings, COALESCE(t.stars, 0) AS stars
             FROM ' . self::JOINED . ' LEFT JOIN totals t ON t.preset = p.id WHERE ' . self::SHOWN . ' AND p.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids,
        );
        $byId = array_column($rows, null, 'id');

        return array_values(array_filter(array_map(static fn(string $id): ?array => $byId[$id] ?? null, $ids)));
    }

    /** One with everything its page says, or null when nothing of it is public. */
    public function find(string $id): ?Preset
    {
        $shown = $this->release->name();
        $row   = $this->database->row(
            "SELECT p.id, p.kind, p.author, " . self::LOGIN . ", v.number, v.name, v.category, v.description, v.license, v.search, v.made_with, v.json, v.facts, v.decided_at, r.result, r.notes, r.facts AS seen,
                    (SELECT d.drawn_with FROM drawings d WHERE d.preset = p.id AND d.number = v.number AND d.name = 'table' ORDER BY d.drawn_with = ? DESC, d.drawn_with LIMIT 1) AS drawn
             FROM " . self::JOINED . ' LEFT JOIN release_results r ON r.preset = p.id AND r.number = v.number AND r.drawn_with = ? WHERE p.id = ? AND ' . self::SHOWN,
            [$shown, $shown, $id],
        );
        if ($row === null) {
            return null;
        }
        $seen   = (string) ($row['seen'] ?? '');
        $result = ReleaseResult::tryFrom((string) ($row['result'] ?? ''));

        return self::preset($row, Facts::fromJson($seen === '' ? (string) $row['facts'] : $seen), new Published(
            (string) ($row['login'] ?? ''),
            License::from((string) $row['license']),
            (int) $row['number'],
            (string) ($row['drawn'] ?? ''),
            $result,
            Redrawing::notes((string) ($row['notes'] ?? '')),
            array_map(
                static fn(array $version): array => ['number' => (int) $version['number'], 'approvedAt' => substr((string) ($version['decided_at'] ?? ''), 0, 10)],
                $this->database->rows('SELECT number, decided_at FROM versions WHERE preset = ? AND state = ? ORDER BY number DESC', [$id, VersionState::Approved->value]),
            ),
            updated: (string) ($row['decided_at'] ?? ''),
        ));
    }

    /** Whether reports hide one that would be public. */
    public function isHidden(string $id): bool
    {
        return $this->database->row('SELECT 1 AS found FROM presets WHERE id = ? AND public_number IS NOT NULL AND hidden_at IS NOT NULL', [$id]) !== null;
    }

    /** A drawing of one's public version, or null. */
    public function drawing(string $id, Drawing $drawing): ?string
    {
        $row = $this->database->row(
            'SELECT d.html FROM drawings d JOIN presets p ON p.id = d.preset AND p.public_number = d.number WHERE p.id = ? AND d.name = ? AND ' . self::SHOWN . ' ORDER BY d.drawn_with = ? DESC, d.drawn_with LIMIT 1',
            [$id, $drawing->value, $this->release->name()],
        );

        return $row === null ? null : (string) $row['html'];
    }

    /** An approved version of one that is public, for its file, or null. */
    public function version(string $id, int $number): ?Submission
    {
        $row = $this->database->row('SELECT ' . Submission::PUBLIC_COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.id = ? AND ' . self::SHOWN . ' AND v.number = ? AND v.state = ?', [$id, $number, VersionState::Approved->value]);

        return $row === null ? null : Submission::fromRow($row);
    }

    /**
     * The public version of each, with its file, for the weekly export.
     *
     * @return \Generator<Submission>
     */
    public function all(): \Generator
    {
        foreach ($this->database->rows('SELECT id FROM presets WHERE public_number IS NOT NULL ORDER BY id') as $id) {
            $row = $this->database->row('SELECT ' . Submission::PUBLIC_COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.id = ? AND v.number = p.public_number AND ' . self::SHOWN, [$id['id']]);
            if ($row !== null) {
                yield Submission::fromRow($row);
            }
        }
    }

    /**
     * @param array<string, string|int|null> $row
     */
    private static function preset(array $row, Facts $facts, Published $published): Preset
    {
        $text = static fn(string $key): string => (string) ($row[$key] ?? '');
        $slug = Slug::of($text('name'));

        return Preset::fromArray([
            'id'          => $text('id'),
            'slug'        => $slug,
            'kind'        => $text('kind'),
            'name'        => $text('name'),
            'category'    => $text('category'),
            'description' => $text('description'),
            'file'        => (Kind::tryFrom($text('kind')) ?? Kind::Column)->fileName($slug),
            'json'        => $text('json'),
            'made_with'   => $text('made_with'),
            'search'      => $text('search'),
            'matches'     => $facts->matches,
            'marks'       => $facts->marks,
            'rules'       => $facts->rules,
            'columns'     => $facts->columns,
            'empty'       => $facts->empty,
        ], $published);
    }
}
