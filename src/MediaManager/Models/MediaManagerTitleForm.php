<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** The Edit Title form of one title in one media manager connection, in display order. */
final readonly class MediaManagerTitleForm
{
    /** @param list<MediaManagerTitleField> $fields */
    public function __construct(
        public string $connectionName,
        public array  $fields,
    ) {}

    /** The field with this key, or null when the form has none. */
    public function field(string $key): ?MediaManagerTitleField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }
}
