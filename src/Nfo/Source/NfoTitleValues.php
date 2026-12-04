<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Model\MediaKind;
use App\Core\Utils\CountryNames;
use App\Core\Utils\Json;
use App\MediaInfo\Parsing\ReleaseKindVocabulary;

/** What a title's NFO file says, in the words the merge uses. */
final class NfoTitleValues
{
    /**
     * The statuses tools write, in lower case and with letters alone, in the app's vocabulary that
     * Sonarr's and Radarr's values use. {@see SERIES_STATUSES} holds those a series has in other words.
     */
    private const array STATUSES = [
        'continuing'      => 'continuing',
        'returningseries' => 'continuing',
        'ended'           => 'ended',
        'canceled'        => 'ended',
        'upcoming'        => 'upcoming',
        'pilot'           => 'upcoming',
        'released'        => 'released',
        'incinemas'       => 'inCinemas',
        'announced'       => 'announced',
        'rumored'         => 'announced',
        'planned'         => 'announced',
        'inproduction'    => 'announced',
        'postproduction'  => 'announced',
    ];

    private const array SERIES_STATUSES = [
        'announced'      => 'upcoming',
        'rumored'        => 'upcoming',
        'planned'        => 'upcoming',
        'inproduction'   => 'upcoming',
        'postproduction' => 'upcoming',
    ];

    /** The status in the app's vocabulary for the kind of title, or null for one it has no word for. */
    public static function status(?string $status, string $titleKind): ?string
    {
        if ($status === null) {
            return null;
        }
        $word = str_replace('ll', 'l', preg_replace('/[^a-z]/', '', strtolower($status)) ?? '');

        return ($titleKind === MediaKind::Series->titleKind() ? self::SERIES_STATUSES[$word] ?? null : null) ?? self::STATUSES[$word] ?? null;
    }

    /**
     * The type of an album in the closed vocabulary, or null for one it has no word for. Kodi joins a
     * type and its secondary types by a slash, and the first that is known counts.
     */
    public static function albumType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        foreach ([$type, ...preg_split('~[/,;+|]~', $type) ?: []] as $part) {
            $known = ReleaseKindVocabulary::CANONICAL[strtolower(trim($part))] ?? null;
            if ($known !== null) {
                return $known;
            }
        }

        return null;
    }

    /** The countries as a JSON list of alpha-2 codes, or null when none is known. */
    public static function countries(?string $countriesJson): ?string
    {
        $codes = [];
        foreach (self::list($countriesJson) as $country) {
            $code = is_string($country) ? CountryNames::code($country) : null;
            if ($code !== null && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes === [] ? null : Json::encodeValue($codes);
    }

    /**
     * The certification in one country, as an alpha-2 code: the one that names the country, else the
     * first that names none. One with another country's name in front is never the title's.
     */
    public static function certification(?string $certificationsJson, string $country): ?string
    {
        $plain = null;
        foreach (self::list($certificationsJson) as $certification) {
            $rating = is_array($certification) ? $certification['rating'] ?? null : null;
            if (!is_array($certification) || !is_string($rating)) {
                continue;
            }
            $named = $certification['country'] ?? null;
            if (!is_string($named)) {
                $plain ??= $rating;
            } elseif (CountryNames::code($named) === strtoupper($country)) {
                return $rating;
            }
        }

        return $plain;
    }

    /** @return array<mixed> */
    private static function list(?string $json): array
    {
        $decoded = $json === null ? null : Json::decodeValue($json, $problem);

        return is_array($decoded) ? $decoded : [];
    }
}
