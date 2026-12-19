<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Database\Migration\PresetShapes;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\NameMark;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers {@see PresetFileReader}: a file is read whole, read in part with the rest named, or refused. */
final class PresetFileReaderTest extends TestCase
{
    use AssertsResults;

    private const array RULE = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x']];
    private const array STYLE = ['id' => 's', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_not_null', 'values' => [], 'when' => [], 'decoration' => ['textColor' => 'style-red']];

    private const array CONFIGS = [
        'column' => [['key' => 'file.filename', 'label' => 'File']],
        'filter' => ['rules' => [self::RULE], 'additional_files' => 'title'],
        'style' => ['version' => 2, 'styles' => [self::STYLE]],
    ];

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['column' => ['column'], 'filter' => ['filter'], 'style' => ['style']];
    }

    #[DataProvider('kinds')]
    public function testAnExportedFileIsReadBackWhole(string $kind): void
    {
        $file = PresetFile::of($kind, 'Mine', self::CONFIGS[$kind]);
        self::assertSame(['version' => 1, 'made_with' => 'dev', 'preset_type' => $kind, 'name' => 'Mine', 'config' => self::CONFIGS[$kind]], $file);

        $read = self::assertSucceeded(self::read($file, $kind));

        self::assertSame([$kind, 'Mine', []], [$read->kind, $read->name, $read->notes]);
        self::assertSame('The preset was made with a development build of Tabularr.', $read->toArray()['made_with']);
        self::assertSame(['name', 'description', 'config', 'notes', 'made_with', 'source'], array_keys($read->toArray()));
    }

    #[DataProvider('kinds')]
    public function testAFileThatNamesNoMakerOrNoVersionIsTaken(string $kind): void
    {
        $file = PresetFile::of($kind, 'Mine', self::CONFIGS[$kind]);
        unset($file['made_with'], $file['version']);

        $read = self::assertSucceeded(self::read($file));

        self::assertNull($read->maker);
        self::assertSame('', $read->toArray()['made_with']);
    }

    #[DataProvider('kinds')]
    public function testWhatAFileSaysMadeItChangesNoDecision(string $kind): void
    {
        $taken = self::assertSucceeded(self::read(PresetFile::of($kind, 'Mine', self::CONFIGS[$kind], '0.0.1')));
        foreach (['9998.0.0', 'dev', '"><b>'] as $maker) {
            $read = self::assertSucceeded(self::read(PresetFile::of($kind, 'Mine', self::CONFIGS[$kind], $maker)));
            self::assertSame([$taken->config, $taken->notes], [$read->config, $read->notes], $maker);
        }
        $broken = match ($kind) {
            'column' => [['key' => 'new.thing']],
            'filter' => ['rules' => [['field' => 'nope'] + self::RULE]],
            default => ['styles' => [['columns' => [['source' => 'new', 'field' => 'thing']]] + self::STYLE]],
        };
        foreach (['0.0.1', '9998.0.0', 'dev', null] as $maker) {
            self::assertTrue(self::read(PresetFile::of($kind, 'Mine', $broken, $maker))->isInvalidArgumentFailure());
        }
    }

