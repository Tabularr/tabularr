<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

/**
 * One condition key a v1 search takes, such as `audio.language_normalized`, with the kind of
 * value it compares and the operators it offers. {@see ConditionCatalog} builds every one.
 */
final readonly class ConditionKey
{
    /**
     * @param non-empty-list<string> $operators
     * @param list<string> $choices The values a `choice` key takes, and empty for any other kind.
     */
    public function __construct(
        public string $key,
        public string $source,
        public string $field,
        public string $kind,
        public array $operators,
        public array $choices,
        public bool $perTrack,
        public bool $comparable,
        public bool $retired,
    ) {}

    /** Whether the key's values are paths in this app's view, which a caller writes in its own. */
    public function holdsPaths(): bool
    {
        return in_array($this->key, ConditionCatalog::PATH_KEYS, true);
    }
}
