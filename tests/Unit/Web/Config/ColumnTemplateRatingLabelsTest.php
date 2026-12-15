<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\HeaderLabelWidth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every rating column a shipped column template shows says in its header that it is a rating, or has
 * one of the short names that read as a rating by themselves, and its width holds that whole header.
 * People and Ratings headed its ratings IMDb and TMDB, which a person read as the title's IDs on those
 * sites, and the media server templates headed an age rating Rating, so those name themselves in full.
 * A rating column is one whose field name holds `rating`, such as `title.rating_imdb` and
 * `plex_title.content_rating`. The header's width is the label as `HeaderLabelWidth` reckons it in the
 * header's font, with the header's own chrome that
 * `tests/Fixtures/MediaGrid/header-label-widths.json` keeps.
 */
final class ColumnTemplateRatingLabelsTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    private const string HEADER_WIDTHS = __DIR__ . '/../../../Fixtures/MediaGrid/header-label-widths.json';

    /** The short names that no person reads as something other than a rating. */
    private const array SHORT_NAMES = ['RT Critics', 'RT Audience', 'Metacritic', 'Audience'];

    /** @return array<string, array{string, string, string}> The template, the column's label, and its width, by template and key. */
    public static function ratingColumns(): array
    {
        $cases = [];
        foreach (glob(self::DIR . '*.json') ?: [] as $file) {
            $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
            foreach (Cast::toList($template['config'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $key = Cast::toString($column['key'] ?? '');
                if (str_contains(substr($key, (int) strpos($key, '.')), 'rating')) {
                    $cases[basename($file) . ' ' . $key] = [basename($file), Cast::toString($column['label'] ?? ''), Cast::toString($column['width'] ?? 'auto')];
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
    public function testARatingColumnSaysItIsARating(string $template, string $label, string $width): void
    {
        self::assertTrue(in_array($label, self::SHORT_NAMES, true) || preg_match('/\bRating\b/', $label) === 1, $template . ' heads a rating column of ' . $width . ' "' . $label . '", which does not say it is a rating.');
    }

    #[DataProvider('ratingColumns')]
    public function testARatingColumnHoldsItsWholeHeader(string $template, string $label, string $width): void
    {
        // An Auto column fits its header itself.
        if ($width === 'auto') {
            $this->addToAssertionCount(1);

            return;
        }
        $fixture = Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::HEADER_WIDTHS), true, 512, JSON_THROW_ON_ERROR));
        $needs = HeaderLabelWidth::label($label) + Cast::toFloat($fixture['chrome'] ?? 0);

        self::assertGreaterThanOrEqual($needs, (float) $width, sprintf('%s: "%s" at %s cuts its header, which needs %d px.', $template, $label, $width, (int) ceil($needs)));
    }
}
