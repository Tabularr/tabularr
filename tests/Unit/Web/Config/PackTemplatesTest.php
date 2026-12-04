<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds each pack to the templates it is made of, so a change to one of them reaches the packs
 * that carry it, and Tabularr Default to the packs.
 */
final class PackTemplatesTest extends TestCase
{
    private const string STYLE_DIR = __DIR__ . '/../../../../web/assets/templates/style/';

    private const string CATEGORY = 'Packs';

    /**
     * The templates each pack holds, in order. No pack holds File Type Icons, because its icon
     * on the Extension column repeats the one the file name shows, and it stays a template of its own.
     */
    private const array PACKS = [
        'essentials' => ['rating-stars', 'file-size-bars', 'language-flags', 'completion-meter'],
        'video-quality' => ['bitrate-bars', 'height-colors', 'video-codec-colors', 'hdr-colors', 'release-source-colors', 'custom-format-score-scale', 'size-deviation'],
        'audio-and-subtitles' => ['language-flags', 'audio-codec-colors', 'channel-colors', 'subtitle-format-colors', 'track-flag-marks'],
        'collection-health' => ['completion-meter', 'series-status-colors', 'monitor-colors', 'problem-marks', 'missing-ids', 'duplicate-marks'],
    ];

    private const string DEFAULT_PACK = 'tabularr-default';

    /** The templates Tabularr Default holds after those of every pack. */
    private const array DEFAULT_EXTRAS = ['certification-colors', 'tag-pills', 'match-score-meter', 'nfo-status-pills'];

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function packProvider(): array
    {
        $cases = [self::DEFAULT_PACK => [self::DEFAULT_PACK, self::defaultParts()]];
        foreach (self::PACKS as $pack => $parts) {
            $cases[$pack] = [$pack, $parts];
        }

        return $cases;
    }

    /** @param list<string> $parts */
    #[DataProvider('packProvider')]
    public function testAPackHoldsItsTemplatesStyles(string $pack, array $parts): void
    {
        $styles = [];
        foreach ($parts as $part) {
            array_push($styles, ...self::styles($part));
        }

        self::assertSame($styles, self::styles($pack), $pack . ' differs from the templates it is made of.');
    }

    /** Two looks on one column leave the second one undrawn. */
    public function testEachColumnOfTabularrDefaultHasTheLookOfOneTemplate(): void
    {
        $looks = [];
        $ids = [];
        foreach (self::defaultParts() as $part) {
            foreach (self::styles($part) as $style) {
                self::assertIsArray($style);
                $ids[] = $style['id'] ?? null;
                foreach (is_array($style['columns'] ?? null) ? $style['columns'] : [] as $column) {
                    self::assertIsArray($column);
                    $looks[Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '')][$part] = true;
                }
            }
        }

        self::assertSame([], array_map(array_keys(...), array_filter($looks, static fn(array $parts): bool => count($parts) > 1)));
        self::assertSame($ids, array_values(array_unique($ids, SORT_REGULAR)), 'The builder finds a style by its id.');
    }

    public function testTabularrDefaultSaysWhatItIs(): void
    {
        $template = self::template(self::DEFAULT_PACK);

        self::assertSame('Tabularr Default', $template['name'] ?? null);
        self::assertStringStartsWith("Tabularr's default styles: ", Cast::toString($template['description'] ?? ''));
    }

    public function testEveryTemplateInTheCategoryIsAPackHere(): void
    {
        $found = [];
        foreach (glob(self::STYLE_DIR . '*.json') ?: [] as $file) {
            if ((self::template(basename($file, '.json'))['category'] ?? null) === self::CATEGORY) {
                $found[] = basename($file, '.json');
            }
        }
        sort($found);
        $packs = [...array_keys(self::PACKS), self::DEFAULT_PACK];
        sort($packs);

        self::assertSame($packs, $found);
    }

    /** @return list<string> */
    private static function defaultParts(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::PACKS), ...[self::DEFAULT_EXTRAS])));
    }

    /** @return list<mixed> */
    private static function styles(string $id): array
    {
        $config = self::template($id)['config'] ?? null;
        self::assertIsArray($config);
        $styles = $config['styles'] ?? null;
        self::assertIsArray($styles);

        return array_values($styles);
    }

    /** @return array<array-key, mixed> */
    private static function template(string $id): array
    {
        $decoded = json_decode((string) file_get_contents(self::STYLE_DIR . $id . '.json'), true);
        self::assertIsArray($decoded, $id . ' is not readable JSON.');

        return $decoded;
    }
}
