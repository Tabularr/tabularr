<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

use PresetSite\Database\Database;

/**
 * The accounts whose ratings do not count.
 *
 * It is kept by GitHub's number and outlives the account here, or deleting the account and signing in
 * again would end it.
 */
final readonly class Voids
{
    public function __construct(
        private Database $database,
        private Scores $scores,
        private int $now,
    ) {}

    /** When a person's ratings were voided, or null. */
    public function find(int $person): ?string
    {
        $row = $this->database->row('SELECT made_at FROM voids WHERE person = ?', [$person]);

        return $row === null ? null : (string) $row['made_at'];
    }

    /** Voids a person's ratings, and answers whether they counted before. */
    public function add(int $person): bool
    {
        return $this->change($person, fn(): bool => $this->database->change('INSERT IGNORE INTO voids (person, made_at) VALUES (?, ?)', [$person, gmdate('Y-m-d H:i:s', $this->now)]) === 1);
    }

    /** Lets a person's ratings count again, and answers whether they did not before. */
    public function delete(int $person): bool
    {
        return $this->change($person, fn(): bool => $this->database->change('DELETE FROM voids WHERE person = ?', [$person]) === 1);
    }

    /**
     * @param \Closure(): bool $work
     */
    private function change(int $person, \Closure $work): bool
    {
        return $this->database->together(function () use ($person, $work): bool {
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person]);
            $changed = $work();
            foreach ($changed ? $this->scores->ratedBy($person) : [] as $preset) {
                $this->scores->count($preset);
            }

            return $changed;
        });
    }
}
