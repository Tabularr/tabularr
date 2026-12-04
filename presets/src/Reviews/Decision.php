<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * One line of the log.
 */
final readonly class Decision
{
    /**
     * @param int|null    $person The account it was about, or null when the account is gone.
     * @param string      $login  That account's login, or empty.
     * @param string|null $preset The preset's id.
     * @param string      $name   The name the preset had, or the release.
     */
    private function __construct(
        public string $madeAt,
        public Decided $what,
        public ?int $person,
        public string $login,
        public ?string $preset,
        public ?int $number,
        public string $name,
        public ?Reason $reason,
        public string $note,
    ) {}

    /**
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) ($row['made_at'] ?? ''),
            Decided::from((string) ($row['what'] ?? '')),
            isset($row['person']) ? (int) $row['person'] : null,
            (string) ($row['login'] ?? ''),
            isset($row['preset']) ? (string) $row['preset'] : null,
            isset($row['number']) ? (int) $row['number'] : null,
            (string) ($row['name'] ?? ''),
            Reason::tryFrom((string) ($row['reason'] ?? '')),
            (string) ($row['note'] ?? ''),
        );
    }

    public function at(): string
    {
        return substr($this->madeAt, 0, 16) . ' UTC';
    }
}
