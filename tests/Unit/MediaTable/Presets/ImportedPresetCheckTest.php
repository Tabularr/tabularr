<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Utils\NameMark;
use App\MediaTable\Presets\ImportedPresetCheck;
use App\MediaTable\Presets\PresetLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers {@see ImportedPresetCheck}: what a builder may show of a pasted preset. */
final class ImportedPresetCheckTest extends TestCase
{
    use AssertsResults;

    private const array RULE = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x']];

    public function testAColumnPresetGoesOnWithoutTheColumnsThisVersionLacks(): void
    {
        $checked = self::assertSucceeded(ImportedPresetCheck::check('column', "Na\u{202E}me", [
            ['key' => 'file.filename', 'label' => "File\u{200B}", 'width' => ['x'], 'format' => '"><b>', 'junk' => 1], ['key' => 'new.thing'], 'junk',
        ]));

        self::assertSame('Name', $checked['name']);
        self::assertSame([['key' => 'file.filename', 'label' => 'File', 'format' => 'auto', 'width' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true]], $checked['config']);
        self::assertSame([
            'The preset name has characters that do not show. They were removed.',
            'Column 1 has characters in its name that do not show. They were removed.',
            NameMark::fromStars('Column 1: “"><b>” is not a format this column takes. Its format is *Auto*.'),
            'Column 1: “junk” is not a part of a column this version knows. It was left out.',
            'Column 2: “new.thing” is not a column this version knows. The column was left out.',
            'Column 3 is not a column. It was left out.',
        ], $checked['notes']);
    }

    public function testAFilterIsTakenWholeOrRefused(): void
    {
        $checked = self::assertSucceeded(ImportedPresetCheck::check('filter', 'F', ['rules' => [self::RULE], 'additional_files' => 'folder']));
        self::assertSame([['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x'], 'enabled' => true, 'connector' => 'and']], $checked['config']['rules']);
        self::assertSame('folder', $checked['config']['additional_files']);
        self::assertSame([], $checked['notes']);

        $refused = ImportedPresetCheck::check('filter', 'F', ['rules' => [self::RULE, ['field' => 'nope'] + self::RULE]]);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('Rule 2: “file.nope” is not a field this version knows.', $refused->getMessage());
    }

    public function testAStylePresetSaysWhatItLost(): void
    {
        $style = ['id' => 's', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_not_null', 'decoration' => ['fillColor' => 'x);--y:url(/z', 'textColor' => 'style-red']];
        $checked = self::assertSucceeded(ImportedPresetCheck::check('style', 'S', ['styles' => [$style]]));

        self::assertSame(['Style 1: “x);--y:url(/z” is not a color. Its fill color was removed.'], $checked['notes']);
        self::assertStringNotContainsString('url', json_encode($checked['config'], JSON_THROW_ON_ERROR));
        self::assertStringContainsString('style-red', json_encode($checked['config'], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string, array<int|string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'another kind' => ['rename', 'N', [], NameMark::fromStars('This file is not a *Media Table* preset.')],
            'a long name' => ['column', str_repeat('n', 100001), [['key' => 'file.filename']], 'A preset name takes at most 100 characters.'],
            'no columns' => ['column', 'N', [], 'The preset has no columns.'],
            'no known column' => ['column', 'N', [['key' => 'new.thing']], 'No column of this preset can be used. Column 1: “new.thing” is not a column this version knows.'],
            'a long label' => ['column', 'N', [['key' => 'file.filename', 'label' => str_repeat('l', 81)]], 'Column 1 has a name longer than 80 characters.'],
            'too many columns' => ['column', 'N', array_fill(0, 1001, ['key' => 'file.filename']), 'A preset takes at most 1,000 columns. This one has 1,001.'],
            'no rules' => ['filter', 'N', ['rules' => []], 'The filter has no rules.'],
            'no rule list' => ['filter', 'N', ['rules' => 'x'], 'The filter has no rules.'],
            'no styles' => ['style', 'N', ['styles' => []], 'The preset has no styles.'],
        ];
    }

    /** @param array<int|string, mixed> $config */
    #[DataProvider('refusals')]
    public function testAPresetThatCannotBeShownIsRefused(string $type, string $name, array $config, string $message): void
    {
        $checked = ImportedPresetCheck::check($type, $name, $config);

        self::assertTrue($checked->isInvalidArgumentFailure());
        self::assertSame($message, $checked->getMessage());
    }

    public function testAPresetAboveTheSizeLimitIsRefused(): void
    {
        $style = ['columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'eq', 'values' => array_fill(0, 10, str_repeat('v', PresetLimits::VALUE_LENGTH)), 'decoration' => []];

        self::assertSame('A preset takes at most 512 KB. This one is larger.', ImportedPresetCheck::check('style', 'S', ['styles' => array_fill(0, 110, $style)])->getMessage());
        self::assertTrue(ImportedPresetCheck::check('style', 'S', ['styles' => array_fill(0, 90, $style)])->isSuccess());
    }
}
