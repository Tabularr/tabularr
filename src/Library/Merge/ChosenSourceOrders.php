<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Config\Model\MetadataSource;
use App\Library\MetadataChoices\ResolvedMetadataChoices;

/**
 * The source order of each field of a title that has metadata choices.
 *
 * A first source goes first for every field, whatever order the install gives the field. The ids are
 * left out, so a choice never changes which work a title is. A chosen language puts the metadata
 * providers first for the text they answer in it, and a chosen country for the certification.
 * See docs/METADATA_SOURCES.md "Choices for one title".
 */
final class ChosenSourceOrders
{
    /** The canonical fields that identify a title, which no choice moves. */
    public const array ID_FIELDS = [
        'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id',
        'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    /** The canonical title, season, and episode fields that are text in a language. */
    private const array TEXT_FIELDS = ['title', 'summary_id', 'tagline', 'genres_json', 'name'];

    private const string CERTIFICATION = 'certification';

    /**
     * Each given field's order, highest first.
     *
     * @param list<string> $fields The canonical fields.
     * @param list<string> $main The install's order.
     * @param array<string, list<string>> $own The fields that have an order of their own in the install.
     * @return array<string, list<string>>
     */
    public static function of(ResolvedMetadataChoices $choices, array $fields, array $main, array $own = []): array
    {
        $orders = [];
        foreach ($fields as $field) {
            $order = $own[$field] ?? $main;
            if (in_array($field, self::ID_FIELDS, true)) {
                $orders[$field] = $order;
                continue;
            }
            $order = self::firstOf($choices, $order);
            $providersFirst = ($choices->languageChosen && in_array($field, self::TEXT_FIELDS, true))
                || ($choices->countryChosen && $field === self::CERTIFICATION);
            $orders[$field] = $providersFirst ? self::providersFirst($order) : $order;
        }

        return $orders;
    }

    /**
     * An order with the title's first source ahead of the rest.
     *
     * @param list<string> $order
     * @return list<string>
     */
    public static function firstOf(ResolvedMetadataChoices $choices, array $order): array
    {
        $first = $choices->firstSource?->value;

        return $first === null ? $order : [$first, ...array_values(array_filter($order, static fn(string $source): bool => $source !== $first))];
    }

    /**
     * @param list<string> $order
     * @return list<string>
     */
    private static function providersFirst(array $order): array
    {
        $isProvider = static fn(string $source): bool => MetadataSource::tryFrom($source)?->isMetadataProvider() === true;

        return [
            ...array_values(array_filter($order, $isProvider)),
            ...array_values(array_filter($order, static fn(string $source): bool => !$isProvider($source))),
        ];
    }
}
