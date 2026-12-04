<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\Cast;

/**
 * Reads the file ids an Edit Tracks preview or launch names. The dialog's own selection of
 * files and folders goes through {@see \App\Web\Services\MixedEditSelectionResolver}, which
 * holds it to {@see \App\Web\Services\EditFileLimit::trackFiles()}.
 */
final class TrackEditorSelectionResolver
{
    /** @return list<int> */
    public function extractIds(mixed $raw): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $value): int => Cast::toInt($value, 0), (array) $raw),
            static fn(int $id): bool => $id > 0,
        ));
    }
}
