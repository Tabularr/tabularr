<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Http\RequestJson;
use App\Core\Utils\Cast;

/**
 * The paths the path dialog edits at once, and the fields the person changed, as its form posts them. A
 * request with no `targets` field comes from the dialog of one path.
 */
final class SelectedLibraryPaths
{
    /** The fields a save of several paths may change, as the form posts them. */
    public const array FIELDS = [
        'read_only', 'inotify_enabled', 'read_nfo',
        'metadata_source', 'episode_order', 'provider_language', 'certification_country', 'use_original_title',
    ];

    /**
     * Each selected path, as its library's config key and its folder, or null for the dialog of one path.
     *
     * @param array<array-key, mixed> $body
     * @return list<array{library: string, path: string}>|null
     */
    public static function targets(array $body): ?array
    {
        $raw = $body['targets'] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        // A list that cannot be read selects nothing, which the save refuses as an empty selection.
        $decoded = RequestJson::decodeValue($raw, $error);
        $targets = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            $library = is_array($entry) ? trim(Cast::toString($entry['library'] ?? '')) : '';
            $path = is_array($entry) ? Cast::toString($entry['path'] ?? '') : '';
            if ($library !== '' && $path !== '') {
                $targets[] = ['library' => $library, 'path' => $path];
            }
        }

        return $targets;
    }

    /**
     * The fields the person changed, each with what the form posts for it. A checked box posts its value
     * and a cleared one posts nothing, which is '' here.
     *
     * @param array<array-key, mixed> $body
     * @return array<string, string>
     */
    public static function chosen(array $body): array
    {
        $named = array_map('trim', explode(',', Cast::toString($body['bulk_changed'] ?? '')));
        $chosen = [];
        foreach (array_intersect(self::FIELDS, $named) as $field) {
            $chosen[$field] = trim(Cast::toString($body[$field] ?? ''));
        }

        return $chosen;
    }
}
