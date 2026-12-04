<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;

/**
 * Reads every name a Sonarr or Radarr item gives its title besides the main title, as the
 * rows `media_title_names` stores.
 *
 * Radarr answers `originalTitle` and `alternateTitles` as `{sourceType, movieMetadataId, title,
 * id}`. Sonarr answers `alternateTitles` as `{title, seasonNumber, sceneSeasonNumber?,
 * sceneOrigin?, comment?}`, and Sonarr 5 adds `translations` as `{language: {id, name}, title,
 * overview}`. The bulk path hands an alternate over as a bare string and a translation as its
 * language and title joined; see {@see ServarrTypeMeta::$itemFlattenKeys} and
 * {@see ServarrTypeMeta::$itemJoinKeys}. Every shape is accepted, so the caller never has to know
 * which path found the item.
 */
final class ServarrTitleNames
{
    /**
     * The original title, then each translation, then each alternate, without repeats or the
     * main title.
     *
     * A translation comes before an alternate of the same spelling because it names its
     * language. Haruhi's German title is both on Sonarr 5.
     *
     * @param array<string, mixed> $apiItem
     * @return list<TitleName>
     */
    public static function fromApiItem(array $apiItem, ?string $mainTitle): array
    {
        $names = [];
        $original = $apiItem['originalTitle'] ?? null;
        if (is_scalar($original)) {
            $names[] = new TitleName(TitleNameKind::Original, (string) $original);
        }
        foreach (self::listOf($apiItem['translations'] ?? null) as $entry) {
            $translation = self::translation($entry);
            if ($translation !== null) {
                $names[] = $translation;
            }
        }
        foreach (self::listOf($apiItem['alternateTitles'] ?? null) as $entry) {
            $value = is_array($entry) ? ($entry['title'] ?? null) : $entry;
            if (is_scalar($value)) {
                $names[] = new TitleName(TitleNameKind::Alternate, (string) $value);
            }
        }

        return TitleName::distinct($names, $mainTitle);
    }

    /** One translation entry in either shape, or null when it carries no title. */
    private static function translation(mixed $entry): ?TitleName
    {
        if (is_string($entry)) {
            $parts = explode(ServarrTypeMeta::JOINED_FIELD_SEPARATOR, $entry, 2);

            return count($parts) === 2 ? new TitleName(TitleNameKind::Translation, $parts[1], $parts[0]) : null;
        }
        if (!is_array($entry) || !is_scalar($entry['title'] ?? null)) {
            return null;
        }
        $language = $entry['language'] ?? null;
        $languageName = is_array($language) ? ($language['name'] ?? null) : $language;

        return new TitleName(
            TitleNameKind::Translation,
            (string) $entry['title'],
            is_scalar($languageName) ? (string) $languageName : null,
        );
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
