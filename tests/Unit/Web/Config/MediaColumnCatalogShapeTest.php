<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The catalog's cross-field invariants: the ones a single column's row cannot be wrong
 * about on its own, only in relation to another field of the same row.
 *
 * About 400 columns are assembled here from six private dispatches, covering display type,
 * default format, format options, width level, pixel width and auto cap. Every one of those
 * dispatches ends in a default that says nothing. A column that falls through gets the medium
 * width, the text format list and `auto`, which is a plausible-looking row. Nothing about it is
 * detectably wrong from the inside.
 *
 * What *is* detectable is disagreement between the fields, and that is what this file
 * asserts. Three shapes, each of which has a way to go wrong that a per-column golden
 * table would not notice:
 *
 *  - `default_format` must be one of `format_options`. The two come from different
 *    methods, and `defaultFormat()`'s own docblock says to keep them in sync. Which is
 *    the kind of instruction that stops being followed. A default that is not on the list
 *    renders as the display type's fallback while the builder's dropdown shows a
 *    different style selected.
 *  - `default_width` and `auto_max_width` must be the pixel values of `width_level`.
 *    The level is what the settings UI edits; the two pixel fields are what the table
 *    renders from. A level whose ladder entry is missing silently becomes `auto` /
 *    `600px`, which is a column that ignores the width the user set.
 *  - `format_options` must be the set its display type declares, so a numeric column
 *    never offers "Uppercase" and a text column never offers "Mbps".
 *
 * Deliberately NOT asserted: {@see MediaColumnReferenceCatalog}'s per-column
 * `defaultDisplayWidth()` table, ~124 arms naming one column's preferred width each.
 * Every arm is independently removable and none of them is checkable against anything.
 * the value IS the intent. So pinning them would be a 124-row transcription with no
 * invariant behind it, and a cosmetic default the user overrides anyway. It is an accepted
 * gap rather than papered over here.
 */
final class MediaColumnCatalogShapeTest extends TestCase
{
    /**
     * The width ladder, restated.
     *
     * Restating it is the point: `widthLevelToPixels()` is private and the whole question
     * is whether the catalog agrees with the ladder the settings UI documents in its own
     * labels ("90 px", "160 px", "300 px", "600 px"). Deriving it from the same method it
     * checks would assert nothing.
     *
     * Keyed by int, because PHP turns an all-digit array key into one whatever the source
     * writes. So `width_level` (a string, as the settings UI stores it) is cast on the
     * way in rather than pretending these keys are strings.
     *
     * @var array<int, string>
     */
    private const array WIDTH_PIXELS = [
        1 => '30px', 2 => '60px', 3 => '90px', 4 => '120px', 5 => '160px',
        6 => '220px', 7 => '300px', 8 => '380px', 9 => '460px', 10 => '600px',
    ];

    /**
     * The Auto growth cap per level. Always the next-but-one rung of the ladder above,
     * so an adaptive column can grow but not take the table over.
     *
     * @var array<int, string>
     */
    private const array AUTO_MAX_PIXELS = [
        1 => '90px', 2 => '120px', 3 => '220px', 4 => '300px', 5 => '380px',
        6 => '460px', 7 => '600px', 8 => '720px', 9 => '840px', 10 => '1080px',
    ];

    /**
     * Every column's `default_format` is one of the styles its own `format_options` offer.
     *
     * The failure this catches is not cosmetic: the format style is what
     * {@see \App\Web\Presenters\MediaRowPresenter::formatByDisplay()} dispatches on, and a
     * default that is not in the list is a style the presenter has no arm for. So the
     * cell renders through the silent default while the builder shows the user a style
     * that is selected and doing nothing.
     */
    public function testEveryColumnsDefaultFormatIsOneOfTheFormatsItOffers(): void
    {
        $offenders = [];

        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $options = is_array($column['format_options'] ?? null) ? $column['format_options'] : [];
            $default = Cast::toString($column['default_format'] ?? '');

            if (!array_key_exists($default, $options)) {
                $offenders[] = $key . ': default "' . $default . '" not in [' . implode(', ', array_keys($options)) . ']';
            }
        }

