<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

/**
 * A person who signed in: everything the site keeps of them but what they made here.
 */
final readonly class Person
{
    /** How old a GitHub account is before it counts as any other. */
    private const int NEW_DAYS = 30;

    /**
     * @param int    $id       GitHub's number of the account, which never changes.
     * @param string $login    The account's name, which can change and is read at each sign-in.
     * @param string $since    The day the GitHub account was made.
     * @param string $firstDay The day of the first sign-in.
     * @param string $lastDay  The day of the latest sign-in.
     */
    public function __construct(
        public int $id,
        public string $login,
        public string $since,
        public string $firstDay,
        public string $lastDay,
    ) {}

    /**
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['github_id'] ?? 0),
            (string) ($row['login'] ?? ''),
            (string) ($row['github_since'] ?? ''),
            (string) ($row['first_day'] ?? ''),
            (string) ($row['last_day'] ?? ''),
        );
    }

    /** Whether the GitHub account was made in the last 30 days. */
    public function isNew(int $now): bool
    {
        return $this->since > gmdate('Y-m-d', $now - self::NEW_DAYS * 86_400);
    }
}
