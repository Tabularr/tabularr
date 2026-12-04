<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Core\Utils\Cast;
use App\Web\PresetBrowser\PresetCards;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\StyleSampler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * Holds what a card and a preset's details of the preset browser show for each kind.
 */
final class PresetCardsTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../../web/assets/templates/';

    private static function cards(): PresetCards
    {
        return new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic());
    }

    /**
     * @param list<string> $values
     * @param array<string, mixed> $decoration
     * @param list<array<string, mixed>> $when
     * @return array<string, mixed>
     */
    private static function style(string $field, string $operator, array $values, array $decoration, array $when = [], string $source = 'video', bool $enabled = true): array
    {
        return ['id' => 's' . $field . count($values), 'enabled' => $enabled, 'columns' => [['source' => $source, 'field' => $field]], 'operator' => $operator, 'values' => $values, 'decoration' => $decoration, 'when' => $when];
    }

    public function testAStyleCardShowsItsFirstMarksWithTheirColumnsAndConditions(): void
    {
        $styles = [];
        foreach (['HEVC', 'AVC', 'AV1', 'VP9', 'MPEG-4 Visual', 'MPEG Video', 'VC-1', 'ProRes'] as $format) {
            $styles[] = self::style('format', 'eq', [$format], ['textColor' => 'style-blue']);
        }
        $styles[] = self::style('format', 'eq', ['off'], ['textColor' => 'style-red'], enabled: false);
        $card = self::cards()->card('style', ['styles' => $styles]);

        self::assertSame(8, $card['size'], 'A style that is off is not counted.');
        self::assertCount(PresetCards::CARD_MARKS, $card['marks']);
        self::assertSame(6, $card['marked']);
        self::assertSame(['Video · Format'], $card['marks'][0]['columns']);
        self::assertSame('= HEVC', $card['marks'][0]['condition']);
        self::assertStringContainsString('HEVC', $card['marks'][0]['sample_html']);
        self::assertContains('Video · Format', $card['columns'], 'A card is found by the columns it reads.');
    }

    public function testStylesThatLookAlikeShareAMark(): void
    {
        $look = ['fillColor' => 'style-violet', 'fillSoft' => true];
        $card = self::cards()->card('style', ['styles' => [
            self::style('hdr_format', 'contains', ['Dolby Vision'], $look),
            self::style('hdr_format', 'contains', ['Dolby Vision'], $look, source: 'text'),
        ]]);

        self::assertCount(1, $card['marks']);
        self::assertSame(2, $card['marks'][0]['styles']);
        self::assertSame(2, $card['marked']);
    }

    public function testAMarkSaysItsOnlyWhen(): void
    {
        $when = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie'], 'connector' => 'and', 'enabled' => true]];
        $details = self::cards()->details('style', ['styles' => [self::style('file_size', 'is_not_null', [], ['textColor' => 'style-teal'], $when, 'file')]]);

        self::assertSame('is not empty, only when Title · Kind = Movie', $details['marks'][0]['condition']);
    }

    public function testAFilterCardJoinsEachRuleToTheOneBefore(): void
    {
        $card = self::cards()->card('filter', ['rules' => [
            ['source' => 'general', 'field' => 'video_count', 'operator' => 'gte', 'values' => ['1'], 'connector' => 'and', 'enabled' => true],
            ['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['PGS'], 'connector' => 'or', 'enabled' => false],
            ['source' => 'text', 'field' => 'count', 'operator' => 'eq', 'values' => ['0'], 'connector' => 'or', 'enabled' => true],
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['DTS'], 'connector' => 'and', 'enabled' => true],
        ]]);

        self::assertSame(3, $card['size']);
        self::assertSame(['', 'AND', 'OR'], array_column($card['rules'], 'join'));
        self::assertSame('≥', $card['rules'][0]['operator']);
        self::assertSame(['1'], $card['rules'][0]['values']);
    }

    public function testAColumnCardNamesItsColumnsAsTheHeaderDoes(): void
    {
        $card = self::cards()->card('column', [
            ['key' => 'file.filename', 'enabled' => true],
            ['key' => 'video.format', 'enabled' => true, 'label' => 'Codec'],
            ['key' => 'audio.format', 'enabled' => false],
        ]);

        self::assertSame(2, $card['size']);
        self::assertSame('Codec', $card['headers'][1]);
        self::assertCount(2, $card['headers']);
    }

    /** A column's line names its group as the builder beside it does, so a table of music reads Disc. */
    public function testAColumnLineNamesItsGroupInTheWordsOfTheLibraries(): void
    {
        $config = [['key' => 'volume.number', 'enabled' => true], ['key' => 'entry.volume_plus_entry', 'enabled' => true]];

        $musicOnly = new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::musicOnly());
        self::assertSame(['Disc · Number', 'Track · Disc + Track'], $musicOnly->details('column', $config)['lines']);
        self::assertSame(['Season / Disc · Number', 'Episode / Track · Season / Disc + Episode / Track'], self::cards()->details('column', $config)['lines']);
    }

    public function testTheDetailsHoldEveryMarkAndThePresetsFile(): void
    {
        $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::TEMPLATES . 'style/tabularr-default.json'), true));
        $config = Cast::toStringKeyedArray($template['config']);
        $details = self::cards()->details('style', $config, Cast::toString($template['name']));
        $styles = count(Cast::toList($config['styles']));

        self::assertSame($styles, array_sum(array_column($details['marks'], 'styles')));
        self::assertLessThan($styles, count($details['marks']), 'Styles that look alike share a row.');
        $file = Cast::toStringKeyedArray(json_decode($details['file'], true));
        self::assertSame('style', $file['preset_type']);
        self::assertSame(Cast::toString($template['name']), $file['name']);
    }

    public function testEveryShippedTemplateMakesACard(): void
    {
        foreach (['column', 'filter', 'style'] as $kind) {
            foreach (glob(self::TEMPLATES . $kind . '/*.json') ?: [] as $file) {
                $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true));
                $card = self::cards()->card($kind, (array) $template['config']);
                self::assertGreaterThan(0, $card['size'], basename($file));
                foreach ($card['marks'] as $mark) {
                    self::assertNotSame('', $mark['sample_html'], basename($file) . ' has a mark with no sample.');
                }
            }
        }
    }
}
