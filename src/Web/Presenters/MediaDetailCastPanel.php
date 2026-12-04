<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Json;
use App\Web\Repositories\TitleCastMember;

/**
 * Formats cast initials, each actor's photo URL and links to the actor's titles in the Media
 * Table.
 */
final class MediaDetailCastPanel
{
    /**
     * The photo route, which asks the metadata providers for a member whose photo is theirs. The
     * photo's version makes the address change with the photo, so a browser keeps a photo for a
     * day and asks again once its address changes.
     */
    public static function photoUrl(TitleCastMember $member): string
    {
        $query = http_build_query(array_filter([
            'source' => $member->photoProvider === '' ? '' : 'provider',
            'v' => $member->photoVersion,
        ], static fn(string $value): bool => $value !== ''));

        return '/people/' . $member->personId . '/photo' . ($query === '' ? '' : '?' . $query);
    }

    /** The first and last name's initials, including Unicode names. */
    public static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return '?';
        }
        $initials = mb_substr($parts[0], 0, 1);
        if (count($parts) > 1) {
            $initials .= mb_substr($parts[count($parts) - 1], 0, 1);
        }
        return mb_strtoupper($initials);
    }

    /** Clears saved scopes so every title credited to the actor can match. */
    public static function filterUrl(string $name): string
    {
        $rules = Json::encodeValue([[
            'source' => 'title',
            'field' => 'actors',
            'operator' => 'eq',
            'values' => [$name],
            'connector' => 'and',
            'enabled' => true,
        ]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';

        return '/media?' . http_build_query([
            'temp_filters' => $rules,
            'filter_preset_id' => '__none__',
            'library_ids' => '__all__',
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
