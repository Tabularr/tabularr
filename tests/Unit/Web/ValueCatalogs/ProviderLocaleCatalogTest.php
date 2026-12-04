<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Utils\LanguageUtils;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\CountryCatalog;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;
use PHPUnit\Framework\TestCase;

final class ProviderLocaleCatalogTest extends TestCase
{
    private ProviderLocaleCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new ProviderLocaleCatalog(new LanguageCatalog(new LanguageUtils()), new CountryCatalog());
    }

    public function testACommonTagIsNamedByItsLanguageAndCountry(): void
    {
        $labels = self::labels($this->catalog->commonLanguages());

        self::assertSame((new LanguageUtils())->getCommonRegionalTags(), array_keys($labels));
        self::assertSame('English (United States)', $labels['en-US']);
        self::assertSame('French (Canada)', $labels['fr-CA']);
        self::assertSame('Chinese (Taiwan)', $labels['zh-TW']);
    }

    public function testATagWithANameOfItsOwnKeepsIt(): void
    {
        $labels = self::labels($this->catalog->commonLanguages());

        self::assertSame('Spanish (Latin America)', $labels['es-419']);
        self::assertSame('Portuguese (Brazil)', $labels['pt-BR']);
    }

    public function testAllLanguagesAreBareCodesByName(): void
    {
        $labels = self::labels($this->catalog->allLanguages());

        self::assertSame('Afrikaans', array_values($labels)[0]);
        self::assertSame('English', $labels['en']);
        foreach (array_keys($labels) as $value) {
            self::assertMatchesRegularExpression('/^[a-z]{2}$/', (string) $value);
        }
    }

    public function testTheLanguagePickerListsTheCommonTagsThenEveryLanguage(): void
    {
        $choice = $this->catalog->languageChoice('en-us');

        self::assertSame('en-US', $choice['value'], 'a stored tag matches in any case');
        self::assertSame(['value' => 'en-US', 'label' => 'English (United States)', 'group' => 'Common'], $choice['options'][0]);
        $groups = array_values(array_unique(array_column($choice['options'], 'group')));
        self::assertSame(['Common', 'All Languages'], $groups);
    }

    public function testAStoredValueNoGroupHoldsLeadsTheListAsItself(): void
    {
        $choice = $this->catalog->languageChoice(' xx-YY ');

        self::assertSame('xx-YY', $choice['value']);
        self::assertSame(['value' => 'xx-YY', 'label' => 'xx-YY', 'group' => 'Current'], $choice['options'][0]);
    }

    public function testTheCountryPickerChoosesTheStoredCode(): void
    {
        $choice = $this->catalog->countryChoice('gb');

        self::assertSame('GB', $choice['value']);
        self::assertCount(249, $choice['options']);
        self::assertSame('', $this->catalog->countryChoice('')['value'], 'nothing stored chooses nothing');
    }

    public function testCountriesAreTheCountryCatalog(): void
    {
        self::assertEquals((new CountryCatalog())->entries(), $this->catalog->countries());
    }

    /**
     * @param list<CatalogEntry> $entries
     * @return array<string, string>
     */
    private static function labels(array $entries): array
    {
        $labels = [];
        foreach ($entries as $entry) {
            $labels[$entry->value] = $entry->label;
        }

        return $labels;
    }
}
