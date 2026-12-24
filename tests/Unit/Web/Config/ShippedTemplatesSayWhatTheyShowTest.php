<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\Core\Utils\TitleCase;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Holds every template that comes with Tabularr to the columns and fields it names, and every
 * column template's labels to what their columns show.
 *
 * A template that names a column or a field this version does not have, or one the builders hide,
 * loses that part when a person adds it, with no error. A label that names one thing over a column
 * that shows another misleads every person who reads the table: Movie Browser and TV Episode Browser
 * once labeled the Width column Resolution, so a 4K film cropped to 3840 by 1600 read as a
 * resolution of 3840. So a label may not be another column's name in its group, unless its own
 * column is a form of that one, as Language Normalized is of Language, and a label that names a
 * resolution, a width, a height, a size, a duration, a language, a codec, a bitrate, or channels
 * belongs to a column whose name or field says the same. A header the template's own width cuts to an
 * ellipsis hides what the column is, so every header fits the width its template gives the column. A
 * column with a fixed width never grows, so only a column that Auto would make very wide has one.
 */
#[ReadsFolders('web/assets/templates')]
final class ShippedTemplatesSayWhatTheyShowTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/';

    /**
     * The words a label may name a thing by, each with the words of which one must be in the name or
     * the field of its column. A word is matched whole and without case, and a plural counts.
     */
    private const array THING_WORDS = [
        'resolution' => ['resolution'],
        'width' => ['width'],
        'height' => ['height', 'resolution'],
        'size' => ['size'],
        'duration' => ['duration'],
        'language' => ['language'],
        'codec' => ['codec', 'format'],
        'bitrate' => ['bit_rate', 'bit rate'],
        'channel' => ['channel'],
    ];

    /**
     * The media server columns a server never fills: neither Jellyfin nor Emby says whether a file can
     * be read, and Emby leaves out whether a file exists and whether it has preview thumbnails, as
     * MEDIA_SERVERS.md says.
     */
    private const array NEVER_FILLED = ['jellyfin_file.file_accessible', 'emby_file.file_accessible', 'emby_file.file_exists', 'emby_file.has_preview_thumbnails'];

    /**
     * The yes or no fields whose answer is neither good nor bad: whether TheTVDB files an episode as a
     * movie, whether TMDB files a title as a video, whether a show is in production, whether a provider
     * was read with the person's own key, whether a track is explicit, whether a title has a trailer,
     * and whether a release is a proper or a repack, because a release that is neither is no fault.
     */
    private const array NO_GOOD_ANSWER = [
        'thetvdb_entry.is_movie', 'themoviedb_title.video', 'themoviedb_title.in_production', 'thetvdb_title.own_key',
        'themoviedb_title.own_key', 'mediamanager_entry.explicit', 'plex_title.has_trailer', 'jellyfin_title.has_trailer',
        'emby_title.has_trailer', 'release.proper', 'release.repack',
    ];

    /** The widest header in pixels, its padding included, that may stand over values of any width. */
    private const int WIDE_HEADER = 100;

    /** How many times as wide as its column's usual values a header wider than {@see WIDE_HEADER} may be. */
    private const int HEADER_TO_VALUES = 2;

    /**
     * The width in pixels that a column's usual values need, its padding included, by the column's
     * display type, as the Media Table measured them on a library of more than 500,000 files.
     */
    private const array VALUE_WIDTHS = [
        'boolean' => 43, 'integer' => 37, 'decimal' => 74, 'seconds' => 79, 'bitrate' => 93, 'bytes' => 108, 'volume_plus_entry' => 70,
    ];

    /**
     * The width of the usual values of the integer columns that show more than a count: a year, a
     * rating drawn as five stars, and a sample rate.
     */
    private const array INTEGER_VALUE_WIDTHS = [
        'year' => 54, 'release_year' => 54, 'original_year' => 54, 'sampling_rate' => 66,
        'rating_rt_critic' => 100, 'rating_rt_audience' => 100, 'rating_metacritic' => 100,
    ];

    /** The headers past the limit that are as short as their columns can be named. */
    private const array WIDE_HEADERS_KEPT = [
        'A:Languages', 'S:Languages', 'Title Folders', 'Ep. Monitored', 'Plex Thumbs', 'Jellyfin Thumbs',
        'Below Cutoff', 'Genre Count', 'Plex Accessible', 'Season Missing',
    ];

    /**
     * The columns that may have a fixed width, by the reason Auto would make each one very wide. A name
     * with a source is that column alone, and a name without one is the field of every source.
     */
    private const array FIXED_WIDTHS = [
        'A file can have many tracks, and the title of each one can be a sentence.' => ['audio.title', 'video.title', 'text.title'],
        'An encoder writes hundreds of characters of settings.' => ['video.encoded_library_settings'],
        'A title can have dozens of people.' => ['people.actor', 'people.director', 'people.producer', 'people.writer'],
        'A title or a file can have any number of these names.' => ['genres', 'genre', 'collections', 'collection', 'labels', 'tags', 'title_tags', 'custom_formats'],
        'It names every value Tabularr does not send, which can be many.' => ['not_sent'],
        'It is a sentence or a paragraph.' => ['title.summary', 'title.tagline', 'general.title'],
        'Each audio track adds its own, such as "Dolby Digital Plus with Dolby Atmos", which is whole at 260 pixels.' => ['audio.format_commercial_if_any'],
        'A title can list dozens of languages, and the header alone takes 199 pixels.' => ['themoviedb_title.spoken_languages'],
        'A folder has a name as long as a file name, and a root folder can be a long path.' => ['file.folder_name', 'file.root_dir'],
    ];

    /** The width or height a 4K filter compared once, which VideoResolution now names. */
    private const array TIER_SIDES = ['3840', '2160', '1920', '1080', '1280', '720', '7680', '4320'];

    /** The left and right padding of a header cell, `--space-5` on each side in table.css. */
    private const int HEADER_PADDING = 20;

    /** The width a character that is not in {@see CHARACTER_WIDTHS} is taken to have, the widest letter's. */
    private const float WIDEST_CHARACTER = 13.44;

    /** The width in pixels of each printable ASCII character in 600 weight IBM Plex Sans at 14 pixels, as the browser measures it. */
    private const array CHARACTER_WIDTHS = [
        ' ' => 3.3, '!' => 4.33, '"' => 6.59, '#' => 9.18, '$' => 8.4, '%' => 13.44, '&' => 9.98, "'" => 3.64,
        '(' => 4.72, ')' => 4.72, '*' => 7.78, '+' => 8.4, ',' => 4.19, '-' => 5.63, '.' => 4.19, '/' => 6.12,
        '0' => 8.4, '1' => 8.4, '2' => 8.4, '3' => 8.4, '4' => 8.4, '5' => 8.4, '6' => 8.4, '7' => 8.4, '8' => 8.4,
        '9' => 8.4, ':' => 4.47, ';' => 4.47, '<' => 8.4, '=' => 8.4, '>' => 8.4, '?' => 6.9, '@' => 12.59,
        'A' => 9.41, 'B' => 9.28, 'C' => 8.99, 'D' => 9.65, 'E' => 8.4, 'F' => 8.08, 'G' => 9.97, 'H' => 10.07,
        'I' => 5.92, 'J' => 7.63, 'K' => 9.49, 'L' => 7.29, 'M' => 11.44, 'N' => 10.07, 'O' => 9.97, 'P' => 8.97,
        'Q' => 9.97, 'R' => 9.3, 'S' => 8.55, 'T' => 8.12, 'U' => 9.65, 'V' => 8.93, 'W' => 13.29, 'X' => 9.17,
        'Y' => 8.85, 'Z' => 8.39, '[' => 4.61, '\\' => 6.12, ']' => 4.61, '^' => 8.4, '_' => 7.83, '`' => 8.4,
        'a' => 7.83, 'b' => 8.4, 'c' => 7.18, 'd' => 8.4, 'e' => 7.81, 'f' => 4.9, 'g' => 7.63, 'h' => 8.23,
        'i' => 3.85, 'j' => 3.85, 'k' => 7.87, 'l' => 4.12, 'm' => 12.43, 'n' => 8.23, 'o' => 7.88, 'p' => 8.4,
        'q' => 8.4, 'r' => 5.5, 's' => 6.99, 't' => 5.24, 'u' => 8.23, 'v' => 7.34, 'w' => 11.47, 'x' => 7.62,
        'y' => 7.34, 'z' => 7.03, '{' => 5.08, '|' => 5.26, '}' => 5.08, '~' => 8.4,
    ];

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function columnTemplates(): array
    {
        return self::templates('column');
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function ruleTemplates(): array
    {
        return array_merge(self::templates('filter'), self::templates('style'));
    }

    /** @param array<string, mixed> $template */
    #[DataProvider('columnTemplates')]
    public function testEveryColumnIsOneTheColumnsMenuOffersAndIsListedOnce(string $file, array $template): void
    {
        $offered = self::offeredColumns();
        $seen = [];
        foreach (self::columns($template) as $column) {
            $key = Cast::toString($column['key'] ?? '');
            self::assertArrayHasKey($key, $offered, $file . ': ' . $key . ' is no column the Columns menu offers, so a person who adds the template loses it.');
            self::assertArrayNotHasKey($key, $seen, $file . ': ' . $key . ' is listed twice.');
            $seen[$key] = true;
        }
    }

    /**
     * A label that is the name of another column of the same group, such as Resolution over Width,
     * names the other column.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testNoLabelIsTheNameOfAnotherColumnOfItsGroup(string $file, array $template): void
    {
        $catalog = MediaColumnReferenceCatalog::columns();
        self::assertNotSame([], self::columns($template), $file . ': has no columns.');
        foreach (self::columns($template) as $column) {
            $key = Cast::toString($column['key'] ?? '');
            $label = Cast::toString($column['label'] ?? '');
            $own = $catalog[$key] ?? null;
            if ($own === null) {
                continue;
            }
            foreach ($catalog as $otherKey => $other) {
                if ($otherKey === $key || $other['group'] !== $own['group'] || strcasecmp(Cast::toString($other['label']), $label) !== 0) {
                    continue;
                }
                self::assertStringStartsWith(
                    Cast::toString($other['field']) . '_',
                    Cast::toString($own['field']),
                    $file . ': the label ' . $label . ' over ' . $key . ' is the name of ' . $otherKey . ', which shows something else.',
                );
            }
        }
    }

    /** @param array<string, mixed> $template */
    #[DataProvider('columnTemplates')]
    public function testALabelThatNamesAThingIsOverAColumnThatShowsIt(string $file, array $template): void
    {
        $catalog = MediaColumnReferenceCatalog::columns();
        self::assertNotSame([], self::columns($template), $file . ': has no columns.');
        foreach (self::columns($template) as $column) {
            $key = Cast::toString($column['key'] ?? '');
            $label = Cast::toString($column['label'] ?? '');
            $shows = strtolower(Cast::toString($catalog[$key]['label'] ?? '') . ' ' . Cast::toString($catalog[$key]['field'] ?? ''));
            foreach (self::THING_WORDS as $word => $accepted) {
                if (preg_match('/\b' . $word . 's?\b/i', $label) !== 1) {
                    continue;
                }
                $found = array_filter($accepted, static fn(string $part): bool => str_contains($shows, $part));
                self::assertNotSame([], $found, $file . ': the label ' . $label . ' names a ' . $word . ', and ' . $key . ' shows ' . Cast::toString($catalog[$key]['label'] ?? $key) . '.');
            }
        }
    }

    /**
     * A column header is in title case, as CODING_STANDARDS "Prose — text the user reads" asks, and
     * the table shows a label as the template writes it.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testEveryLabelIsInTitleCase(string $file, array $template): void
    {
        foreach (self::columns($template) as $column) {
            $label = Cast::toString($column['label'] ?? '');
            self::assertSame(TitleCase::apply($label), $label, $file . ': a column header is in title case.');
            self::assertStringNotContainsString('TheTVDB', $label, $file . ': a column header says TVDB, as ReaderNamesTest asks of every text.');
        }
    }

    /**
     * A column as wide as its template makes it shows its whole header, because the table cuts a
     * header that does not fit to an ellipsis. A header's width is the sum of its characters' widths
     * in the header face, 600 weight IBM Plex Sans at 14 pixels, which comes to at most two pixels more
     * than the browser measures, and the cell's padding of 10 pixels on each side comes on top.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testEveryLabelFitsTheWidthItsTemplateGivesIt(string $file, array $template): void
    {
        self::assertNotSame([], self::columns($template), $file . ': has no columns.');
        foreach (self::columns($template) as $column) {
            $label = Cast::toString($column['label'] ?? '');
            if (preg_match('/^(\d+)px$/', Cast::toString($column['width'] ?? ''), $match) !== 1) {
                continue;
            }
            $needed = (int) ceil(self::headerWidth($label)) + self::HEADER_PADDING;
            self::assertLessThanOrEqual(
                (int) $match[1],
                $needed,
                $file . ': the header ' . $label . ' needs ' . $needed . 'px, so its column of ' . $match[1] . ' cuts it off.',
            );
        }
    }

    /**
     * A fixed width only limits a column that Auto would make very wide, such as the titles of a file's
     * tracks. Auto sets every other column, because a fixed column never grows, so a file with several
     * tracks, or a value longer than the usual ones, is cut in it.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testOnlyAColumnAutoWouldMakeVeryWideHasAFixedWidth(string $file, array $template): void
    {
        self::assertNotSame([], self::columns($template), $file . ': has no columns.');
        foreach (self::columns($template) as $column) {
            $width = Cast::toString($column['width'] ?? '');
            if ($width === 'auto') {
                continue;
            }
            $key = Cast::toString($column['key'] ?? '');
            self::assertMatchesRegularExpression('/^\d+px$/', $width, $file . ': ' . $key . ' is Auto or has a width in pixels.');
            self::assertNotNull(self::fixedWidthName($key), $file . ': ' . $key . ' has a fixed width of ' . $width . ', and a column is fixed only where Auto would make it very wide, so set it to auto. FIXED_WIDTHS names the columns that may be fixed.');
        }
    }

    /** Every name that may have a fixed width has one in a template, so the list holds no leftover. */
    public function testEveryColumnThatMayHaveAFixedWidthHasOneInATemplate(): void
    {
        $used = [];
        foreach (self::columnTemplates() as [, $template]) {
            foreach (self::columns($template) as $column) {
                if (($column['width'] ?? '') !== 'auto') {
                    $used[] = self::fixedWidthName(Cast::toString($column['key'] ?? ''));
                }
            }
        }
        self::assertEqualsCanonicalizing(array_merge(...array_values(self::FIXED_WIDTHS)), array_values(array_unique($used)));
    }

    /**
     * A template that shows a column of one media server shows the same column of every other media
     * server beside it, because a library served by Jellyfin or Emby has the same questions as one
     * served by Plex. A template named for one server is about that server alone, and a column a server
     * never fills, which {@see NEVER_FILLED} names, would stay empty, so it is left out.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testAMediaServerColumnStandsBesideTheSameColumnOfEveryMediaServer(string $file, array $template): void
    {
        $name = Cast::toString($template['name'] ?? '');
        $keys = array_map(static fn(array $column): string => Cast::toString($column['key'] ?? ''), self::columns($template));
        foreach (MediaServerService::cases() as $service) {
            if (str_contains($name, $service->label())) {
                $this->expectNotToPerformAssertions();

                return;
            }
        }
        foreach ($keys as $key) {
            if (preg_match('/^([a-z]+)_([a-z]+)\.(.+)$/', $key, $match) !== 1 || !in_array($match[2], MediaServerColumnGroups::grains(), true)
                || MediaServerService::tryFrom($match[1]) === null || !in_array($match[3], MediaServerColumnGroups::columnsFor($match[2]), true)) {
                continue;
            }
            foreach (MediaServerService::cases() as $service) {
                $sibling = MediaServerColumnGroups::groupKey($service, $match[2]) . '.' . $match[3];
                if (!in_array($sibling, self::NEVER_FILLED, true)) {
                    self::assertContains($sibling, $keys, $file . ': ' . $key . ' stands without ' . $sibling . ', so a library ' . $service->label() . ' serves is left out.');
                }
            }
        }
        self::assertNotSame([], $keys, $file . ': has no columns.');
    }

    /**
     * A filter that compares a date with a time a number of days before now is named for that number of
     * days, such as Added in the Last 30 Days, because a name such as This Month reads as the calendar
     * month, which the rule does not find.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('ruleTemplates')]
    public function testAFilterOfTheLastDaysIsNamedForItsDays(string $file, array $template): void
    {
        $name = Cast::toString($template['name'] ?? '');
        self::assertDoesNotMatchRegularExpression('/\bThis (Month|Week|Year)\b/', $name, $file . ': a name says how far back the filter reaches.');
        foreach (Cast::toList(Cast::toStringKeyedArray($template['config'] ?? [])['rules'] ?? []) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            foreach (Cast::toList($rule['values'] ?? []) as $value) {
                if (preg_match('/^(\d+) days ago$/', Cast::toString($value), $match) === 1 && in_array($rule['operator'] ?? '', ['gt', 'gte'], true)) {
                    self::assertStringContainsString('in the Last ' . $match[1] . ' Days', $name, $file . ': the filter finds the last ' . $match[1] . ' days.');
                }
            }
        }
    }

    /**
     * A yes or no field with no good or bad answer, such as whether a title is in production or has a
     * trailer, takes a mark of neither the good green nor the problem red, because a color says that a
     * person has something to fix.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('ruleTemplates')]
    public function testAYesOrNoFieldWithNoGoodAnswerTakesNoGoodOrBadColor(string $file, array $template): void
    {
        $this->addToAssertionCount(1);
        foreach (Cast::toList(Cast::toStringKeyedArray($template['config'] ?? [])['styles'] ?? []) as $style) {
            $style = Cast::toStringKeyedArray($style);
            $decoration = Cast::toStringKeyedArray($style['decoration'] ?? []);
            foreach (Cast::toList($style['columns'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $key = Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
                if (!in_array($key, self::NO_GOOD_ANSWER, true)) {
                    continue;
                }
                foreach (['iconColor', 'textColor', 'borderColor'] as $part) {
                    self::assertNotContains(Cast::toString($decoration[$part] ?? ''), ['style-green', 'style-red'], $file . ': ' . Cast::toString($style['id'] ?? '') . ' colors ' . $key . ' as good or bad.');
                }
            }
        }
    }

    /**
     * A header over short values is short, because a long one makes the column as wide as itself over
     * a digit or a mark, and its tooltip holds the column's full name. So a header wider than
     * {@see WIDE_HEADER} pixels may be at most {@see HEADER_TO_VALUES} times as wide as the column's
     * usual values. A column of text, such as a title or a list of languages, has values of any width,
     * so it is left out.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('columnTemplates')]
    public function testNoHeaderIsMuchWiderThanTheValuesUnderIt(string $file, array $template): void
    {
        self::assertNotSame([], self::columns($template), $file . ': has no columns.');
        foreach (self::columns($template) as $column) {
            $label = Cast::toString($column['label'] ?? '');
            if (!self::isTooWideForItsValues($column) || in_array($label, self::WIDE_HEADERS_KEPT, true)) {
                continue;
            }
            self::fail(sprintf(
                '%s: the header %s is %d pixels wide over values of about %d, so it makes the column wide for nothing. Give it a short form, such as A:Tracks or S & E, because its tooltip holds the full name.',
                $file,
                $label,
                (int) ceil(self::headerWidth($label)) + self::HEADER_PADDING,
                (int) self::valueWidth(Cast::toString($column['key'] ?? '')),
            ));
        }
    }

    /** A header on the list is still shipped and still too wide, so the list holds no leftover. */
    public function testEveryListedWideHeaderIsStillShippedAndWide(): void
    {
        $wide = [];
        foreach (self::columnTemplates() as [, $template]) {
            foreach (self::columns($template) as $column) {
                if (self::isTooWideForItsValues($column)) {
                    $wide[Cast::toString($column['label'] ?? '')] = true;
                }
            }
        }
        foreach (self::WIDE_HEADERS_KEPT as $label) {
            self::assertArrayHasKey($label, $wide, $label . ' is no wide header any more, so it leaves the list.');
        }
    }

    /** The long headers that made the columns wide are the ones the limit refuses. */
    public function testTheLimitRefusesTheHeadersThatMadeColumnsWide(): void
    {
        foreach ([
            'entry.volume_plus_entry' => 'Season and Episode', 'general.audio_count' => 'Audio Tracks', 'general.text_count' => 'Subtitle Tracks',
            'title.rating_rt_critic' => 'Rotten Tomatoes Critics Rating', 'title.rating_rt_audience' => 'Rotten Tomatoes Audience Rating',
            'calc_title.completion_percent' => 'Title Percent Complete', 'calc_volume.avg_duration' => 'Season Average Duration',
            'plex_file.file_exists' => 'Plex File Exists', 'mediamanager_title.year' => 'Media Manager Year',
            'music.track_position' => 'Track Number', 'calc_audio.max_channels' => 'Max Channels',
        ] as $key => $label) {
            self::assertTrue(self::isTooWideForItsValues(['key' => $key, 'label' => $label]), $label);
        }
        self::assertFalse(self::isTooWideForItsValues(['key' => 'entry.volume_plus_entry', 'label' => 'S & E']));
        self::assertFalse(self::isTooWideForItsValues(['key' => 'title.title', 'label' => 'Rotten Tomatoes Critics Rating']), 'A column of text has values of any width.');
    }

    /**
     * A filter decides a resolution as the Resolution column names it, through
     * {@see \App\MediaInfo\VideoResolution}, never by its own width or height, because a 3600 by 2160
     * picture is 4K to the Resolution column and was not to a filter that asked for a width of 3840.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('ruleTemplates')]
    public function testNoFilterDecidesAResolutionByItsOwnWidthOrHeight(string $file, array $template): void
    {
        $this->addToAssertionCount(1);
        foreach (Cast::toList(Cast::toStringKeyedArray($template['config'] ?? [])['rules'] ?? []) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            if (Cast::toString($rule['source'] ?? '') !== 'video' || !in_array(Cast::toString($rule['field'] ?? ''), ['width', 'height'], true)) {
                continue;
            }
            foreach (Cast::toList($rule['values'] ?? []) as $value) {
                self::assertNotContains(Cast::toString($value), self::TIER_SIDES, $file . ' decides a resolution by its own ' . Cast::toString($rule['field'] ?? '') . '.');
            }
        }
    }

    /**
     * AAC Video was named for the video it finds and not for the audio it asks about, so it says that
     * the audio is only AAC.
     */
    public function testTheAacFilterSaysItsAudioIsOnlyAac(): void
    {
        self::assertSame('Video with Only AAC Audio', self::template('filter', 'aac-video')['name']);
    }

    /**
     * The filter names that 466-TEMPLATE-AUDIT found to promise more or other than their rules find,
     * each with what it is called now.
     */
    public function testTheRenamedFiltersSayWhatTheyFind(): void
    {
        $truncated = self::template('filter', 'truncated-files');
        self::assertSame('Truncated Files', $truncated['name']);
        self::assertStringNotContainsStringIgnoringCase('damage', Cast::toString($truncated['description']), 'The filter finds a truncated file, and no other damage.');
        self::assertSame('Added in the Last 30 Days', self::template('filter', 'added-this-month')['name']);
        self::assertSame('Changed in the Last 7 Days', self::template('filter', 'changed-this-week')['name']);
    }

    /**
     * Older Video Codecs counts the codecs that AVC, HEVC, VP9, and AV1 replaced, and its description
     * names each one it counts. VP9 came out with HEVC, and AV1 after it, so neither is older.
     */
    public function testOlderVideoCodecsLeavesOutTheCodecsOfToday(): void
    {
        $template = self::template('filter', 'older-video-codecs');
        $rule = Cast::toStringKeyedArray(Cast::toList(Cast::toStringKeyedArray($template['config'])['rules'] ?? [])[0] ?? []);
        $codecs = array_map(Cast::toString(...), Cast::toList($rule['values'] ?? []));
        self::assertNotSame([], $codecs);
        foreach (['AVC', 'HEVC', 'VP9', 'AV1'] as $newer) {
            self::assertNotContains($newer, $codecs);
        }
        foreach ($codecs as $codec) {
            self::assertStringContainsString($codec, Cast::toString($template['description']), 'The description names every codec the filter counts.');
        }
    }

    /** Media Tracks heads its container column Container, so it does not read Format beside V:Format. */
    public function testMediaTracksHeadsItsContainerColumnContainer(): void
    {
        $labels = array_column(self::columns(self::template('column', 'media-tracks')), 'label', 'key');
        self::assertSame('Container', $labels['general.format'] ?? null);
        self::assertSame('V:Format', $labels['video.format'] ?? null);
    }

    /**
     * Released in the Last 5 Years compares a movie's year with the year five years before this one,
     * so it finds the same span of years whenever it runs.
     */
    public function testReleasedInTheLastFiveYearsMovesWithTheYear(): void
    {
        $template = self::template('filter', 'recent-movies');
        self::assertSame('Released in the Last 5 Years', $template['name']);
        $rules = array_map(Cast::toStringKeyedArray(...), Cast::toList(Cast::toStringKeyedArray($template['config'])['rules'] ?? []));
        $year = array_values(array_filter($rules, static fn(array $rule): bool => ($rule['field'] ?? '') === 'release_year'));
        self::assertCount(1, $year);
        self::assertSame('gte', $year[0]['operator'] ?? null);
        self::assertSame(['5 years ago'], $year[0]['values'] ?? null);
    }

    /**
     * Every rule of a filter, and every column, condition, and Only When rule of a style, names a field
     * of the filter catalog that the builders offer, and so does the other side of a comparison.
     *
     * @param array<string, mixed> $template
     */
    #[DataProvider('ruleTemplates')]
    public function testEveryFieldARuleNamesIsOneTheBuildersOffer(string $file, array $template): void
    {
        $fields = MediaTableMetadata::filterFields();
        $named = [];
        $config = Cast::toStringKeyedArray($template['config'] ?? []);
        foreach (Cast::toList($config['rules'] ?? []) as $rule) {
            $named = [...$named, ...self::fieldsOfRule(Cast::toStringKeyedArray($rule))];
        }
        foreach (Cast::toList($config['styles'] ?? []) as $style) {
            $style = Cast::toStringKeyedArray($style);
            foreach (Cast::toList($style['columns'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $named[] = Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
            }
            foreach (Cast::toList($style['when'] ?? []) as $rule) {
                $named = [...$named, ...self::fieldsOfRule(Cast::toStringKeyedArray($rule))];
            }
        }

        self::assertNotSame([], $named, $file . ': names no field.');
        foreach ($named as $key) {
            self::assertArrayHasKey($key, $fields, $file . ': ' . $key . ' is no field of the filter catalog.');
            self::assertNotTrue($fields[$key]['hidden'] ?? false, $file . ': ' . $key . ' is a field the builders hide.');
        }
    }

    /**
     * The fields one rule names: its own, and the other side of a comparison.
     *
     * @param array<string, mixed> $rule
     * @return list<string>
     */
    private static function fieldsOfRule(array $rule): array
    {
        $fields = [Cast::toString($rule['source'] ?? '') . '.' . Cast::toString($rule['field'] ?? '')];
        if (FieldComparisonRuleValidator::claimsComparison($rule)) {
            $other = Cast::toStringKeyedArray($rule['compare_to'] ?? []);
            $fields[] = Cast::toString($other['source'] ?? '') . '.' . Cast::toString($other['field'] ?? '');
        }

        return $fields;
    }

    /** @return array<string, true> The column keys the Columns menu offers. */
    private static function offeredColumns(): array
    {
        $offered = [];
        foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
            foreach (Cast::toList($group['options'] ?? []) as $option) {
                $offered[Cast::toString(Cast::toStringKeyedArray($option)['column_key'] ?? '')] = true;
            }
        }

        return $offered;
    }

    /**
     * Whether a column's header is past the limit of {@see testNoHeaderIsMuchWiderThanTheValuesUnderIt()}.
     *
     * @param array<string, mixed> $column
     */
    private static function isTooWideForItsValues(array $column): bool
    {
        $values = self::valueWidth(Cast::toString($column['key'] ?? ''));
        $header = self::headerWidth(Cast::toString($column['label'] ?? '')) + self::HEADER_PADDING;

        return $values !== null && $header > max(self::WIDE_HEADER, $values * self::HEADER_TO_VALUES);
    }

    /** The width in pixels a column's usual values need, or null for a column whose values are of any width. */
    private static function valueWidth(string $key): ?int
    {
        $column = MediaColumnReferenceCatalog::columns()[$key] ?? [];
        $type = Cast::toString(Cast::toStringKeyedArray($column['display'] ?? [])['type'] ?? '');

        return ($type === 'integer' ? self::INTEGER_VALUE_WIDTHS[Cast::toString($column['field'] ?? '')] ?? null : null) ?? self::VALUE_WIDTHS[$type] ?? null;
    }

    /** The name of {@see FIXED_WIDTHS} that lets a column have a fixed width, or null for a column that is Auto. */
    private static function fixedWidthName(string $key): ?string
    {
        $names = array_merge(...array_values(self::FIXED_WIDTHS));
        $field = substr($key, (int) strpos($key, '.') + 1);

        return in_array($key, $names, true) ? $key : (in_array($field, $names, true) ? $field : null);
    }

    /** The width in pixels the header face draws the label at, summed from its characters. */
    private static function headerWidth(string $label): float
    {
        $width = 0.0;
        foreach (mb_str_split($label) as $character) {
            $width += self::CHARACTER_WIDTHS[$character] ?? self::WIDEST_CHARACTER;
        }

        return $width;
    }

    /**
     * @param array<string, mixed> $template
     * @return list<array<string, mixed>>
     */
    private static function columns(array $template): array
    {
        return array_map(Cast::toStringKeyedArray(...), Cast::toList($template['config'] ?? []));
    }

    /** @return array<string, mixed> The shipped template of a type and an ID. */
    private static function template(string $type, string $id): array
    {
        return Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::DIR . $type . '/' . $id . '.json'), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    private static function templates(string $type): array
    {
        $cases = [];
        foreach (glob(self::DIR . $type . '/*.json') ?: [] as $path) {
            $cases[$type . '/' . basename($path)] = [$type . '/' . basename($path), Cast::toStringKeyedArray(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR))];
        }

        return $cases;
    }
}
