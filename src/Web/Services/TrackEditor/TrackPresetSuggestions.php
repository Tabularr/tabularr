<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\ResultHandler;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * The names and suggestions the Tracks Preset Builder's lists offer: the base languages of
 * the language catalog, and the languages and formats the library's tracks carry.
 *
 * A language is a lowercase ISO 639-1 code, which is what the recipe stores. A format is
 * the raw MediaInfo name the compiler compares, with the name the media table shows for it.
 *
 * @phpstan-type FormatOption array{value: string, label: string}
 * @phpstan-type Suggestions array{
 *     languages: array{audio: list<string>, text: list<string>},
 *     formats: array{audio: list<FormatOption>, text: list<FormatOption>}
 * }
 */
final class TrackPresetSuggestions
{
    /** The track types whose lists take suggestions, which are those with Tracks to Keep and Order. */
    private const array LIST_KINDS = ['audio', 'text'];

    public function __construct(
        private readonly TrackValueCountRepository $trackValues,
        private readonly LanguageCatalog           $languageCatalog,
        private readonly ResultHandler             $resultHandler,
    ) {}

    /**
     * The name of every language a recipe lists, by its lowercase ISO 639-1 code, or by its ISO
     * 639-2 code for a language that has none such as `enm`, sorted by name. The recipe parser
     * normalizes a language to that code.
     *
     * @return array<string, string>
     */
    public function languageNames(): array
    {
        $names = [];
        foreach ($this->languageCatalog->recipeLanguagesByName() as $entry) {
            $names[$entry->value] = $entry->label;
        }

        return $names;
    }

    /**
     * The languages a recipe lists sorted by name, with the aliases a search
     * finds them by. A language list's menu offers those the library lacks under "Not in the
     * library".
     *
     * @return list<array{value: string, label: string, aliases: list<string>}>
     */
    public function languageEntries(): array
    {
        return array_map(
            static fn(CatalogEntry $entry): array => $entry->toArray(),
            $this->languageCatalog->recipeLanguagesByName(),
        );
    }

    /**
     * The library's languages and formats per track type, most used first. A language the
     * language map does not know is left out, because the recipe parser refuses it. A failed
     * read is logged and leaves that list empty.
     *
     * @return Suggestions
     */
    public function library(): array
    {
        $languages = ['audio' => [], 'text' => []];
        $formats = ['audio' => [], 'text' => []];
        $known = $this->languageNames();
        foreach (self::LIST_KINDS as $kindName) {
            $kind = StreamKind::from($kindName);
            $read = $this->trackValues->languages($kind)->log($this->resultHandler, __METHOD__);
            if ($read->isSuccess()) {
                $languages[$kindName] = self::languageCodes($read->getValue(), $known);
            }
            $read = $this->trackValues->formats($kind)->log($this->resultHandler, __METHOD__);
            if ($read->isSuccess()) {
                $formats[$kindName] = array_map(
                    static fn(string $format): array => ['value' => $format, 'label' => self::formatLabel($kind, $format)],
                    $read->getValue(),
                );
            }
        }

        return ['languages' => $languages, 'formats' => $formats];
    }

    /** The name the media table shows for a raw MediaInfo format. */
    public static function formatLabel(StreamKind $kind, string $format): string
    {
        return MediaInfoDisplayLabels::label($kind->value, $format) ?? $format;
    }

    /**
     * Stored codes such as `EN`, lowercased, that the language map knows.
     *
     * @param list<string> $stored
     * @param array<string, string> $known
     * @return list<string>
     */
    private static function languageCodes(array $stored, array $known): array
    {
        $codes = [];
        foreach ($stored as $code) {
            $code = strtolower(trim($code));
            if (isset($known[$code]) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
