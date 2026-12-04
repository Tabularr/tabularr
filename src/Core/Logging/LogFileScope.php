<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * Which log files the Settings → Logs file table lists: the live logs, the rotated
 * archives, or both. Live is the default, because archives outnumber the live files
 * several times over and would otherwise push every user task log onto a later page.
 */
enum LogFileScope: string
{
    case Live = 'live';
    case Archived = 'archived';
    case All = 'all';

    /** The scope a query value names, and Live for anything else. */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom($value) ?? self::Live;
    }

    public function includes(LogFileInfo $file): bool
    {
        return match ($this) {
            self::Live => !$file->isArchive,
            self::Archived => $file->isArchive,
            self::All => true,
        };
    }

    /** The option label the file table's filter shows. */
    public function label(): string
    {
        return match ($this) {
            self::Live => 'Live',
            self::Archived => 'Archived',
            self::All => 'All',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn(self $scope): array => ['value' => $scope->value, 'label' => $scope->label()],
            self::cases(),
        );
    }
}