    /** @return array<string, array{string, array<int|string, mixed>, list<string>}> */
    public static function keptWithNotes(): array
    {
        return [
            'an unknown column' => ['column', [['key' => 'file.filename'], ['key' => 'new.thing']], ['Column 2: “new.thing” is not a column this version knows. The column was left out.']],
            'an unknown format' => ['column', [['key' => 'file.filename', 'format' => 'glow']], [NameMark::fromStars('Column 1: “glow” is not a format this column takes. Its format is *Auto*.')]],
            'an unknown width' => ['column', [['key' => 'file.filename', 'width' => '3fr']], [NameMark::fromStars('Column 1: “3fr” is not a width this column takes. Its width is *Auto*.')]],
            'an unknown part of a column' => ['column', [['key' => 'file.filename', 'glow' => 2]], ['Column 1: “glow” is not a part of a column this version knows. It was left out.']],
            'a part that holds nothing' => ['column', [['key' => 'file.filename', 'glow' => false, 'a' => '', 'b' => null, 'c' => []]], []],
            'an unknown Also Show' => ['filter', ['rules' => [self::RULE], 'additional_files' => 'season'], [NameMark::fromStars('“season” is not an *Also Show* choice this version knows. *Also Show* was set to Only Matching Files.')]],
            'an unknown column of a style' => ['style', ['styles' => [['columns' => [['source' => 'file', 'field' => 'filename'], ['source' => 'new', 'field' => 'thing']]] + self::STYLE]], ['Style 1: “new.thing” is not a column this version knows. The column was left out.']],
            'an unknown part of a style' => ['style', ['styles' => [['glow' => 1, 'beam' => 1] + self::STYLE]], ['Style 1: “glow” and “beam” are not parts of a style this version knows. They were left out.']],
            'many unknown parts' => ['style', ['styles' => [['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1] + self::STYLE]], ['Style 1: “a”, “b”, “c”, and 2 more are not parts of a style this version knows. They were left out.']],
            'an unknown part of a decoration' => ['style', ['styles' => [['decoration' => ['textColor' => 'style-red', 'glow' => 1]] + self::STYLE]], ['Style 1: “glow” is not a part of a style’s decoration this version knows. It was left out.']],
            'an unknown part of Show As' => ['style', ['styles' => [['decoration' => ['display' => ['as' => 'bar', 'glow' => 1]]] + self::STYLE]], ['Style 1: “glow” is not a part of Show As this version knows. It was left out.']],
            'an unknown part of a style’s column' => ['style', ['styles' => [['columns' => [['source' => 'file', 'field' => 'filename', 'glow' => 1]]] + self::STYLE]], ['Style 1: “glow” is not a part of a style’s column this version knows. It was left out.']],
            'an unknown part of a style preset' => ['style', ['styles' => [self::STYLE], 'glow' => 1], ['“glow” is not a part of a style preset this version knows. It was left out.']],
            'an unknown style' => ['style', ['styles' => [self::STYLE, ['when' => [['field' => 'nope'] + self::RULE], 'id' => 't'] + self::STYLE]], ['Style 2, Only When: Rule 1: “file.nope” is not a field this version knows. The style was left out.']],
            'an unknown part of Only When' => ['style', ['styles' => [self::STYLE, ['when' => [['glow' => 1] + self::RULE], 'id' => 't'] + self::STYLE]], ['Style 2, Only When: Rule 1: “glow” is not a part of a rule this version knows. The style was left out.']],
        ];
    }

    /**
     * @param array<int|string, mixed> $config
     * @param list<string> $notes
     */
    #[DataProvider('keptWithNotes')]
    public function testAColumnOrAStyleGoesOnWithoutAPartAndNamesIt(string $kind, array $config, array $notes): void
    {
        $read = self::assertSucceeded(self::read(PresetFile::of($kind, 'Mine', $config)));

        self::assertSame($notes, $read->notes);
        self::assertStringNotContainsString('glow', (string) json_encode($read->config));
    }

    /** @return array<string, array{string, string|null, string}> */
    public static function refusals(): array
    {
        $file = static fn(string $kind, mixed $config, mixed $version = 1): string => (string) json_encode(['version' => $version, 'preset_type' => $kind, 'name' => 'Mine', 'config' => $config], JSON_PRESERVE_ZERO_FRACTION);

        return [
            'no JSON' => ['{', null, 'The preset could not be read. Its text is not valid JSON.'],
            'nothing' => ['', null, 'The preset could not be read. Its text is not valid JSON.'],
            'a text' => ['"x"', 'style', 'This file is not a style preset.'],
            'null' => ['null', null, 'This file is not a Media Table preset.'],
            'another kind' => [$file('tracks', []), null, 'This file is not a Media Table preset.'],
            'a kind the builder does not take' => [$file('filter', self::CONFIGS['filter']), 'column', 'This file is not a column preset.'],
            'a later version of the format' => [$file('style', self::CONFIGS['style'], 2), null, 'The preset is in format 2, and this version reads up to format 1.'],
            'no version' => [$file('style', self::CONFIGS['style'], 'x'), null, '“x” is not the version of a style preset.'],
            'version 0' => [$file('style', self::CONFIGS['style'], 0), null, '“0” is not the version of a style preset.'],
            'version 1.0' => [$file('style', self::CONFIGS['style'], 1.0), null, 'The version of a style preset is written as a whole number, 1, not as 1.0.'],
            'a column preset with no list' => [$file('column', ['columns' => []]), null, 'This file is not a column preset.'],
            'a filter with no rules list' => [$file('filter', [self::RULE]), null, 'This file is not a filter preset.'],
            'a style preset with no styles' => [$file('style', []), null, 'This file is not a style preset.'],
            'no config' => [$file('style', 'x'), null, 'This file is not a style preset.'],
            'an unknown rule' => [$file('filter', ['rules' => [self::RULE, ['field' => 'nope'] + self::RULE]]), null, 'Rule 2: “file.nope” is not a field this version knows.'],
            'an unknown part of a rule' => [$file('filter', ['rules' => [self::RULE, ['glow' => 1] + self::RULE]]), null, 'Rule 2: “glow” is not a part of a rule this version knows.'],
            'an unknown part of a filter' => [$file('filter', ['rules' => [self::RULE], 'glow' => 1]), null, '“glow” is not a part of a filter this version knows.'],
        ];
    }

    #[DataProvider('refusals')]
    public function testAFileThatCannotBeUsedIsRefused(string $json, ?string $kind, string $message): void
    {
        $read = self::reader()->read($json, $kind);

        self::assertTrue($read->isInvalidArgumentFailure());
        self::assertSame($message, $read->getMessage());
    }

    public function testARefusalOfALaterVersionsFileSaysSo(): void
    {
        $file = PresetFile::of('filter', 'Mine', ['rules' => [['field' => 'nope'] + self::RULE]], '9998.0.0');

        self::assertSame('The preset was made with a later version, Tabularr 9998.0.0. Rule 1: “file.nope” is not a field this version knows.', self::read($file)->getMessage());
        self::assertSame(
            'The preset was made with a later version, Tabularr 9998.0.0. The preset is in format 2, and this version reads up to format 1.',
            self::read(['version' => 2] + $file)->getMessage(),
        );
        self::assertSame('Rule 1: “file.nope” is not a field this version knows.', self::read(['made_with' => '0.0.1'] + $file)->getMessage());
    }

    public function testAByteOrderMarkIsLeftOut(): void
    {
        self::assertSucceeded(self::reader()->read("\xEF\xBB\xBF" . json_encode(PresetFile::of('column', 'Mine', self::CONFIGS['column']))));
    }

    /**
     * A text past the limit is refused by its size before it is decoded, and one at the limit is
     * read. A browser sends each line end of a form's text as CRLF, so the text is measured with LF
     * line ends, the size the builder's Import measured it at.
     */
    public function testATextPastTheLimitIsRefusedByItsSize(): void
    {
        $file = (string) json_encode(PresetFile::of('column', 'Mine', self::CONFIGS['column']), JSON_PRETTY_PRINT) . "\n";
        $atLimit = $file . str_repeat(' ', ImportLimit::MOST_BYTES - strlen($file));

        self::assertSucceeded(self::reader()->read($atLimit));
        self::assertSucceeded(self::reader()->read(str_replace("\n", "\r\n", $atLimit)));
        self::assertSame('The preset is 2.00 MB, and a preset takes at most 2.00 MB.', self::reader()->read($atLimit . ' ')->getMessage());
        self::assertSame('The preset is 25.00 MB, and a preset takes at most 2.00 MB.', self::reader()->read(str_repeat('[', 25 * 1024 * 1024))->getMessage());
    }

    private static function reader(): PresetFileReader
    {
        return new PresetFileReader(new PresetShapes(), null);
    }

    /**
     * @param array<string, mixed> $file
     * @return \App\Core\Models\Result<\App\MediaTable\Presets\ImportedPreset>
     */
    private static function read(array $file, ?string $kind = null): \App\Core\Models\Result
    {
        return self::reader()->read(json_encode($file, JSON_THROW_ON_ERROR), $kind);
    }
}
