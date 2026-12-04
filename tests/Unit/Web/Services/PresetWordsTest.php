<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\PresetWords;
use PHPUnit\Framework\TestCase;

/**
 * Holds the words a reader gets of a preset before saving it.
 */
final class PresetWordsTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../../web/assets/templates/';

    public function testAFilterSaysItsConditionsAndHowTheyJoin(): void
    {
        $rule = static fn(string $value, string $connector = 'and', bool $enabled = true): array => ['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => [$value], 'connector' => $connector, 'enabled' => $enabled];
        $words = PresetWords::of('filter', ['rules' => [$rule('remux'), $rule('off', 'and', false), $rule('hdr', 'or'), $rule('dv')], 'additional_files' => 'title'], new LibraryVocabulary(true));

        self::assertSame('Shows the files that meet every condition of one group. OR starts another group:', $words['lead']);
        self::assertSame(['AND', 'OR', '', ''], array_column($words['lines'], 'join'));
        self::assertStringEndsWith('Quality Name contains “remux”', $words['lines'][0]['text']);
        self::assertSame('Also shows: Files for the Same Title', $words['lines'][3]['text']);
        self::assertStringNotContainsString('off', implode(' ', array_column($words['lines'], 'text')), 'A condition that is off is said.');

        self::assertSame('Shows the files that meet all of these conditions:', PresetWords::of('filter', ['rules' => [$rule('a'), $rule('b')]], new LibraryVocabulary(true))['lead']);
        self::assertSame('Shows the files that meet any of these conditions:', PresetWords::of('filter', ['rules' => [$rule('a', 'or'), $rule('b')]], new LibraryVocabulary(true))['lead']);
        self::assertSame('Shows the files that meet this condition:', PresetWords::of('filter', ['rules' => [$rule('a')]], new LibraryVocabulary(true))['lead']);
        self::assertSame('Shows every file.', PresetWords::of('filter', ['rules' => []], new LibraryVocabulary(true))['lead']);
    }

    public function testValuesAreNamedAsTheBuilderNamesThem(): void
    {
        $say = static fn(array $rule): string => PresetWords::of('filter', ['rules' => [$rule]], new LibraryVocabulary(true))['lines'][0]['text'];

        self::assertSame('Title · Kind = “Movie”, “Series”', $say(['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie', 'series']]));
        self::assertStringEndsWith('= “Yes”', $say(['source' => 'mediamanager_file', 'field' => 'quality_cutoff_not_met', 'operator' => 'eq', 'values' => ['1']]));
        self::assertStringEndsWith('is not empty', $say(['source' => 'video', 'field' => 'hdr_format', 'operator' => 'is_not_null', 'values' => []]));
        self::assertStringEndsWith('“11”, “12”, 3 more', $say(['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => array_map(strval(...), range(1, 15))]));
    }

    public function testAComparisonOfTwoFieldsIsSaid(): void
    {
        $config = json_decode((string) file_get_contents(self::TEMPLATES . 'filter/below-title-average-size.json'), true);
        self::assertIsArray($config);
        self::assertIsArray($config['config']);

        self::assertSame('File · File Size at least 50% below Calc: Title · Title Avg Size', PresetWords::of('filter', $config['config'], new LibraryVocabulary(true))['lines'][1]['text']);
    }

    public function testColumnsAreSaidInOrderWithTheirNamesAndPins(): void
    {
        $words = PresetWords::of('column', [
            ['key' => 'file.filename', 'label' => 'Filename', 'pinned' => true, 'enabled' => true],
            ['key' => 'video.format', 'label' => 'Codec', 'enabled' => true],
            ['key' => 'title.title', 'label' => '', 'enabled' => false],
        ], new LibraryVocabulary(true));

        self::assertSame(['lead' => 'Shows 2 columns in this order:', 'lines' => [['text' => 'File · Filename, pinned', 'join' => ''], ['text' => 'Video · Format, named “Codec”', 'join' => '']]], $words);
    }

    public function testAStyleSaysWhatItMarksAndHow(): void
    {
        $say = static fn(array $style): string => PresetWords::of('style', ['styles' => [$style + ['columns' => [['source' => 'title', 'field' => 'kind']], 'operator' => 'eq', 'values' => ['movie'], 'when' => [], 'decoration' => []]]], new LibraryVocabulary(true))['lines'][0]['text'];

        self::assertSame('Title · Kind = “Movie”: blue text', $say(['decoration' => ['textColor' => 'style-blue']]));
        self::assertSame('Title · Kind = “Movie”: black or white text', $say(['decoration' => ['textColor' => 'contrast']]));
        self::assertSame('Title · Kind = “Movie”: solid red pill, #abc border, and gold (deeper) icon in place of the value', $say(['decoration' => ['fillColor' => 'style-red', 'borderColor' => '#abc', 'icon' => 'fa-star', 'iconColor' => 'accent2-icon', 'iconOnly' => true]]));
        self::assertSame('Title · Kind = “Movie”: no mark, so later styles leave it plain', $say([]));
        self::assertSame('Title · Kind, Title · Title, where the value = “Movie”: teal (accent) text', $say(['columns' => [['source' => 'title', 'field' => 'kind'], ['source' => 'title', 'field' => 'title']], 'decoration' => ['textColor' => 'accent']]));
        self::assertSame('Title · Kind = “Movie”: amber (deeper) border', $say(['decoration' => ['borderColor' => 'warning-icon']]));
        self::assertStringEndsWith('teal (accent) text. Only when Title · Kind = “Album”', $say(['decoration' => ['textColor' => 'accent'], 'when' => [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['album'], 'connector' => 'and']]]));
    }

    public function testEveryIncludedTemplateIsSaidInWordsAReaderKnows(): void
    {
        $said = 0;
        foreach (['column', 'filter', 'style'] as $kind) {
            foreach (glob(self::TEMPLATES . $kind . '/*.json') ?: [] as $file) {
                $data = json_decode((string) file_get_contents($file), true);
                self::assertIsArray($data);
                self::assertIsArray($data['config']);
                $words = PresetWords::of($kind, $data['config'], new LibraryVocabulary(true));
                self::assertNotSame([], $words['lines'], $file);
                foreach ($words['lines'] as $line) {
                    self::assertNotSame('', trim($line['text']), $file);
                    self::assertDoesNotMatchRegularExpression('/\b(?:style|accent2?|warning|danger|success)-|  |: $/', $line['text'], basename($file) . ' is said in the app’s own words.');
                }
                $said++;
            }
        }
        self::assertGreaterThan(240, $said);
    }

    public function testALongPresetIsCutWithACount(): void
    {
        $style = ['columns' => [['source' => 'title', 'field' => 'kind']], 'operator' => 'eq', 'values' => ['movie'], 'when' => [], 'decoration' => ['textColor' => 'style-blue']];
        $words = PresetWords::of('style', ['styles' => array_fill(0, 500, $style)], new LibraryVocabulary(true));

        self::assertCount(101, $words['lines']);
        self::assertSame('400 more lines', $words['lines'][100]['text']);
        self::assertStringStartsWith('Adds 500 styles.', $words['lead']);
    }
}
