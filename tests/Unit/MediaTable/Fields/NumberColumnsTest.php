<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\NumberColumns;
use PHPUnit\Framework\TestCase;

/** The number columns of the catalog and the ranges they are known to have. */
final class NumberColumnsTest extends TestCase
{
    /** A rating added later needs a range, so its stars and its scale fill themselves in. */
    public function testEveryRatingHasAKnownRange(): void
    {
        $missing = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', (string) $key, 2);
            if (str_starts_with($field, 'rating_') && NumberColumns::knownRange($source, $field) === null) {
                $missing[] = $key;
            }
        }

        self::assertSame([], $missing);
    }

    public function testARangeFollowsTheScaleTheFieldIsStoredOn(): void
    {
        self::assertSame(['0', '10'], NumberColumns::knownRange('title', 'rating_imdb'));
        self::assertSame(['0', '10'], NumberColumns::knownRange('jellyfin_title', 'rating_critic'));
        self::assertSame(['0', '100'], NumberColumns::knownRange('title', 'rating_metacritic'));
        self::assertSame(['0', '100'], NumberColumns::knownRange('calc_volume', 'completion_percent'));
        self::assertNull(NumberColumns::knownRange('file', 'file_size'));
        self::assertNull(NumberColumns::knownRange('calc_title', 'file_size_deviation_pct'));
    }

    public function testAQuantityHasAUnitAndAnythingElseHasNone(): void
    {
        self::assertSame('bytes', NumberColumns::unit('file', 'file_size'));
        self::assertSame('seconds', NumberColumns::unit('general', 'duration'));
        self::assertSame('bitrate', NumberColumns::unit('audio', 'bit_rate'));
        foreach (['title.tmdb_id', 'mediamanager_file.remote_file_id', 'entry.volume_plus_entry', 'video.stream_order', 'file.filename', 'file.created_at', 'audio.default', 'nope.nope'] as $key) {
            [$source, $field] = explode('.', $key, 2);
            self::assertNull(NumberColumns::unit($source, $field), $key);
        }
    }

    /** The style builder reads the unit and the range from the condition catalog. */
    public function testTheBuilderCatalogDescribesANumberField(): void
    {
        $described = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            foreach (is_array($group['fields'] ?? null) ? $group['fields'] : [] as $field) {
                if (is_array($field) && in_array($field['key'] ?? null, ['title.rating_imdb', 'file.file_size', 'file.filename'], true)) {
                    $described[(string) $field['key']] = $field['number'] ?? null;
                }
            }
        }

        self::assertSame([
            'file.filename' => null,
            'file.file_size' => ['unit' => 'bytes', 'range' => null],
            'title.rating_imdb' => ['unit' => 'decimal', 'range' => ['0', '10']],
        ], array_merge(['file.filename' => 'unread', 'file.file_size' => 'unread', 'title.rating_imdb' => 'unread'], $described));
    }
}
