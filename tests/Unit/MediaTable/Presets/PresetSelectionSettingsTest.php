<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\MediaControlRegistry;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Holds portable selections across installations with different preset IDs. */
final class PresetSelectionSettingsTest extends TestCase
{
    use AssertsResults;

    private function key(string $control): string
    {
        $descriptor = MediaControlRegistry::descriptor($control);
        self::assertNotNull($descriptor);
        self::assertNotNull($descriptor['settingKey']);

        return $descriptor['settingKey'];
    }

    private function defaultKey(string $control): string
    {
        $descriptor = MediaControlRegistry::descriptor($control);
        self::assertNotNull($descriptor);
        self::assertNotNull($descriptor['gate']);

        return $descriptor['gate'];
    }

    private function repository(): UiPresetRepository
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::successWithArray([
            ['id' => 1, 'type' => 'column', 'name' => 'Shared'],
            ['id' => 2, 'type' => 'style', 'name' => 'Shared'],
            ['id' => 3, 'type' => 'style', 'name' => 'Neon'],
            ['id' => 4, 'type' => 'filter', 'name' => 'Shared'],
        ]));

        return $repo;
    }

    public function testSentinelsAndEmptyImportsDoNotReadPresetIdentities(): void
    {
        $repo = $this->createMock(UiPresetRepository::class);
        $repo->expects(self::never())->method('listPresetIdentities');
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        foreach (['', '__all__', '__none__'] as $sentinel) {
            self::assertTrue(PresetSelectionSettings::isWord($this->key('styles'), ' ' . $sentinel . ' '));
            self::assertSame(['value' => $sentinel, 'preset_names' => []], self::assertSucceeded($settings->toNames($this->key('styles'), ' ' . $sentinel . ' ')));
        }
        self::assertFalse(PresetSelectionSettings::isWord($this->key('styles'), '1'));
        self::assertFalse(PresetSelectionSettings::isWord($this->key('styles'), 'last_used'), 'A last-used setting has no Last Used.');
        foreach (['column_preset', 'filter_preset', 'styles'] as $control) {
            foreach ([$this->key($control), $this->defaultKey($control)] as $key) {
                self::assertTrue(PresetSelectionSettings::isTranslated($key));
                self::assertSame(['value' => null, 'missing' => []], self::assertSucceeded($settings->toLocalValue($key, [' '])));
            }
        }
        self::assertFalse(PresetSelectionSettings::isTranslated('unknown'));
        self::assertSame('', PresetSelectionSettings::sentinelFor('unknown'));
        self::assertNull(PresetSelectionSettings::defaultLabel('unknown'));
        self::assertFalse(PresetSelectionSettings::isWord('unknown', ''));
    }

    /** Each default takes the words its setting offers and no others, and they travel as they are. */
    public function testADefaultsOwnWordsDoNotReadPresetIdentities(): void
    {
        $repo = $this->createMock(UiPresetRepository::class);
        $repo->expects(self::never())->method('listPresetIdentities');
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        $words = [
            'column_preset' => ['last_used', '__none__'],
            'filter_preset' => ['last_used', '__none__'],
            'styles'        => ['last_used', '__none__', '__all__'],
        ];
        foreach ($words as $control => $ownWords) {
            $key = $this->defaultKey($control);
            foreach ($ownWords as $word) {
                self::assertSame(['value' => $word, 'preset_names' => []], self::assertSucceeded($settings->toNames($key, ' ' . $word . ' ')));
            }
        }
        self::assertFalse(PresetSelectionSettings::isWord($this->defaultKey('column_preset'), '__all__'));
        self::assertFalse(PresetSelectionSettings::isWord($this->defaultKey('filter_preset'), '__all__'));
        self::assertFalse(PresetSelectionSettings::isWord($this->defaultKey('styles'), ''));
    }

    public function testOnlyTheDefaultsHaveALabelAndNoneNamesTheLockedStylePreset(): void
    {
        $labels = ['column_preset' => 'Default Column Preset', 'filter_preset' => 'Default Filter Preset', 'styles' => 'Default Style Presets'];
        foreach ($labels as $control => $label) {
            self::assertSame($label, PresetSelectionSettings::defaultLabel($this->defaultKey($control)));
            self::assertNull(PresetSelectionSettings::defaultLabel($this->key($control)));
        }
        self::assertTrue(PresetSelectionSettings::isLockedStylePreset($this->key('styles'), ' default '));
        self::assertFalse(PresetSelectionSettings::isLockedStylePreset($this->key('column_preset'), 'Default'));
        self::assertFalse(PresetSelectionSettings::isLockedStylePreset($this->defaultKey('styles'), 'Default'));
        self::assertFalse(PresetSelectionSettings::isLockedStylePreset('unknown', 'Default'));
    }

    public function testAnIdListIsOnlyIds(): void
    {
        foreach (['1', ' 1 , 22 ', '1,', '007'] as $ids) {
            self::assertTrue(PresetSelectionSettings::isIdList($ids), $ids);
        }
        foreach (['', ',', 'last_used', '__all__', '1,x', '1.5', '-1'] as $other) {
            self::assertFalse(PresetSelectionSettings::isIdList($other), $other);
        }
    }

    /** A default resolves as a last-used setting does, and its presets that are gone are its None. */
    public function testADefaultTravelsByNameAndOneWhosePresetsAreGoneTravelsAsNone(): void
    {
        $settings = new PresetSelectionSettings($this->repository(), self::createStub(ResultHandler::class));
        self::assertSame(['value' => '__none__', 'preset_names' => ['Neon', 'Shared']], self::assertSucceeded($settings->toNames($this->defaultKey('styles'), '3,2,999')));
        self::assertSame(['value' => '__none__', 'preset_names' => ['Shared']], self::assertSucceeded($settings->toNames($this->defaultKey('column_preset'), '1')));
        self::assertSame(['value' => '__none__', 'preset_names' => []], self::assertSucceeded($settings->toNames($this->defaultKey('styles'), '999')));
        self::assertSame(['value' => '3', 'missing' => ['Gone', 'Lost']], self::assertSucceeded($settings->toLocalValue($this->defaultKey('styles'), ['Gone', 'Neon', 'Lost', 'Gone'])));
        self::assertSame(['value' => null, 'missing' => ['Neon']], self::assertSucceeded($settings->toLocalValue($this->defaultKey('filter_preset'), ['Neon'])));
    }

    /** A file edited by hand can name several presets for a setting that holds one. */
    public function testASettingThatHoldsOnePresetTakesOneName(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::successWithArray([
            ['id' => 5, 'type' => 'column', 'name' => 'A'],
            ['id' => 6, 'type' => 'column', 'name' => 'B'],
        ]));
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        self::assertSame(['value' => '6', 'missing' => []], self::assertSucceeded($settings->toLocalValue($this->defaultKey('column_preset'), ['B', 'A'])));
        self::assertSame(['value' => '6', 'missing' => []], self::assertSucceeded($settings->toLocalValue($this->key('column_preset'), ['B', 'A'])));
    }

    /** Names that differ only in a letter case SQLite does not fold are two presets, and neither stands for the other. */
    public function testAnExactNameWinsAndALooseNameTwoPresetsShareNamesNeither(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::successWithArray([
            ['id' => 5, 'type' => 'style', 'name' => 'Éclair'],
            ['id' => 6, 'type' => 'style', 'name' => 'éclair'],
            ['id' => 7, 'type' => 'style', 'name' => 'Flags'],
        ]));
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        self::assertSame(['value' => '6,5', 'missing' => ['ÉCLAIR']], self::assertSucceeded($settings->toLocalValue($this->defaultKey('styles'), ['éclair', 'Éclair', 'ÉCLAIR'])));
        self::assertSame(['value' => '7', 'missing' => []], self::assertSucceeded($settings->toLocalValue($this->defaultKey('styles'), ["Fl\u{200B}ags", 'FLAGS'])));
    }

    public function testNamesResolveOnlyWithinTheirPresetTypeAndKeepSelectionOrder(): void
    {
        $settings = new PresetSelectionSettings($this->repository(), self::createStub(ResultHandler::class));
        self::assertSame(['value' => '', 'preset_names' => ['Neon', 'Shared']], self::assertSucceeded(
            $settings->toNames($this->key('styles'), ' 3, ,unknown,1, 2,999 '),
        ));
        self::assertSame(['value' => '3,2', 'missing' => ['missing']], self::assertSucceeded($settings->toLocalValue($this->key('styles'), [' neon ', 'missing', '', 'SHARED'])));
        self::assertSame(['value' => '1', 'missing' => []], self::assertSucceeded($settings->toLocalValue($this->key('column_preset'), ['shared'])));
        self::assertSame(['value' => null, 'missing' => ['missing']], self::assertSucceeded($settings->toLocalValue($this->key('filter_preset'), ['missing'])));
        self::assertSame(['value' => '__none__', 'preset_names' => ['Shared']], self::assertSucceeded($settings->toNames($this->key('filter_preset'), '4')));
    }

    public function testIdentityReadFailuresReachBothTranslationCallers(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::databaseFailure('identity read failed'));
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        self::assertTrue($settings->toNames($this->key('styles'), '1')->isFailure());
        self::assertTrue($settings->toLocalValue($this->key('styles'), ['Neon'])->isFailure());
    }

    public function testUnicodeNamesAndZeroPaddedIdsResolveWithoutChangingSelectionOrder(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::successWithArray([
            ['id' => 7, 'type' => 'style', 'name' => 'ÉCLAIR'],
            ['id' => 8, 'type' => 'style', 'name' => 'étoile'],
        ]));
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        self::assertSame(['value' => '', 'preset_names' => ['ÉCLAIR', 'étoile']], self::assertSucceeded($settings->toNames($this->key('styles'), '007,008')));
        self::assertSame(['value' => '7,8', 'missing' => []], self::assertSucceeded($settings->toLocalValue($this->key('styles'), ['éclair', 'ÉTOILE'])));
        self::assertCount(7, PresetSelectionSettings::translatedKeys());
    }

    /** The Posters view's column preset travels by name, and the Titles preset that is gone as no preset. */
    public function testThePostersColumnPresetTravelsAsTheOthersDo(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('listPresetIdentities')->willReturn(Result::successWithArray([['id' => 7, 'type' => 'column', 'name' => 'Wide']]));
        $settings = new PresetSelectionSettings($repo, self::createStub(ResultHandler::class));
        $key = $this->key('posters_column_preset');

        self::assertSame(['value' => '', 'preset_names' => ['Wide']], self::assertSucceeded($settings->toNames($key, '7')));
        self::assertSame(['value' => '', 'preset_names' => []], self::assertSucceeded($settings->toNames($key, '__posters__')));
        self::assertSame(['value' => '7', 'missing' => []], self::assertSucceeded($settings->toLocalValue($key, ['Wide'])));
        self::assertFalse(PresetSelectionSettings::isWord('ui.default_column_preset', '__posters__'));
        self::assertFalse(PresetSelectionSettings::isWord($key, '__posters__'));
        self::assertNull(PresetSelectionSettings::defaultLabel($key));
    }

    /** A default names a preset by its id, and every word and odd spelling names none, as the page script reads it. */
    #[DataProvider('defaultValues')]
    public function testADefaultNamesAPresetOnlyByItsId(string $value, ?int $expected): void
    {
        self::assertSame($expected, PresetSelectionSettings::chosenPresetId($value));
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function defaultValues(): iterable
    {
        yield 'an id' => ['12', 12];
        yield 'an id with spaces' => [' 12 ', 12];
        yield 'last used' => ['last_used', null];
        yield 'no preset' => ['__none__', null];
        yield 'every preset' => ['__all__', null];
        yield 'the titles layout' => ['__posters__', null];
        yield 'empty' => ['', null];
        yield 'zero' => ['0', null];
        yield 'negative' => ['-3', null];
        yield 'a fraction' => ['1.5', null];
        yield 'a name' => ['Wide', null];
    }
}
