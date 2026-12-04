<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * The volume and entry numbers a file name carries, as a {@see \App\Library\Scanner\MediaKindEntryParser} reads them.
 *
 * A series volume is a season and an entry an episode. The absolute numbers pair with the
 * entries by position when a name states both. A name that states nothing is {@see none()}.
 */
final readonly class EntryNumbers
{
    /**
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     */
    public function __construct(
        public ?int $volumeNumber,
        public array $entryNumbers,
        public array $absoluteNumbers = [],
    ) {}

    /** The answer for a name that carries no volume and no entry. */
    public static function none(): self
    {
        return new self(null, []);
    }
}
