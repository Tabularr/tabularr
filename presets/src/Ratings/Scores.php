<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

use PresetSite\Database\Database;

/**
 * Each preset's score, kept beside its ratings so that no page adds them up.
 *
 * Whatever changes a rating that counts has the preset counted again in the same transaction, and the
 * night counts every one.
 */
final readonly class Scores
{
    /** The ratings of a preset that count. An account's ratings the operator has voided do not. */
    private const string COUNTING = 'FROM ratings r WHERE r.preset = totals.preset AND NOT EXISTS (SELECT 1 FROM voids x WHERE x.person = r.person)';

    public function __construct(
        private Database $database,
    ) {}

    public function of(string $preset): Score
    {
        return Score::fromRow($this->database->row('SELECT downloads, ratings, stars FROM totals WHERE preset = ?', [$preset]) ?? []);
    }

    /** The mean of every rating that counts, or 0 without one. */
    public function mean(): float
    {
        $row     = $this->database->row('SELECT COALESCE(SUM(ratings), 0) AS ratings, COALESCE(SUM(stars), 0) AS stars FROM totals');
        $ratings = (int) ($row['ratings'] ?? 0);

        return $ratings === 0 ? 0.0 : (int) ($row['stars'] ?? 0) / $ratings;
    }

    /** Makes a preset's row, which nobody else changes until the work around is done. */
    public function begin(string $preset): void
    {
        $this->database->change('INSERT INTO totals (preset, community) VALUES (?, (SELECT id FROM presets WHERE id = ?)) ON DUPLICATE KEY UPDATE preset = VALUES(preset)', [$preset, $preset]);
    }

    /** Lets nobody else change a preset's row until the work around is done. */
    public function lock(string $preset): void
    {
        $this->database->row('SELECT preset FROM totals WHERE preset = ? FOR UPDATE', [$preset]);
    }

    public function addDownload(string $preset): void
    {
        $this->database->change('INSERT INTO totals (preset, community, downloads) VALUES (?, (SELECT id FROM presets WHERE id = ?), 1) ON DUPLICATE KEY UPDATE downloads = downloads + 1', [$preset, $preset]);
    }

    /** Counts that an app saved a preset, which is no download. */
    public function addSave(string $preset): void
    {
        $this->database->change('INSERT INTO totals (preset, community, saves) VALUES (?, (SELECT id FROM presets WHERE id = ?), 1) ON DUPLICATE KEY UPDATE saves = saves + 1', [$preset, $preset]);
    }

    /** Counts a preset's ratings again. One that is gone has none and gets no row. */
    public function count(string $preset): void
    {
        if ($this->database->change(self::update() . ' WHERE preset = ?', [$preset]) === 0) {
            $this->database->change('INSERT IGNORE INTO totals (preset, community) SELECT preset, community FROM ratings WHERE preset = ? LIMIT 1', [$preset]);
            $this->database->change(self::update() . ' WHERE preset = ?', [$preset]);
        }
    }

    public function countAll(): void
    {
        $this->database->change(self::update());
    }

    /**
     * The presets a person rated, whose scores change with the person.
     *
     * @return list<string>
     */
    public function ratedBy(int $person): array
    {
        return array_map(static fn(array $row): string => (string) $row['preset'], $this->database->rows('SELECT preset FROM ratings WHERE person = ? ORDER BY preset', [$person]));
    }

    private static function update(): string
    {
        return 'UPDATE totals SET ratings = (SELECT COUNT(*) ' . self::COUNTING . '), stars = (SELECT COALESCE(SUM(r.stars), 0) ' . self::COUNTING . ')';
    }
}