        self::assertSame([], $offenders);
    }

    /** Semantic numbers use formats that preserve their conventional notation. */
    public function testSemanticNumberDefaults(): void
    {
        $overrides = [];

        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $format = Cast::toString($column['default_format'] ?? '');
            if ($format !== 'auto') {
                $overrides[$key] = $format;
            }
        }

        foreach ($overrides as $key => $format) {
            $column = substr($key, strrpos($key, '.') + 1);
            if ($format === 'hms') {
                self::assertStringContainsString('duration', $key, $key . ' is not a duration column.');
                continue;
            }
            if ($format === 'decimal_1') {
                self::assertStringStartsWith('rating_', $column, $key . ' is not a rating column.');
                continue;
            }
            if ($format === 'decimal_2') {
                self::assertContains($column, ['match_score', 'download_score'], $key . ' is not a match score or a subtitle score.');
                continue;
            }

            self::assertSame('raw', $format, $key . ' has an unknown semantic-number format.');
            if (str_ends_with($column, '_id')) {
                continue;
            }
            self::assertContains($column, [
                'release_year', 'year', 'original_year',
                'width', 'height', 'sampled_width', 'sampled_height', 'stored_width', 'stored_height', 'quality_resolution', 'max_height',
                'frame_rate_num', 'frame_rate_den',
            ], $key . ' is not a year, a pixel dimension, a frame rate term or an id.');
        }

        self::assertContains('general.duration', array_keys($overrides));
        self::assertSame('raw', $overrides['title.release_year'] ?? null);
        self::assertSame('raw', $overrides['mediamanager_title.year'] ?? null);
        self::assertSame('raw', $overrides['music.original_year'] ?? null);
        self::assertSame('raw', $overrides['video.width'] ?? null);
        self::assertSame('raw', $overrides['video.height'] ?? null);
        self::assertSame('raw', $overrides['mediamanager_file.quality_resolution'] ?? null);
        self::assertSame('raw', $overrides['mediamanager_entry.remote_id'] ?? null);
        self::assertSame('raw', $overrides['mediamanager_file.remote_file_id'] ?? null);
        self::assertSame('raw', $overrides['title.tvdb_id'] ?? null);
        self::assertSame('raw', $overrides['themoviedb_title.tmdb_id'] ?? null);
        self::assertSame('raw', $overrides['calc_video.max_height'] ?? null);
        self::assertSame('raw', $overrides['video.frame_rate_den'] ?? null);
        self::assertArrayNotHasKey('mediamanager_file.custom_format_score', $overrides);
    }

    /**
     * A decimal rating column shows one decimal on Auto, and no other decimal column does.
     *
     * An integer rating keeps the integer default, a provider's match score, which runs from 0
     * to 1, and Bazarr's score of a subtitle, a percentage such as 91.67 that New Subtitles shows
     * with two decimals, show two decimals, and a rotation or a calculated percentage keeps three
     * decimals.
     */
    public function testDecimalRatingsDefaultToOneDecimal(): void
    {
        $decimals = [];
        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $display = is_array($column['display'] ?? null) ? $column['display'] : [];
            if (Cast::toString($display['type'] ?? '') === 'decimal') {
                $decimals[$key] = Cast::toString($column['default_format'] ?? '');
            }
        }

        $ratings = array_filter($decimals, static fn(string $key): bool => str_contains($key, '.rating_'), ARRAY_FILTER_USE_KEY);
        $scores = array_filter($decimals, static fn(string $key): bool => str_ends_with($key, '.match_score') || $key === 'calc_text.download_score', ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($decimals, $ratings, $scores);

        self::assertContains('title.rating_imdb', array_keys($ratings));
        self::assertContains('plex_title.rating_audience', array_keys($ratings));
        self::assertSame(array_fill_keys(array_keys($ratings), 'decimal_1'), $ratings);
        self::assertSame(['thetvdb_title.match_score' => 'decimal_2', 'themoviedb_title.match_score' => 'decimal_2', 'calc_text.download_score' => 'decimal_2'], $scores);
        self::assertContains('video.rotation', array_keys($others));
        self::assertSame(array_fill_keys(array_keys($others), 'auto'), $others);
        self::assertSame('auto', Cast::toString(MediaColumnReferenceCatalog::columns()['title.rating_rt_critic']['default_format'] ?? ''));
    }

    /**
     * The pixel width and the Auto cap are the ladder's values for the column's level.
     *
     * Both directions are checked in one pass because they come from two maps keyed by the
     * same level, and a level missing from either one falls silently to `auto` / `600px`.
     */
    public function testEveryColumnsPixelWidthsAreItsLevelsRungOfTheLadder(): void
    {
        $badWidth = [];
        $badCap = [];

        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $level = (int) Cast::toString($column['width_level'] ?? '');

            if ((self::WIDTH_PIXELS[$level] ?? 'auto') !== ($column['default_width'] ?? null)) {
                $badWidth[] = $key . ' (level ' . $level . ')';
            }
            if ((self::AUTO_MAX_PIXELS[$level] ?? '600px') !== ($column['auto_max_width'] ?? null)) {
                $badCap[] = $key . ' (level ' . $level . ')';
            }
        }

        self::assertSame([], $badWidth, 'default_width must be the ladder value for width_level.');
        self::assertSame([], $badCap, 'auto_max_width must be the cap for width_level.');
    }

    /**
     * Every rung of the ladder is actually used by some column.
     *
     * Without this, the test above is satisfied by a catalog that only ever emits level 5
     * And nine of the eleven arms in each map would be unexercised while the assertions
     * above still passed.
     */
    public function testEveryRungOfTheLadderIsInUse(): void
    {
        $levels = [];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $levels[(int) Cast::toString($column['width_level'] ?? '')] = true;
        }

        self::assertSame(
            array_keys(self::WIDTH_PIXELS),
            array_values(array_filter(array_keys(self::WIDTH_PIXELS), static fn(int $l): bool => isset($levels[$l]))),
            'A ladder rung no column uses is a rung nothing tests.',
        );
    }

    /**
     * Columns of one display type all offer the same format styles, and the sets are the
     * ones the presenter has arms for.
     *
     * The provider names the type and its styles rather than deriving them, so removing a
     * type's arm from `formatOptionsByDisplayType()`. Which silently hands that type the
     * *text* modifier list. Fails here instead of showing "Titlecase" under a byte count.
     *
     * @param list<string> $expected
     */
    #[DataProvider('formatOptionSetProvider')]
    public function testEachDisplayTypeOffersItsOwnFormatStyles(string $displayType, array $expected): void
    {
        // Asked of the dispatch itself, not only of the assembled catalog. columns() is
        // memoized in a static for the life of the process, so its body runs once. Which
        // means line coverage for these arms is attributed to whichever test happened to
        // reach it first, and every later test of the same data is invisible to a
        // covering-test selection. Calling the private method re-executes it here.
        self::assertSame(
            $expected,
            array_keys(self::formatOptionsFor($displayType)),
            $displayType . ' must offer exactly its own styles.',
        );

        // …and the assembled catalog must actually carry them, so the dispatch above is
        // the one the column rows are built from rather than a second opinion.
        $seen = [];
        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $display = is_array($column['display'] ?? null) ? $column['display'] : [];
            if (Cast::toString($display['type'] ?? 'text') !== $displayType) {
                continue;
            }

            $options = is_array($column['format_options'] ?? null) ? $column['format_options'] : [];
            $seen[$key] = array_keys($options);
        }

        self::assertNotSame([], $seen, 'No column declares ' . $displayType . ' — the case is stale.');
        self::assertSame(array_fill_keys(array_keys($seen), $expected), $seen);
    }

    /**
     * `minutes` and `hours` are offered by the dispatch but declared by no column today.
     *
     * They are the third and fourth members of the duration family and the presenter has
     * arms for both, but every duration in the schema declares the `seconds` filter type,
     * which {@see MediaColumnReferenceCatalog} displays. So nothing reaches them through
     * `columns()`. Asserted here rather than deleted: the family is coherent, and a column
     * that stores minutes (a Servarr runtime, say) would land on them the day it is added.
     * The point of stating it is that "no column declares this" is a fact about the data,
     * not evidence the branch is wrong.
     */
    public function testTheDurationFamilyOffersMinutesAndHoursEvenThoughNoColumnDeclaresThem(): void
    {
        self::assertSame(
            ['auto', 'minutes', 'seconds', 'hours', 'hms', 'ms'],
            array_keys(self::formatOptionsFor('minutes')),
        );
        self::assertSame(
            ['auto', 'hours', 'minutes', 'seconds', 'hms'],
            array_keys(self::formatOptionsFor('hours')),
        );

        $declared = [];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $display = is_array($column['display'] ?? null) ? $column['display'] : [];
            $declared[Cast::toString($display['type'] ?? 'text')] = true;
        }

        self::assertArrayNotHasKey('minutes', $declared);
        self::assertArrayNotHasKey('hours', $declared);
    }

    /**
     * The styles the builder offers for one display type, from the dispatch itself.
     *
     * @return array<string, string>
     */
    private static function formatOptionsFor(string $displayType): array
    {
        $method = new \ReflectionMethod(MediaColumnReferenceCatalog::class, 'formatOptionsByDisplayType');

        /** @var array<string, string> $options */
        $options = $method->invoke(null, $displayType);

        return $options;
    }

    /**
     * The pixel ladder and the Auto cap, asked of the two dispatches directly.
     *
     * Same reason as the format styles above: both maps are only ever reached through the
     * memoized `columns()`, so a test that reads the assembled rows executes neither. Each
     * rung is asked for by name here, which is what makes a deleted arm fail.
     */
    public function testTheWidthLadderAndItsAutoCapAnswerEveryRung(): void
    {
        $pixels = new \ReflectionMethod(MediaColumnReferenceCatalog::class, 'widthLevelToPixels');
        $caps = new \ReflectionMethod(MediaColumnReferenceCatalog::class, 'widthLevelToAutoMaximumPixels');

        foreach (self::WIDTH_PIXELS as $level => $expected) {
            self::assertSame($expected, $pixels->invoke(null, (string) $level), 'level ' . $level . ' width');
        }
        foreach (self::AUTO_MAX_PIXELS as $level => $expected) {
            self::assertSame($expected, $caps->invoke(null, (string) $level), 'level ' . $level . ' cap');
        }

        // Off the ladder entirely: a stored level from a future (or corrupted) config gets
        // the CSS keyword rather than a pixel value it would be wrong about, and a cap
        // wide enough not to clip.
        self::assertSame('auto', $pixels->invoke(null, '11'));
        self::assertSame('auto', $pixels->invoke(null, ''));
        self::assertSame('600px', $caps->invoke(null, '11'));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function formatOptionSetProvider(): array
    {
        return [
            'bytes'             => ['bytes', ['auto', 'bytes', 'kb', 'mb', 'gb', 'tb']],
            'seconds'           => ['seconds', ['auto', 'seconds', 'minutes', 'hours', 'hms', 'ms']],
            'unix_timestamp'    => ['unix_timestamp', ['auto', 'relative', 'date', 'datetime', 'time_only',
                'friendly_long', 'friendly_short', 'us_date',
                'us_datetime', 'iso8601', 'rfc2822', 'epoch']],
            'boolean'           => ['boolean', ['auto', 'yes_no', 'true_false', 'one_zero']],
            'fps'               => ['fps', ['auto', 'fps', 'fps_2', 'fps_rounded']],
            'ratio'             => ['ratio', ['auto', 'proportional', 'decimal_3', 'decimal_2']],
            'integer'           => ['integer', ['auto', 'thousands', 'compact', 'raw']],
            'bitrate'           => ['bitrate', ['auto', 'auto_scale', 'bps', 'kbps', 'mbps']],
            'decimal'           => ['decimal', ['auto', 'decimal_3', 'decimal_2', 'decimal_1']],
            'volume_plus_entry' => ['volume_plus_entry', ['auto', 'standard', 'dotted', 'dash',
                'x_padded', 'x_plain', 'numeric']],
            'resolution'        => ['resolution', ['auto', 'dimensions', 'label_dimensions',
                'uppercase', 'lowercase']],
            'title_tags'        => ['title_tags', ['auto', 'pipe', 'first', 'count']],
            // Paths and filenames offer truncation only. The text modifiers would produce
            // a path nobody can act on.
            'filename'          => ['filename', ['auto', 'mid_sm', 'mid_md', 'mid_lg', 'path_sm', 'path_lg']],
            'text'              => ['text', ['auto', 'uppercase', 'lowercase', 'titlecase', 'alphanumeric',
                'initials', 'first_word', 'last_word', 'mid_sm', 'mid_md',
                'mid_lg', 'path_sm', 'path_lg']],
        ];
    }

    /**
     * A video matches a resolution tier when either dimension reaches it.
     *
     * The dual-dimension rule is the whole point of the tier table, and it exists for two
     * real shapes that a height-only rule gets wrong in opposite directions: a cropped
     * widescreen rip (1920×804. Full HD width, sub-720p height) and 4:3 HD (1440×1080.
     * sub-1080p width, full HD height). Both are 1080p.
     */
    #[DataProvider('resolutionLabelProvider')]
    public function testAVideoMatchesATierOnEitherDimension(int $width, int $height, string $label): void
    {
        self::assertSame($label, MediaColumnReferenceCatalog::resolveResolutionLabel($width, $height));
    }

    /** @return array<string, array{0: int, 1: int, 2: string}> */
    public static function resolutionLabelProvider(): array
    {
        return [
            // One exact hit per tier, so no tier's row can be deleted unnoticed.
            '8K'    => [7680, 4320, '8K'],
            '5K'    => [5120, 2880, '5K'],
            '4K'    => [3840, 2160, '4K'],
            '1440p' => [2560, 1440, '1440p'],
            '1080p' => [1920, 1080, '1080p'],
            '900p'  => [1600, 900, '900p'],
            '720p'  => [1280, 720, '720p'],
            '576p'  => [1024, 576, '576p'],
            '480p'  => [854, 480, '480p'],
            '360p'  => [640, 360, '360p'],
            '240p'  => [426, 240, '240p'],
            '144p'  => [256, 144, '144p'],
            // The two shapes the dual-dimension rule exists for.
            'cropped widescreen matches on width' => [1920, 804, '1080p'],
            '4:3 HD matches on height'            => [1440, 1080, '1080p'],
            // Between two rungs, neither dimension reaches the next tier's threshold
            // (900p wants width 1600 or height 900), so the frame stays where it is.
            // extra height alone does not promote it.
            'between rungs stays on the lower'    => [1280, 800, '720p'],
            // …and one dimension reaching the next threshold is enough to promote it.
            'height alone promotes'               => [1280, 900, '900p'],
            // Below every named tier.
            'below every tier is SD'              => [200, 100, 'SD'],
            'zero is SD'                          => [0, 0, 'SD'],
        ];
    }

    /**
     * The filter band for a label is `[that tier, the tier above)` on both dimensions.
     *
     * The band is what a resolution *filter* compiles to, so an off-by-one tier here means
     * a filter that returns the neighboring resolution's files. Which reads as a
     * plausible result set, not as an error.
     */
    public function testAResolutionBandRunsFromItsOwnTierUpToTheNextOne(): void
    {
        self::assertSame(
            ['min_width' => 1920, 'max_width' => 2560, 'min_height' => 1080, 'max_height' => 1440],
            MediaColumnReferenceCatalog::resolutionRange('1080p'),
        );
        self::assertSame(
            ['min_width' => 1280, 'max_width' => 1600, 'min_height' => 720, 'max_height' => 900],
            MediaColumnReferenceCatalog::resolutionRange('720p'),
        );
    }

    /** The top tier is open-ended: nothing is above 8K, so it has no upper bound. */
    public function testTheTopTierHasNoUpperBound(): void
    {
        self::assertSame(
            ['min_width' => 7680, 'max_width' => null, 'min_height' => 4320, 'max_height' => null],
            MediaColumnReferenceCatalog::resolutionRange('8K'),
        );
    }

    /**
     * SD is the catch-all below the lowest named tier. On both dimensions, which is
     * the mirror of the "either dimension" matching rule above.
     */
    public function testSdIsEverythingBelowTheLowestNamedTier(): void
    {
        self::assertSame(
            ['min_width' => 0, 'max_width' => 256, 'min_height' => 0, 'max_height' => 144],
            MediaColumnReferenceCatalog::resolutionRange('SD'),
        );
    }

    /** An unrecognized label is null, not an accidental band. */
    public function testAnUnknownResolutionLabelHasNoBand(): void
    {
        self::assertNull(MediaColumnReferenceCatalog::resolutionRange('2160p'));
        self::assertNull(MediaColumnReferenceCatalog::resolutionRange(''));
    }

    /**
     * Every label the classifier can return has a band, and every band's label classifies
     * back to itself at its own minimum.
     *
     * This is the round trip that makes the two halves one feature: the column shows a
     * label, the user clicks it, and the filter has to select the files that produced it.
     */
    public function testEveryLabelTheClassifierProducesRoundTripsThroughItsBand(): void
    {
        foreach (MediaColumnReferenceCatalog::RESOLUTION_LABELS as $label) {
            $band = MediaColumnReferenceCatalog::resolutionRange($label);
            self::assertIsArray($band, $label . ' must have a filter band.');

            if ($label === 'SD') {
                continue;
            }

            self::assertSame(
                $label,
                MediaColumnReferenceCatalog::resolveResolutionLabel($band['min_width'], $band['min_height']),
                $label . ' must classify back to itself at the bottom of its own band.',
            );
        }
    }
}
