<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

/**
 * What the site keeps of a GitHub account: its number, its login, and the day it was made. GitHub's
 * answer holds more, and nothing else of it is read.
 */
final readonly class GitHubUser
{
    private function __construct(
        public int $id,
        public string $login,
        public string $since,
    ) {}

    /**
     * The account GitHub described, or null when it is not a person's or is not described as GitHub does.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $id    = $data['id'] ?? null;
        $login = $data['login'] ?? null;
        $since = $data['created_at'] ?? null;
        if (!is_int($id) || $id < 1 || ($data['type'] ?? null) !== 'User'
            || !is_string($login) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/D', $login) !== 1
            || !is_string($since) || preg_match('/^(\d{4})-(\d{2})-(\d{2})T/', $since, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return new self($id, $login, substr($since, 0, 10));
    }
}
