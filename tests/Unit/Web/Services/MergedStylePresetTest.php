<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Utils\Json;
use App\MediaTable\Presets\UiPreset;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * A merged style preset draws what its parts drew together in that order.
 *
 * `app/preset-merge-rules` writes a merge as every part's styles in order, so the test joins the
 * shipped templates the same way and compares every value of their columns.
 */
final class MergedStylePresetTest extends TestCase
{
    private const string TEMPLATE_DIR = __DIR__ . '/../../../../web/assets/templates/style/';

    /** Values that meet the numeric, the text, the flag, and the language styles. */
    private const array VALUES = [
        '', '0', '1', '2', '3.1', '6.5', '7.4', '8.9', '24', '720', '1080', '2160', '12000000', '900000000', '45000000000',
        'EN', 'eng', 'ja', 'und', 'HEVC', 'AVC', 'AV1', 'FLAC', 'AAC', 'TrueHD', 'DTS', 'E-AC-3', 'mkv', 'mp4', 'US',
        'continuing', 'ended', 'PG-13', 'TV-MA', 'Horror', 'Comedy', 'Dolby Vision', 'HDR10', 'Bluray-1080p', '2026-11-20 10:00:00',
    ];

    public function testAMergeDrawsWhatItsPartsDrewInEveryOrder(): void
    {
        $sets = [
            ['rating-stars', 'rating-colors'],
            ['file-size-colors', 'rating-stars', 'extension-colors'],
            ['audio-codec-colors', 'premium-audio-marks', 'lossy-on-remux'],
            ['language-flags', 'original-language-audio', 'track-flag-dots'],
            ['yes-and-no-marks', 'yes-and-no-dots', 'track-flag-marks'],
            ['video-codec-colors', 'hevc-badge', 'hdr-colors', '4k-highlight'],
            ['file-size-bars', 'file-size-colors', 'essentials'],
            ['rating-scale', 'rating-stars', 'completion-meter', 'file-type-icons'],
        ];
        $decorated = 0;
        foreach ($sets as $set) {
            foreach ([$set, array_reverse($set)] as $names) {
                $parts = array_map($this->template(...), $names);
                $apart = $this->evaluator(array_map($this->preset(...), $parts, array_keys($parts)));
                $merged = $this->evaluator([$this->preset(array_merge(...$parts), 99)]);
                foreach ($this->columns($parts) as $column) {
                    $apartGroups = array_keys($apart->whenGroupsFor([$column]));
                    $mergedGroups = array_keys($merged->whenGroupsFor([$column]));
                    self::assertCount(count($apartGroups), $mergedGroups);
                    // The same Only When groups, which a merge names by their place in one preset.
                    foreach ($apartGroups as $index => $group) {
                        $matches = $index % 2 === 0 ? [7 => true] : [];
                        $apart->applyWhenMatches($group, $matches);
                        $merged->applyWhenMatches($mergedGroups[$index], $matches);
                    }
                    foreach (self::VALUES as $value) {
                        foreach ([0, 1] as $part) {
                            $expected = $apart->evaluate($column, $value, 7, $part, 2);
                            self::assertEquals($expected, $merged->evaluate($column, $value, 7, $part, 2), implode(', ', $names) . " on {$column} = {$value}");
                            $decorated += $expected === null ? 0 : 1;
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(500, $decorated, 'The values meet too few styles to compare anything.');
    }

    public function testTheOrderDecidesWhereTwoPartsMarkOneColumn(): void
    {
        [$stars, $colors] = [$this->template('rating-stars'), $this->template('rating-colors')];
        $starsFirst = $this->evaluator([$this->preset([...$stars, ...$colors], 1)]);
        $colorsFirst = $this->evaluator([$this->preset([...$colors, ...$stars], 1)]);

        self::assertNotNull($starsFirst->evaluate('title.rating_imdb', '8.9')?->shape, 'The stars come first.');
        $colored = $colorsFirst->evaluate('title.rating_imdb', '8.9');
        self::assertNotNull($colored);
        self::assertNull($colored->shape, 'The colors come first.');
    }

    /** @return list<array<string, mixed>> */
    private function template(string $name): array
    {
        $decoded = Json::decodeValue((string) file_get_contents(self::TEMPLATE_DIR . $name . '.json'), $error);
        self::assertIsArray($decoded, (string) $error);
        $config = $decoded['config'] ?? null;
        self::assertIsArray($config);
        self::assertIsArray($config['styles'] ?? null);

        /** @var list<array<string, mixed>> */
        return array_values($config['styles']);
    }

    /** @param list<array<string, mixed>> $styles */
    private function preset(array $styles, int $id): UiPreset
    {
        return new UiPreset($id, 'style', 'Preset ' . $id, false, false, ['version' => UiPreset::STYLE_VERSION, 'styles' => $styles], '', '');
    }

    /** @param list<UiPreset> $presets */
    private function evaluator(array $presets): StyleEvaluator
    {
        return new StyleEvaluator($presets, new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()));
    }

    /**
     * @param list<list<array<string, mixed>>> $parts
     * @return list<string>
     */
    private function columns(array $parts): array
    {
        $keys = [];
        foreach (array_merge(...$parts) as $style) {
            foreach (is_array($style['columns'] ?? null) ? $style['columns'] : [] as $column) {
                self::assertIsArray($column);
                self::assertIsString($column['source']);
                self::assertIsString($column['field']);
                $keys[$column['source'] . '.' . $column['field']] = true;
            }
        }

        return array_keys($keys);
    }
}
