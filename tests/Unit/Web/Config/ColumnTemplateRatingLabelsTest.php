<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every rating column a shipped column template shows says in its header that it is a rating, or has
 * one of the short names that read as a rating by themselves. People and Ratings headed its ratings
 * IMDb and TMDB, which a person read as the title's IDs on those sites, and the media server templates
 * headed an age rating Rating, so those name themselves in full. A rating column is one whose field
 * name holds `rating`, such as `title.rating_imdb` and `plex_title.content_rating`. Each one is Auto,
 * as ShippedTemplatesSayWhatTheyShowTest holds, and the table draws no Auto column narrower than its
 * whole header.
 */
final class ColumnTemplateRatingLabelsTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    /** The short names that no person reads as something other than a rating. */
    private const array SHORT_NAMES = ['RT Critics', 'RT Audience', 'Metacritic', 'Audience'];

    /** @return array<string, array{string, string}> The template and the column's label, by template and key. */
    public static function ratingColumns(): array
    {
        $cases = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $file) {
            $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
            foreach (Cast::toList($template['config'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $key = Cast::toString($column['key'] ?? '');
                if (str_contains(substr($key, (int) strpos($key, '.')), 'rating')) {
                    $cases[basename($file) . ' ' . $key] = [basename($file), Cast::toString($column['label'] ?? '')];
                }
            }
        }

        return $cases;
    }

    public function testTheRatingColumnsAreThoseOfFourTemplates(): void
    {
        self::assertSame(
            ['emby-details.json', 'jellyfin-details.json', 'people-and-ratings.json', 'plex-details.json'],
            array_values(array_unique(array_column(self::ratingColumns(), 0))),
        );
    }

    #[DataProvider('ratingColumns')]
    public function testARatingColumnSaysItIsARating(string $template, string $label): void
    {
        self::assertTrue(in_array($label, self::SHORT_NAMES, true) || preg_match('/\bRating\b/', $label) === 1, $template . ' heads a rating column "' . $label . '", which does not say it is a rating.');
    }
}
