<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

/**
 * One value a catalog supplies: the stored value, the name a person reads, and aliases that
 * a search matches and the menu never shows, such as `ger` and `deutsch` for German.
 *
 * An entry with members stands for several values, as `@video` stands for its extensions.
 * The menu lists it under Groups with its detail, such as `26 extensions`, and names the
 * members on hover. The encoded entry carries `members` and `detail` only for such an entry.
 *
 * An entry that is not offered names a stored value and is in no menu.
 */
final readonly class CatalogEntry
{
    /**
     * @param list<string> $aliases
     * @param list<string> $members
     */
    public function __construct(
        public string $value,
        public string $label,
        public array $aliases = [],
        public array $members = [],
        public string $detail = '',
        public bool $isOffered = true,
    ) {}

    /** @return array{value: string, label: string, aliases: list<string>, members?: list<string>, detail?: string, offered?: false} */
    public function toArray(): array
    {
        $entry = ['value' => $this->value, 'label' => $this->label, 'aliases' => $this->aliases];
        if ($this->members !== []) {
            $entry['members'] = $this->members;
            $entry['detail'] = $this->detail;
        }
        if (!$this->isOffered) {
            $entry['offered'] = false;
        }

        return $entry;
    }
}
