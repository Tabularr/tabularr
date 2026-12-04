<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds each style template that covers a kind of field to every catalog field of that kind.
 *
 * A source added later brings its own genres, ratings, certification, or yes and no fields,
 * and a template that styles the kind on every other source silently skips the new one. This
 * test names the template and the missing field until the template covers it.
 *
 * Language Flags is left out, because its own test holds its five groups.
 */
final class TemplateFamilyCoverageTest extends TestCase
{
    private const string STYLE_DIR = __DIR__ . '/../../../../web/assets/templates/style/';

    /** The track flags Track Flag Dots and Track Flag Marks own, which the yes and no templates leave out. */
    private const array TRACK_FLAGS = ['audio.default', 'audio.forced', 'text.default', 'text.forced'];

    /**
     * Each template and the kind of field it covers.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function familyProvider(): array
    {
        return [
            'Genre Mood Dots' => ['genre-mood-dots.json', 'genres'],
            'Rating Stars' => ['rating-stars.json', 'ratings'],
            'Certification Colors' => ['certification-colors.json', 'certifications'],
            'Series Status Colors' => ['series-status-colors.json', 'statuses'],
            'Frame Rate Colors' => ['frame-rate-colors.json', 'frame rates'],
            'Recently Added' => ['recently-added.json', 'added dates'],
            'Missing IDs' => ['missing-ids.json', 'title IDs'],
            'Monitor Status' => ['monitor-colors.json', 'monitored flags'],
            'Rating Scale' => ['rating-scale.json', 'ratings'],
            'Completion Colors' => ['completion-colors.json', 'completion'],
            'Completion Meter' => ['completion-meter.json', 'completion'],
            'Match Score Meter' => ['match-score-meter.json', 'match scores'],
            'Size Deviation' => ['size-deviation.json', 'size deviations'],
            'File Type Icons' => ['file-type-icons.json', 'file extensions'],
            'Country Flags' => ['country-flags.json', 'origin countries'],
            'Tag Pills' => ['tag-pills.json', 'tag lists'],
            'Track Flag Dots' => ['track-flag-dots.json', 'track flags'],
            'Track Flag Marks' => ['track-flag-marks.json', 'track flags'],
            'Yes and No Marks' => ['yes-and-no-marks.json', 'yes and no fields'],
            'Yes and No Dots' => ['yes-and-no-dots.json', 'yes and no fields'],
        ];
    }

    #[DataProvider('familyProvider')]
    public function testTemplateCoversEveryFieldOfItsKind(string $file, string $kind): void
    {
        $expected = self::fieldsOfKind($kind);
        self::assertNotSame([], $expected, "No catalog field is of kind '{$kind}'.");

        $covered = [];
        foreach (self::styleRules($file) as $style) {
            $covered[Cast::toString($style['source'] ?? '') . '.' . Cast::toString($style['field'] ?? '')] = true;
        }

        $missing = array_values(array_diff($expected, array_keys($covered)));
        self::assertSame([], $missing, "{$file} styles {$kind} but skips these fields.");
    }

    /**
     * A yes and no template marks both answers on every field it covers, so a field never
     * shows a mark for yes and a bare value for no.
     */
    #[DataProvider('familyProvider')]
    public function testYesAndNoTemplatesMarkBothAnswers(string $file, string $kind): void
    {
        if (!in_array($kind, ['yes and no fields', 'track flags'], true) || $file === 'track-flag-marks.json') {
            $this->expectNotToPerformAssertions();
            return;
        }

        $answers = [];
        foreach (self::styleRules($file) as $style) {
            $key = Cast::toString($style['source'] ?? '') . '.' . Cast::toString($style['field'] ?? '');
            self::assertSame('eq', $style['operator'] ?? null, "{$file} {$key}: a yes or no mark reads one answer.");
            $values = $style['values'] ?? null;
            self::assertIsArray($values);
            foreach ($values as $value) {
                $answers[$key][] = Cast::toString($value);
            }
        }

        foreach (self::fieldsOfKind($kind) as $key) {
            $marked = $answers[$key] ?? [];
            sort($marked);
            self::assertSame(['0', '1'], $marked, "{$file} {$key}: needs one mark for yes and one for no.");
        }
    }

