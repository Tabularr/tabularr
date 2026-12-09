<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\Core\Utils\TitleCase;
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
 * ellipsis hides what the column is, so every header fits the width its template gives the column.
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
