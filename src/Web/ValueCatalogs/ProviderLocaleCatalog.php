<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

/**
 * The choices of the Provider Language and Certification Country pickers on the Connections
 * settings page.
 *
 * A language is either a regional tag, such as `en-US` read as English (United States), or a
 * bare ISO 639-1 code, such as `fr`. Both are tags a metadata provider takes.
 */
final readonly class ProviderLocaleCatalog
{
    public function __construct(
        private LanguageCatalog $languages,
        private CountryCatalog $countries,
    ) {}

    /**
     * The Provider Language picker: the common tags, then every language.
     *
     * @return array{options: list<array{value: string, label: string, group: string}>, value: string}
     */
    public function languageChoice(string $stored): array
    {
        return self::choice(['Common' => $this->commonLanguages(), 'All Languages' => $this->allLanguages()], $stored);
    }

    /**
     * The Certification Country picker: every country.
     *
     * @return array{options: list<array{value: string, label: string, group: string}>, value: string}
     */
    public function countryChoice(string $stored): array
    {
        return self::choice(['Countries' => $this->countries()], $stored);
    }

    /**
     * The regional tags most libraries use, each named by its language and country.
     *
     * @return list<CatalogEntry>
     */
    public function commonLanguages(): array
    {
        $names = [];
        foreach ($this->languages->baseLanguages() as $entry) {
            $names[$entry->value] = $entry->label;
        }

        $entries = [];
        foreach ($this->languages->commonRegionalTags() as $entry) {
            [$language, $region] = array_pad(explode('-', $entry->value, 2), 2, '');
            $country = $this->countries->name($region);
            $label = str_contains($entry->label, '(') || $country === null
                ? $entry->label
                : ($names[strtolower($language)] ?? $entry->label) . ' (' . $country . ')';
            $entries[] = new CatalogEntry($entry->value, $label);
        }

        return $entries;
    }

    /**
     * Every language by itself, sorted by name.
     *
     * @return list<CatalogEntry>
     */
    public function allLanguages(): array
    {
        return array_map(
            static fn(CatalogEntry $entry): CatalogEntry => new CatalogEntry($entry->value, $entry->label),
            $this->languages->baseLanguagesByName(),
        );
    }

    /**
     * Every country, sorted by name.
     *
     * @return list<CatalogEntry>
     */
    public function countries(): array
    {
        return $this->countries->entries();
    }

    /** Whether a value is a language tag a provider takes: one the picker offers, or one of its shape. */
    public function isLanguage(string $value): bool
    {
        return in_array($value, array_column($this->languageChoice('')['options'], 'value'), true) || preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $value) === 1;
    }

    /** Whether a value is a country the picker offers. */
    public function isCountry(string $value): bool
    {
        return in_array($value, array_column($this->countryChoice('')['options'], 'value'), true);
    }

    /**
     * A picker's options in groups, with the stored value matched in any case. A stored value
     * no group holds leads the list as itself, so the picker never shows a value it would not
     * save.
     *
     * @param array<string, list<CatalogEntry>> $groups Group heading to its entries.
     * @return array{options: list<array{value: string, label: string, group: string}>, value: string}
     */
    private static function choice(array $groups, string $stored): array
    {
        $stored = trim($stored);
        $options = [];
        $value = '';
        foreach ($groups as $group => $entries) {
            foreach ($entries as $entry) {
                $options[] = ['value' => $entry->value, 'label' => $entry->label, 'group' => $group];
                if ($value === '' && strcasecmp($entry->value, $stored) === 0) {
                    $value = $entry->value;
                }
            }
        }
        if ($value === '' && $stored !== '') {
            $value = $stored;
            array_unshift($options, ['value' => $stored, 'label' => $stored, 'group' => 'Current']);
        }

        return ['options' => $options, 'value' => $value];
    }
}
