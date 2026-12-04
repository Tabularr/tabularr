<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Utils\Cast;

/**
 * The columns a style can draw as a bar, stars, or a meter, and the range of the ones that
 * have a known one.
 *
 * A number column holds a quantity. An id, a stream index, and the packed episode ordinal are
 * numbers that measure nothing, so they are left out.
 */
final class NumberColumns
{
    /** The filter field types that hold a quantity. */
    private const array TYPES = ['integer', 'decimal', 'bytes', 'bitrate', 'seconds', 'minutes', 'fps'];

    /** Integer fields that name a position rather than measuring something. */
    private const array NOT_QUANTITIES = ['volume_plus_entry', 'stream_order', 'stream_kind_order'];

    private const array ZERO_TO_ONE = ['0', '1'];
    private const array ZERO_TO_TEN = ['0', '10'];
    private const array ZERO_TO_HUNDRED = ['0', '100'];

    /**
     * The known range of a field, by field name. Every source stores a field of one name on
     * one scale, because `JellyfinFamilyItemMapper` divides a critic rating by ten on the way in.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array RANGES = [
        'rating_imdb'        => self::ZERO_TO_TEN,
        'rating_tmdb'        => self::ZERO_TO_TEN,
        'rating_community'   => self::ZERO_TO_TEN,
        'rating_critic'      => self::ZERO_TO_TEN,
        'rating_audience'    => self::ZERO_TO_TEN,
        'rating_rt_critic'   => self::ZERO_TO_HUNDRED,
        'rating_rt_audience' => self::ZERO_TO_HUNDRED,
        'rating_metacritic'  => self::ZERO_TO_HUNDRED,
        'completion_percent' => self::ZERO_TO_HUNDRED,
        'match_score'        => self::ZERO_TO_ONE,
    ];

    private function __construct() {}

    /** The unit a column's numbers are measured in, which is its filter type, or null for any other column. */
    public static function unit(string $source, string $field): ?string
    {
        $type = Cast::toString(MediaTableMetadata::filterFields()[$source . '.' . $field]['type'] ?? '');

        return in_array($type, self::TYPES, true) && self::isQuantity($field) ? $type : null;
    }

    /** @return array{0: string, 1: string}|null The lowest and highest value the column can hold. */
    public static function knownRange(string $source, string $field): ?array
    {
        return self::unit($source, $field) === null ? null : (self::RANGES[$field] ?? null);
    }

    /**
     * What the style builder reads of a catalog field, or null for one that holds no number.
     *
     * @return array{unit: string, range: array{0: string, 1: string}|null}|null
     */
    public static function describe(string $field, string $type): ?array
    {
        return in_array($type, self::TYPES, true) && self::isQuantity($field)
            ? ['unit' => $type, 'range' => self::RANGES[$field] ?? null]
            : null;
    }

    private static function isQuantity(string $field): bool
    {
        return !str_ends_with($field, '_id') && !in_array($field, self::NOT_QUANTITIES, true);
    }
}
