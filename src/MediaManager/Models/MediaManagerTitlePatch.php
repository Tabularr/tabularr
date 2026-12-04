<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The fields a person changed in Edit Title, keyed by {@see MediaManagerTitleField::$key}.
 *
 * A toggle carries a bool and a choice carries the chosen option's value. The editor refuses
 * a key its form does not offer as editable.
 */
final readonly class MediaManagerTitlePatch
{
    /** @param array<string, bool|string> $values */
    public function __construct(public array $values) {}

    public function isEmpty(): bool
    {
        return $this->values === [];
    }
}
