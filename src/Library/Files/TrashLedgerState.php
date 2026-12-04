<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The State chip above the Settings, Trash table, saying whether the copy is still in the
 * trash.
 *
 * It defaults to All, because the page exists for the search case: someone hunting for a
 * file who does not yet know whether its copy survived. A default that hid half the ledger
 * would answer "no such file" to the question the page is for.
 */
enum TrashLedgerState: string
{
    case All     = '';
    case InTrash = 'in-trash';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::All     => 'All States',
            self::InTrash => 'In Trash',
            self::Removed => 'Removed',
        };
    }

    /** The SQL predicate this chip adds to the ledger query, or null for *All*. */
    public function condition(): ?string
    {
        return match ($this) {
            self::All     => null,
            self::InTrash => 'removed_at IS NULL',
            self::Removed => 'removed_at IS NOT NULL',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn(self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
