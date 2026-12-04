<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

use PresetSite\Accounts\Person;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;

/**
 * Ratings that look as if they were made together, which the night lists for the reviewer. Nothing is
 * done about one by itself.
 */
final readonly class Bursts
{
    /** How far back the night looks at when presets were rated. */
    private const string LOOKS_BACK = '-30 days';

    private const int HOUR = 3_600;
    private const int WEEK = 7 * 86_400;

    /** How many presets of one author an account has to have rated. */
    private const int OF_ONE_AUTHOR = 3;

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private int $now,
    ) {}

    /** Lists them anew, and answers how many there are. */
    public function find(): int
    {
        $found = [...$this->ofPresets(), ...$this->ofAuthors()];
        $this->database->together(function () use ($found): void {
            $this->database->change('DELETE FROM bursts');
            foreach ($found as $burst) {
                $this->database->change(
                    'INSERT INTO bursts (kind, preset, community, author, found_at) VALUES (?, ?, (SELECT id FROM presets WHERE id = ?), ?, ?)',
                    [$burst['kind']->value, $burst['preset'], $burst['preset'], $burst['author'], gmdate('Y-m-d H:i:s', $this->now)],
                );
                $id = (int) ($this->database->row('SELECT LAST_INSERT_ID() AS id')['id'] ?? 0);
                foreach ($burst['people'] as $person) {
                    $this->database->change('INSERT INTO burst_people (burst, person) SELECT ?, github_id FROM people WHERE github_id = ?', [$id, $person]);
                }
            }
        });

        return count($found);
    }

    public function count(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM bursts')['found'] ?? 0);
    }

    /**
     * What the last night listed, with the accounts of each.
     *
     * @return list<array{kind: BurstKind, preset: string, name: string, author: Person|null, foundAt: string, people: list<array{person: Person, isVoid: bool}>}>
     */
    public function listed(): array
    {
        $people = [];
        foreach ($this->database->rows('SELECT b.burst, p.*, x.person AS void FROM burst_people b JOIN people p ON p.github_id = b.person LEFT JOIN voids x ON x.person = p.github_id ORDER BY b.burst, p.github_since, p.github_id') as $row) {
            $people[(int) $row['burst']][] = ['person' => Person::fromRow($row), 'isVoid' => $row['void'] !== null];
        }
        $bursts = [];
        foreach ($this->database->rows('SELECT b.id, b.kind, b.preset, b.found_at, v.name, a.* FROM bursts b LEFT JOIN people a ON a.github_id = b.author LEFT JOIN presets p ON p.id = b.community LEFT JOIN versions v ON v.preset = p.id AND v.number = p.public_number ORDER BY b.id') as $row) {
            $preset   = (string) ($row['preset'] ?? '');
            $bursts[] = [
                'kind'    => BurstKind::from((string) $row['kind']),
                'preset'  => $preset,
                'name'    => (string) ($row['name'] ?? $this->catalog->find($preset)->name ?? ''),
                'author'  => $row['github_id'] === null ? null : Person::fromRow($row),
                'foundAt' => (string) $row['found_at'],
                'people'  => $people[(int) $row['id']] ?? [],
            ];
        }

        return $bursts;
    }

    /**
     * The bursts a person is listed in, as an author or as one who rated.
     *
     * @return list<array{kind: string, preset: string|null, foundAt: string}>
     */
    public function of(int $person): array
    {
        return array_map(static fn(array $row): array => [
            'kind'    => (string) $row['kind'],
            'preset'  => $row['preset'] === null ? null : (string) $row['preset'],
            'foundAt' => (string) $row['found_at'],
        ], $this->database->rows('SELECT kind, preset, found_at FROM bursts b WHERE author = ? OR EXISTS (SELECT 1 FROM burst_people p WHERE p.burst = b.id AND p.person = ?) ORDER BY id', [$person, $person]));
    }

    /**
     * @return list<array{kind: BurstKind, preset: string|null, author: int|null, people: list<int>}>
     */
    private function ofPresets(): array
    {
        $rated = [];
        $rows  = $this->database->rows(
            'SELECT r.preset, r.person, r.rated_at, p.github_since FROM ratings r JOIN people p ON p.github_id = r.person LEFT JOIN voids x ON x.person = r.person WHERE x.person IS NULL AND r.rated_at >= ? ORDER BY r.preset, r.person',
            [gmdate('Y-m-d H:i:s', (int) strtotime(self::LOOKS_BACK, $this->now))],
        );
        foreach ($rows as $row) {
            $rated[(string) $row['preset']][] = ['person' => (int) $row['person'], 'ratedAt' => (int) strtotime($row['rated_at'] . ' UTC'), 'since' => (int) strtotime($row['github_since'] . ' UTC')];
        }
        $found = [];
        foreach ($rated as $preset => $ratings) {
            foreach ([[BurstKind::Hour, 'ratedAt', self::HOUR], [BurstKind::Week, 'since', self::WEEK]] as [$kind, $key, $seconds]) {
                $people = self::closest(array_map(static fn(array $rating): array => ['person' => $rating['person'], 'at' => $rating[$key]], $ratings), $seconds);
                if (count($people) >= $kind->least()) {
                    $found[] = ['kind' => $kind, 'preset' => (string) $preset, 'author' => null, 'people' => $people];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{kind: BurstKind, preset: string|null, author: int|null, people: list<int>}>
     */
    private function ofAuthors(): array
    {
        $authors = [];
        $rows    = $this->database->rows(
            'SELECT p.author, r.person, COUNT(*) AS found, (SELECT COUNT(*) FROM ratings o WHERE o.person = r.person) AS given FROM ratings r JOIN presets p ON p.id = r.community LEFT JOIN voids x ON x.person = r.person
             WHERE x.person IS NULL AND p.author IS NOT NULL GROUP BY p.author, r.person HAVING COUNT(*) >= ? ORDER BY p.author, r.person',
            [self::OF_ONE_AUTHOR],
        );
        foreach ($rows as $row) {
            // Someone who rates a great deal rates one author often too.
            if ((int) $row['found'] * 2 >= (int) $row['given']) {
                $authors[(int) $row['author']][] = (int) $row['person'];
            }
        }
        $found = [];
        foreach ($authors as $author => $people) {
            if (count($people) >= BurstKind::Author->least()) {
                $found[] = ['kind' => BurstKind::Author, 'preset' => null, 'author' => $author, 'people' => $people];
            }
        }

        return $found;
    }

    /**
     * The most people whose times lie within so many seconds of each other.
     *
     * @param list<array{person: int, at: int}> $times
     * @return list<int>
     */
    private static function closest(array $times, int $seconds): array
    {
        usort($times, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);
        $best  = [0, 0];
        $first = 0;
        foreach ($times as $last => $time) {
            while ($time['at'] - $times[$first]['at'] > $seconds) {
                $first++;
            }
            if ($last - $first + 1 > $best[1]) {
                $best = [$first, $last - $first + 1];
            }
        }

        return array_map(static fn(array $time): int => $time['person'], array_slice($times, $best[0], $best[1]));
    }
}
