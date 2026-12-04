<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Utils\RowCast;

/**
 * One stored `media_title_people` credit, as {@see PeopleRepository::replaceTitlePeople()}
 * compares it with the credits a sync brings. A credit with a provider connection is a
 * metadata provider's, and one without is Plex's or the credit router's. A Plex credit names the
 * server connection whose sync wrote it, and `$serverInUse` says whether that connection is on and
 * not deleted, so another server's sync knows whether to take the credit over.
 */
final readonly class TitleCreditRow
{
    public function __construct(
        public int $id,
        public int $personId,
        public string $roleKind,
        public ?string $characterName,
        public int $sortOrder,
        public ?int $providerConnectionId,
        public ?int $serverConnectionId = null,
        public bool $serverInUse = false,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['person_id'] ?? null),
            RowCast::string($row['role_kind'] ?? null),
            RowCast::nullableString($row['character_name'] ?? null),
            RowCast::int($row['sort_order'] ?? null),
            RowCast::nullableInt($row['provider_connection_id'] ?? null),
            RowCast::nullableInt($row['server_connection_id'] ?? null),
            RowCast::int($row['server_in_use'] ?? null) === 1,
        );
    }

    /** The key `media_title_people` is unique on within one title. */
    public function key(): string
    {
        return self::keyOf($this->personId, $this->roleKind);
    }

    /** The key of a person in a role, as {@see key()} spells it. */
    public static function keyOf(int $personId, string $roleKind): string
    {
        return $personId . "\x1F" . $roleKind;
    }
}
