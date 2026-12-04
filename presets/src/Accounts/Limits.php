<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Database\Database;

/**
 * Counts what one person or one address does.
 *
 * An address and an account's number are kept scrambled, with a random key of the day. The first
 * count of a day deletes the keys and the counts of the days before, and without its key a scrambled
 * value says nothing.
 */
final readonly class Limits
{
    public function __construct(
        private Database $database,
        private int $now,
    ) {}

    /**
     * Counts one more for an address, and answers whether it is within the limit.
     *
     * @param string $of What is counted on its own, such as a preset's id.
     */
    public function allowsAddress(Limit $limit, string $address, string $of = ''): bool
    {
        return $this->allows($limit, 'address ' . Address::counted($address, $limit->prefix()) . ' ' . $of);
    }

    /** Counts one more for a person, and answers whether it is within the limit. */
    public function allowsPerson(Limit $limit, int $person, string $of = ''): bool
    {
        return $this->allows($limit, 'person ' . $person . ' ' . $of);
    }

    /**
     * How many a person has had counted in the time that runs now, up to the limit, without counting one more. A day
     * that has no key yet has counted nothing.
     */
    public function countedForPerson(Limit $limit, int $person, string $of = ''): int
    {
        $key = $this->todaysKey();
        if ($key === '') {
            return 0;
        }
        $row = $this->database->row('SELECT hits FROM limits WHERE what = ? AND who = ? AND since = ?', $this->values($limit, 'person ' . $person . ' ' . $of, $key));

        return min($limit->most(), (int) ($row['hits'] ?? 0));
    }

    /** Deletes the keys and the counts of the days before. A request that began yesterday leaves today's alone. */
    public function forget(): void
    {
        $today = gmdate('Y-m-d', $this->now);
        $this->database->change('DELETE FROM limit_keys WHERE day < ?', [$today]);
        $this->database->change('DELETE FROM limits WHERE since < ?', [$today . ' 00:00:00']);
    }

    /** Deletes the counts whose time is over. */
    public function forgetEnded(): void
    {
        foreach (Limit::cases() as $limit) {
            $this->database->change('DELETE FROM limits WHERE what = ? AND since <= ?', [$limit->value, gmdate('Y-m-d H:i:s', $this->now - $limit->seconds())]);
        }
    }

    private function allows(Limit $limit, string $who): bool
    {
        $values = $this->values($limit, $who, $this->key());
        $this->database->change('INSERT INTO limits (what, who, since, hits) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', $values);
        $row = $this->database->row('SELECT hits FROM limits WHERE what = ? AND who = ? AND since = ?', $values);

        return (int) ($row['hits'] ?? 0) <= $limit->most();
    }

    /**
     * The row a count of one person or one address is kept in: what is counted, who, scrambled with the day's key, and
     * when the time it counts in began.
     *
     * @return array{string, string, string}
     */
    private function values(Limit $limit, string $who, string $key): array
    {
        return [$limit->value, hash_hmac('sha256', $who, $key), gmdate('Y-m-d H:i:s', $this->now - $this->now % $limit->seconds())];
    }

    /** The day's key, or empty when nothing was counted today yet. */
    private function todaysKey(): string
    {
        return (string) ($this->database->row('SELECT secret FROM limit_keys WHERE day = ?', [gmdate('Y-m-d', $this->now)])['secret'] ?? '');
    }

    private function key(): string
    {
        $key = $this->todaysKey();
        if ($key !== '') {
            return $key;
        }
        $this->forget();
        // Of two requests that make the day's key, the first one's counts for both.
        $this->database->change('INSERT IGNORE INTO limit_keys (day, secret) VALUES (?, ?)', [gmdate('Y-m-d', $this->now), bin2hex(random_bytes(32))]);

        return $this->todaysKey();
    }
}
