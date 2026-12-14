<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Config\SettingsRegistry;
use App\Core\Utils\LanguageUtils;

/**
 * The one supplied language list, which the three language catalogs share and every
 * language picker reads.
 *
 * The order is the lowercase ISO 639-1 codes, then the languages with no ISO 639-1 code that
 * {@see LanguageUtils::unmappedLanguages()} names, such as `enm` Middle English, then `und`,
 * `mul` and `zxx`, then the regional tags. Labels come from {@see LanguageUtils} unchanged, and a regional tag reads
 * as {@see LanguageUtils::displayName()} names it.
 */
final class LanguageCatalog
{
    public function __construct(
        private readonly LanguageUtils $languageUtils,
    ) {}

    /** @return list<CatalogEntry> */
    public function entries(): array
    {
        $entries = $this->baseLanguages();
        foreach ($this->languageUtils->unmappedLanguages() as $code => $name) {
            $entries[] = new CatalogEntry($code, $name);
        }
        foreach ($this->languageUtils->specialCodes() as $code => $name) {
            $entries[] = new CatalogEntry($code, $name);
        }

        return [...$entries, ...$this->commonRegionalTags(), ...$this->namedRegionalTags()];
    }

    /**
     * The text a language picker writes for a language: its code as a track's Language field
     * shows it, a space, and its name, such as `yi Yiddish` and `pt-BR Portuguese (Brazil)`.
     * The Edit Tracks picker and the language list of Label in Edit Subtitles both write it.
     */
    public static function pickerLabel(string $code, string $name): string
    {
        return $code . ' ' . $name;
    }

    /**
     * The regional tags encoders use most, such as `en-US`, in the order
     * {@see LanguageUtils::getCommonRegionalTags()} gives them.
     *
     * @return list<CatalogEntry>
     */
    public function commonRegionalTags(): array
    {
        return array_map(
            fn(string $tag): CatalogEntry => new CatalogEntry($tag, $this->languageUtils->displayName($tag)),
            $this->languageUtils->getCommonRegionalTags(),
        );
    }

    /**
     * The languages a lowercase ISO 639-1 code names, in code order. A picker whose value
     * is normalized to ISO 639-1, such as a subtitle file name, offers only these.
     *
     * @return list<CatalogEntry>
     */
    public function baseLanguages(): array
    {
        $entries = [];
        foreach ($this->languageUtils->languages() as $iso2 => $language) {
            $code = strtolower($iso2);
            $label = $language['name'];
            $aliases = array_values(array_filter(
                $language['aliases'],
                static fn(string $alias): bool => $alias !== strtolower($label) && $alias !== $code,
            ));
            $entries[] = new CatalogEntry($code, $label, $aliases);
        }

        return $entries;
    }

    /**
     * The base languages sorted by name, for a select that lists names.
     *
     * @return list<CatalogEntry>
     */
    public function baseLanguagesByName(): array
    {
        $entries = $this->baseLanguages();
        usort($entries, static fn(CatalogEntry $a, CatalogEntry $b): int => strnatcasecmp($a->label, $b->label));

        return $entries;
    }

    /**
     * The languages an Edit Tracks recipe lists, sorted by name: the base languages and those with
     * no ISO 639-1 code, such as `enm` Middle English, because the recipe parser reads both.
     *
     * @return list<CatalogEntry>
     */
    public function recipeLanguagesByName(): array
    {
        $entries = $this->baseLanguages();
        foreach ($this->languageUtils->unmappedLanguages() as $code => $name) {
            $entries[] = new CatalogEntry($code, $name);
        }
        usort($entries, static fn(CatalogEntry $a, CatalogEntry $b): int => strnatcasecmp($a->label, $b->label));

        return $entries;
    }

    /**
     * The tags {@see SettingsRegistry::REGIONAL_LANGUAGE_NAMES} names that the common list
     * lacks, such as `zh-Hant`.
     *
     * @return list<CatalogEntry>
     */
    private function namedRegionalTags(): array
    {
        $common = array_map(strtolower(...), $this->languageUtils->getCommonRegionalTags());
        $entries = [];
        foreach (SettingsRegistry::REGIONAL_LANGUAGE_NAMES as $tag => $name) {
            if (!in_array(strtolower($tag), $common, true)) {
                $entries[] = new CatalogEntry($tag, $name);
            }
        }

        return $entries;
    }
}
