<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

/** Keeps explicit empty lists and the case of typed codec names. */
final class RemovalOptionList
{
    /** @return list<string> */
    public static function read(mixed $value, bool $lowercase = false): array
    {
        if (!is_array($value)) {
            return [];
        }
        $values = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $clean = trim($item);
                $values[] = $lowercase ? strtolower($clean) : $clean;
            }
        }
        return array_values(array_unique($values));
    }
}