    /** The two yes and no templates mark the same fields in the same colors. */
    public function testYesAndNoMarksAndDotsAgree(): void
    {
        self::assertSame(self::answerColors('yes-and-no-marks.json'), self::answerColors('yes-and-no-dots.json'));
    }

    /**
     * Every catalog field of one kind, as `source.field`.
     *
     * @return list<string>
     */
    private static function fieldsOfKind(string $kind): array
    {
        $out = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', (string) $key, 2);
            $type = is_array($meta) ? Cast::toString($meta['type'] ?? '') : '';
            $matches = match ($kind) {
                'genres' => $field === 'genres',
                'ratings' => str_starts_with($field, 'rating_'),
                'certifications' => in_array($field, ['certification', 'content_rating'], true),
                'statuses' => $field === 'status',
                'frame rates' => in_array($source, ['general', 'video'], true) && in_array($field, ['frame_rate', 'frame_rate_mode', 'frame_rate_original', 'frame_rate_mode_original'], true),
                'added dates' => $type === 'unix_timestamp' && (str_ends_with($field, 'added_at') || $key === 'file.created_at'),
                'title IDs' => $source === 'title' && str_ends_with($field, '_id'),
                'monitored flags' => $field === 'monitored',
                'completion' => $field === 'completion_percent',
                'match scores' => $field === 'match_score',
                'size deviations' => $field === 'file_size_deviation_pct',
                'file extensions' => $field === 'file_extension',
                'origin countries' => in_array($field, ['countries', 'origin_countries'], true),
                'tag lists' => $source !== 'title' && in_array($field, ['tags', 'labels', 'collections'], true),
                'track flags' => in_array($key, self::TRACK_FLAGS, true),
                'yes and no fields' => $type === 'boolean' && !in_array($key, self::TRACK_FLAGS, true),
                default => false,
            };
            if ($matches) {
                $out[] = (string) $key;
            }
        }

        return $out;
    }

    /**
     * Each field's answer mapped to the color its mark takes.
     *
     * @return array<string, string>
     */
    private static function answerColors(string $file): array
    {
        $colors = [];
        foreach (self::styleRules($file) as $style) {
            $decoration = $style['decoration'] ?? null;
            self::assertIsArray($decoration);
            $values = $style['values'] ?? null;
            self::assertIsArray($values);
            $key = Cast::toString($style['source'] ?? '') . '.' . Cast::toString($style['field'] ?? '') . '=' . Cast::toString($values[0] ?? '');
            $colors[$key] = Cast::toString($decoration['iconColor'] ?? '');
        }
        ksort($colors);

        return $colors;
    }

    /**
     * The `config.styles` list of one shipped style template, one entry per column a style lists.
     *
     * @return list<array<string, mixed>>
     */
    private static function styleRules(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::STYLE_DIR . $file), true);
        self::assertIsArray($decoded, "{$file} is not readable JSON.");
        $config = $decoded['config'] ?? null;
        self::assertIsArray($config);
        $styles = $config['styles'] ?? null;
        self::assertIsArray($styles);

        $out = [];
        foreach ($styles as $style) {
            self::assertIsArray($style);
            $properties = [];
            foreach ($style as $property => $value) {
                $properties[(string) $property] = $value;
            }
            $columns = $properties['columns'] ?? null;
            self::assertIsArray($columns);
            foreach ($columns as $column) {
                self::assertIsArray($column);
                $out[] = ['source' => $column['source'] ?? null, 'field' => $column['field'] ?? null] + $properties;
            }
        }

        return $out;
    }
}
