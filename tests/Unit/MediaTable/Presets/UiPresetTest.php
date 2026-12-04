<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\UiPreset;
use PHPUnit\Framework\TestCase;

final class UiPresetTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testFromRowWithColumnPreset(): void
    {
        $row = [
            'id'          => 3,
            'kind'        => 'column',
            'name'        => 'My Columns',
            'is_system'   => 0,
            'is_hidden'   => 0,
            'config_json' => '{"visible":["title","year"]}',
            'created_at'  => '2025-01-01 12:00:00',
            'updated_at'  => '2025-01-02 13:00:00',
        ];

        $preset = self::assertSucceeded(UiPreset::fromRow($row));

        $this->assertSame(3, $preset->id);
        $this->assertSame('column', $preset->type);
        $this->assertSame('My Columns', $preset->name);
        $this->assertFalse($preset->isSystem);
        $this->assertFalse($preset->isHidden);
        $this->assertSame(['visible' => ['title', 'year']], $preset->config);
        $this->assertSame('2025-01-01 12:00:00', $preset->createdAt);
        $this->assertSame('2025-01-02 13:00:00', $preset->updatedAt);
    }

    public function testFromRowWithFilterPreset(): void
    {
        $row = [
            'id'          => 5,
            'kind'        => 'filter',
            'name'        => 'My Filters',
            'is_system'   => '1',
            'is_hidden'   => '0',
            'config_json' => '[]',
            'created_at'  => '2025-01-01',
            'updated_at'  => '2025-01-01',
        ];

        $preset = self::assertSucceeded(UiPreset::fromRow($row));

        $this->assertSame(5, $preset->id);
        $this->assertSame('filter', $preset->type);
        $this->assertTrue($preset->isSystem);
        $this->assertSame([], $preset->config);
    }

    public function testFromRowWithSystemTrueFromIntegerOne(): void
    {
        $row = [
            'id'          => 1,
            'kind'        => 'column',
            'name'        => 'Default',
            'is_system'   => 1,
            'is_hidden'   => 0,
            'config_json' => '[{"key":"title"}]',
            'created_at'  => '',
            'updated_at'  => '',
        ];

        $preset = self::assertSucceeded(UiPreset::fromRow($row));

        $this->assertTrue($preset->isSystem);
        $this->assertSame('', $preset->createdAt);
        $this->assertSame('', $preset->updatedAt);
    }

    public function testFromRowWithNullColumns(): void
    {
        $row = [
            'id'          => 10,
            'kind'        => 'column',
            'name'        => 'Test',
            'is_system'   => null,
            'is_hidden'   => null,
            'config_json' => null,
            'created_at'  => null,
            'updated_at'  => null,
        ];

        $preset = self::assertSucceeded(UiPreset::fromRow($row));

        $this->assertFalse($preset->isSystem);
        $this->assertFalse($preset->isHidden);
        $this->assertSame([], $preset->config);
        $this->assertSame('', $preset->createdAt);
        $this->assertSame('', $preset->updatedAt);
    }

    public function testJsonSerializeForColumnPreset(): void
    {
        $preset = new UiPreset(
            id       : 3,
            type     : 'column',
            name     : 'My Columns',
            isSystem : false,
            isHidden : false,
            config   : ['visible' => ['title']],
            createdAt: '2025-01-01',
            updatedAt: '2025-01-02',
        );

        $json = $preset->jsonSerialize();

        $this->assertSame('3', $json['id']);
        $this->assertSame('column', $json['type']);
        $this->assertSame(false, $json['is_system']);
        $this->assertArrayNotHasKey('is_default', $json);
        $this->assertArrayHasKey('columns', $json);
        $this->assertArrayNotHasKey('rules', $json);
        /** @var array<string, mixed> $json */
        $this->assertSame(['visible' => ['title']], $json['columns']);
    }

    public function testJsonSerializeForFilterPreset(): void
    {
        $preset = new UiPreset(
            id       : 5,
            type     : 'filter',
            name     : 'My Filters',
            isSystem : true,
            isHidden : false,
            config   : ['rules' => [['field' => 'title', 'operator' => 'contains']], 'additional_files' => 'title'],
            createdAt: '',
            updatedAt: '',
        );

        $json = $preset->jsonSerialize();

        $this->assertSame('5', $json['id']);
        $this->assertSame([['field' => 'title', 'operator' => 'contains']], $json['rules']);
        $this->assertSame('title', $json['additional_files']);
        $this->assertArrayNotHasKey('columns', $json);
        $this->assertSame(AdditionalFiles::WholeTitle, $preset->additionalFiles());
    }

    /** A filter preset without a stored default opens in Matching files, and junk reads as no rules. */
    public function testAFilterPresetsDefaultIsMatchingFilesUnlessItNamesAMode(): void
    {
        $preset = new UiPreset(5, 'filter', 'Junk', false, false, ['rules' => 'nope', 'additional_files' => 'season'], '', '');

        $this->assertSame([], $preset->filterRules());
        $this->assertSame(AdditionalFiles::MatchingFiles, $preset->additionalFiles());
        $this->assertSame('', $preset->jsonSerialize()['additional_files']);
    }

    public function testJsonSerializeForStylePreset(): void
    {
        $preset = new UiPreset(
            id       : 8,
            type     : 'style',
            name     : 'My Styles',
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'styles' => []],
            createdAt: '',
            updatedAt: '',
        );

        $json = $preset->jsonSerialize();

        $this->assertSame('8', $json['id']);
        $this->assertSame('style', $json['type']);
        $this->assertArrayHasKey('styles', $json);
        $this->assertArrayNotHasKey('rules', $json);
        $this->assertArrayNotHasKey('columns', $json);
    }

    public function testJsonSerializeForRenamePresetExposesModeAndTemplate(): void
    {
        $preset = new UiPreset(
            id       : 4,
            type     : 'rename',
            name     : 'TRaSH Standard',
            isSystem : true,
            isHidden : false,
            config   : [
                'version' => 1,
                'mode' => 'template',
                'template' => '{Series Title}',
                'rules' => ['cleanup_collapse_spaces' => true],
            ],
            createdAt: '',
            updatedAt: '',
        );

        $json = $preset->jsonSerialize();

        $this->assertSame('template', $json['mode']);
        $this->assertSame('{Series Title}', $json['template']);
        $this->assertSame(['cleanup_collapse_spaces' => true], $json['rules']);
    }

    public function testJsonSerializeForRenamePresetOmitsAMissingMode(): void
    {
        $preset = new UiPreset(
            id       : 5,
            type     : 'rename',
            name     : 'Old',
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'rules' => ['find' => '.']],
            createdAt: '',
            updatedAt: '',
        );

        $json = $preset->jsonSerialize();

        $this->assertArrayNotHasKey('mode', $json);
        $this->assertSame(['find' => '.'], $json['rules']);
    }

    public function testStyleSerializationRetainsItsNameAndNonemptyStyles(): void
    {
        $preset = self::assertSucceeded(UiPreset::fromRow(['id' => 9, 'kind' => 'style', 'name' => 'Étoile',
            'config_json' => '{"styles":[{"id":"style-one"}]}']));
        self::assertSame(['id' => '9', 'type' => 'style', 'name' => 'Étoile', 'is_system' => false,
            'is_hidden' => false, 'description' => '', 'styles' => [['id' => 'style-one']]], $preset->jsonSerialize());
    }
}
