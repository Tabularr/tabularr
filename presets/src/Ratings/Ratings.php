<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Person;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Reviews\Blocks;

/**
 * What people think of a preset: one to five stars, one rating for each person and preset.
 */
final readonly class Ratings
{
    public const int MOST_STARS = 5;

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private Scores $scores,
        private Voids $voids,
        private Blocks $blocks,
        private Limits $limits,
        private int $now,
    ) {}

    /** Takes a person's rating in place of the one before, or answers why not. */
    public function rate(Person $person, string $preset, int $stars): ?RateRefusal
    {
        return $this->database->together(function () use ($person, $preset, $stars): ?RateRefusal {
            // A block or a void of this moment is seen here, or sees this rating.
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person->id]);
            $refusal = $this->refusal($person, $preset, true) ?? ($this->limits->allowsPerson(Limit::Rating, $person->id) ? null : RateRefusal::Today);
            if ($refusal !== null) {
                return $refusal;
            }
            $this->scores->begin($preset);
            $this->database->change(
                'INSERT INTO ratings (person, preset, community, stars, rated_at) VALUES (?, ?, (SELECT id FROM presets WHERE id = ?), ?, ?) ON DUPLICATE KEY UPDATE stars = VALUES(stars), rated_at = VALUES(rated_at)',
                [$person->id, $preset, $preset, max(1, min(self::MOST_STARS, $stars)), gmdate('Y-m-d H:i:s', $this->now)],
            );
            $this->scores->count($preset);

            return null;
        });
    }

    /** Takes a person's rating back. */
    public function takeBack(int $person, string $preset): void
    {
        $this->database->together(function () use ($person, $preset): void {
            $this->scores->lock($preset);
            $this->database->change('DELETE FROM ratings WHERE person = ? AND preset = ?', [$person, $preset]);
            $this->scores->count($preset);
        });
    }

    /** The stars a person gave a preset, or 0. */
    public function stars(int $person, string $preset): int
    {
        return (int) ($this->database->row('SELECT stars FROM ratings WHERE person = ? AND preset = ?', [$person, $preset])['stars'] ?? 0);
    }

    /**
     * Why a person cannot rate a preset, or null.
     *
     * @param bool $locks Whether the preset stays as it is until the work around is done.
     */
    public function refusal(Person $person, string $preset, bool $locks = false): ?RateRefusal
    {
        if ($this->catalog->find($preset) !== null) {
            return RateRefusal::Tabularr;
        }
        $row = $this->database->row(
            'SELECT author FROM presets WHERE id = ? AND public_number IS NOT NULL AND hidden_at IS NULL' . ($locks ? ' LOCK IN SHARE MODE' : ''),
            [$preset],
        );

        return match (true) {
            $row === null                                      => RateRefusal::Gone,
            (int) ($row['author'] ?? 0) === $person->id        => RateRefusal::Own,
            $this->blocks->find($person->id) !== null          => RateRefusal::Blocked,
            $this->voids->find($person->id) !== null           => RateRefusal::Voided,
            $person->isNew($this->now)                         => RateRefusal::Young,
            !$this->hasDownloaded($person->id, $preset)        => RateRefusal::NotDownloaded,
            default                                            => null,
        };
    }

    /**
     * Everything a person rated, the newest first. A preset of Tabularr's that is gone has no name.
     *
     * @return list<array{preset: string, name: string, stars: int, ratedAt: string}>
     */
    public function of(int $person): array
    {
        return array_map(fn(array $row): array => [
            'preset'  => (string) $row['preset'],
            'name'    => (string) ($row['name'] ?? $this->catalog->find((string) $row['preset'])->name ?? ''),
            'stars'   => (int) $row['stars'],
            'ratedAt' => (string) $row['rated_at'],
        ], $this->database->rows('SELECT r.preset, r.stars, r.rated_at, v.name FROM ratings r LEFT JOIN presets p ON p.id = r.community LEFT JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE r.person = ? ORDER BY r.rated_at DESC, r.preset', [$person]));
    }

    private function hasDownloaded(int $person, string $preset): bool
    {
        return $this->database->row('SELECT 1 AS found FROM person_downloads WHERE person = ? AND preset = ?', [$person, $preset]) !== null;
    }
}
