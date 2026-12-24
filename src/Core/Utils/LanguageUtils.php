<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\SettingsRegistry;
use App\Core\ScriptTaskApi;

#[ScriptTaskApi('Language codes and names.')]
class LanguageUtils
{
    /**
     * Canonical language list used across MediaInfo parsing and ARR conversions.
     *
     * @var array<string, array{name: string, aliases: array<int, string>}>
     */
    private const array LANGUAGE_MAP = [
        'AF' => ['name' => 'Afrikaans', 'aliases' => ['afrikaans', 'afr']],
        'AM' => ['name' => 'Amharic', 'aliases' => ['amharic', 'amh']],
        'AR' => ['name' => 'Arabic', 'aliases' => ['arabic', 'ara']],
        'AZ' => ['name' => 'Azerbaijani', 'aliases' => ['azerbaijani', 'aze']],
        'BE' => ['name' => 'Belarusian', 'aliases' => ['belarusian', 'bel']],
        'BG' => ['name' => 'Bulgarian', 'aliases' => ['bulgarian', 'bul']],
        'BM' => ['name' => 'Bambara', 'aliases' => ['bambara', 'bam']],
        'BN' => ['name' => 'Bengali', 'aliases' => ['bengali', 'ben', 'bangla']],
        'BO' => ['name' => 'Tibetan', 'aliases' => ['tibetan', 'bod', 'tib']],
        'BR' => ['name' => 'Breton', 'aliases' => ['breton', 'bre']],
        'BS' => ['name' => 'Bosnian', 'aliases' => ['bosnian', 'bos']],
        'CA' => ['name' => 'Catalan', 'aliases' => ['catalan', 'cat']],
        'CS' => ['name' => 'Czech', 'aliases' => ['czech', 'ces', 'cze']],
        'CY' => ['name' => 'Welsh', 'aliases' => ['welsh', 'cym', 'wel']],
        'DA' => ['name' => 'Danish', 'aliases' => ['danish', 'dan']],
        'DE' => ['name' => 'German', 'aliases' => ['german', 'deu', 'ger']],
        'DZ' => ['name' => 'Dzongkha', 'aliases' => ['dzongkha', 'dzo']],
        'EL' => ['name' => 'Greek', 'aliases' => ['greek', 'ell', 'gre']],
        'EN' => ['name' => 'English', 'aliases' => ['english', 'eng']],
        'EO' => ['name' => 'Esperanto', 'aliases' => ['esperanto', 'epo']],
        'ES' => ['name' => 'Spanish', 'aliases' => ['spanish', 'spa', 'spanish (latino)', 'latino spanish']],
        'ET' => ['name' => 'Estonian', 'aliases' => ['estonian', 'est']],
        'EU' => ['name' => 'Basque', 'aliases' => ['basque', 'eus', 'baq']],
        'FA' => ['name' => 'Persian', 'aliases' => ['persian', 'farsi', 'fas', 'per']],
        'FF' => ['name' => 'Fulah', 'aliases' => ['fulah', 'ful', 'fula', 'fulani']],
        'FI' => ['name' => 'Finnish', 'aliases' => ['finnish', 'fin']],
        'FO' => ['name' => 'Faroese', 'aliases' => ['faroese', 'fao']],
        'FR' => ['name' => 'French', 'aliases' => ['french', 'fra', 'fre']],
        'GA' => ['name' => 'Irish', 'aliases' => ['irish', 'gle']],
        'GL' => ['name' => 'Galician', 'aliases' => ['galician', 'glg']],
        'GU' => ['name' => 'Gujarati', 'aliases' => ['gujarati', 'guj']],
        'HE' => ['name' => 'Hebrew', 'aliases' => ['hebrew', 'heb']],
        'HI' => ['name' => 'Hindi', 'aliases' => ['hindi', 'hin']],
        'HR' => ['name' => 'Croatian', 'aliases' => ['croatian', 'hrv']],
        'HT' => ['name' => 'Haitian Creole', 'aliases' => ['haitian creole', 'haitian', 'hat']],
        'HU' => ['name' => 'Hungarian', 'aliases' => ['hungarian', 'hun']],
        'HY' => ['name' => 'Armenian', 'aliases' => ['armenian', 'hye', 'arm']],
        'ID' => ['name' => 'Indonesian', 'aliases' => ['indonesian', 'ind', 'bahasa indonesia']],
        'IS' => ['name' => 'Icelandic', 'aliases' => ['icelandic', 'isl', 'ice']],
        'IT' => ['name' => 'Italian', 'aliases' => ['italian', 'ita']],
        'JA' => ['name' => 'Japanese', 'aliases' => ['japanese', 'jpn']],
        'KA' => ['name' => 'Georgian', 'aliases' => ['georgian', 'kat', 'geo']],
        'KG' => ['name' => 'Kongo', 'aliases' => ['kongo', 'kon', 'kikongo']],
        'KK' => ['name' => 'Kazakh', 'aliases' => ['kazakh', 'kaz']],
        'KM' => ['name' => 'Khmer', 'aliases' => ['khmer', 'khm']],
        'KN' => ['name' => 'Kannada', 'aliases' => ['kannada', 'kan']],
        'KO' => ['name' => 'Korean', 'aliases' => ['korean', 'kor']],
        'KU' => ['name' => 'Kurdish', 'aliases' => ['kurdish', 'kur']],
        'KY' => ['name' => 'Kyrgyz', 'aliases' => ['kyrgyz', 'kir']],
        'LA' => ['name' => 'Latin', 'aliases' => ['latin', 'lat']],
        'LB' => ['name' => 'Luxembourgish', 'aliases' => ['luxembourgish', 'ltz']],
        'LO' => ['name' => 'Lao', 'aliases' => ['lao', 'lao language']],
        'LT' => ['name' => 'Lithuanian', 'aliases' => ['lithuanian', 'lit']],
        'LV' => ['name' => 'Latvian', 'aliases' => ['latvian', 'lav']],
        'MI' => ['name' => 'Maori', 'aliases' => ['maori', 'mri', 'mao', 'te reo maori']],
        'MK' => ['name' => 'Macedonian', 'aliases' => ['macedonian', 'mkd', 'mac']],
        'ML' => ['name' => 'Malayalam', 'aliases' => ['malayalam', 'mal']],
        'MN' => ['name' => 'Mongolian', 'aliases' => ['mongolian', 'mon']],
        'MR' => ['name' => 'Marathi', 'aliases' => ['marathi', 'mar']],
        'MS' => ['name' => 'Malay', 'aliases' => ['malay', 'msa', 'may']],
        'MT' => ['name' => 'Maltese', 'aliases' => ['maltese', 'mlt']],
        'MY' => ['name' => 'Burmese', 'aliases' => ['burmese', 'myanmar', 'mya', 'bur']],
        'NB' => ['name' => 'Norwegian Bokmål', 'aliases' => ['norwegian bokmål', 'norwegian bokmal', 'bokmål', 'bokmal', 'nob']],
        'NE' => ['name' => 'Nepali', 'aliases' => ['nepali', 'nep']],
        'NL' => ['name' => 'Dutch', 'aliases' => ['dutch', 'nld', 'dut', 'flemish']],
        'NN' => ['name' => 'Norwegian Nynorsk', 'aliases' => ['norwegian nynorsk', 'nynorsk', 'nno']],
        'NO' => ['name' => 'Norwegian', 'aliases' => ['norwegian', 'nor']],
        'OS' => ['name' => 'Ossetian', 'aliases' => ['ossetian', 'ossetic', 'oss']],
        'PA' => ['name' => 'Punjabi', 'aliases' => ['punjabi', 'pan']],
        'PL' => ['name' => 'Polish', 'aliases' => ['polish', 'pol']],
        'PS' => ['name' => 'Pashto', 'aliases' => ['pashto', 'pushto', 'pus']],
        'PT' => ['name' => 'Portuguese', 'aliases' => ['portuguese', 'por', 'pob', 'pt-br', 'pt_br', 'portuguese (brazil)', 'portuguese-brazil']],
        'RM' => ['name' => 'Romansh', 'aliases' => ['romansh', 'roh']],
        'RO' => ['name' => 'Romanian', 'aliases' => ['romanian', 'ron', 'rum']],
        'RU' => ['name' => 'Russian', 'aliases' => ['russian', 'rus']],
        'SA' => ['name' => 'Sanskrit', 'aliases' => ['sanskrit', 'san']],
        'SE' => ['name' => 'Northern Sami', 'aliases' => ['northern sami', 'sme']],
        'SI' => ['name' => 'Sinhala', 'aliases' => ['sinhala', 'sin', 'sinhalese']],
        'SK' => ['name' => 'Slovak', 'aliases' => ['slovak', 'slk', 'slo']],
        'SL' => ['name' => 'Slovenian', 'aliases' => ['slovenian', 'slv']],
        'SM' => ['name' => 'Samoan', 'aliases' => ['samoan', 'smo']],
        'SQ' => ['name' => 'Albanian', 'aliases' => ['albanian', 'sqi', 'alb']],
        'SR' => ['name' => 'Serbian', 'aliases' => ['serbian', 'srp']],
        'ST' => ['name' => 'Southern Sotho', 'aliases' => ['southern sotho', 'sesotho', 'sotho', 'sot']],
        'SU' => ['name' => 'Sundanese', 'aliases' => ['sundanese', 'sun']],
        'SV' => ['name' => 'Swedish', 'aliases' => ['swedish', 'swe']],
        'SW' => ['name' => 'Swahili', 'aliases' => ['swahili', 'swa']],
        'TA' => ['name' => 'Tamil', 'aliases' => ['tamil', 'tam']],
        'TE' => ['name' => 'Telugu', 'aliases' => ['telugu', 'tel']],
        'TG' => ['name' => 'Tajik', 'aliases' => ['tajik', 'tgk']],
        'TH' => ['name' => 'Thai', 'aliases' => ['thai', 'tha']],
        'TL' => ['name' => 'Tagalog', 'aliases' => ['tagalog', 'tgl', 'tl', 'fil']],
        'TR' => ['name' => 'Turkish', 'aliases' => ['turkish', 'tur']],
        'UK' => ['name' => 'Ukrainian', 'aliases' => ['ukrainian', 'ukr']],
        'UR' => ['name' => 'Urdu', 'aliases' => ['urdu', 'urd']],
        'UZ' => ['name' => 'Uzbek', 'aliases' => ['uzbek', 'uzb']],
        'VI' => ['name' => 'Vietnamese', 'aliases' => ['vietnamese', 'vie']],
        'WO' => ['name' => 'Wolof', 'aliases' => ['wolof', 'wol']],
        'XH' => ['name' => 'Xhosa', 'aliases' => ['xhosa', 'xho']],
        'YI' => ['name' => 'Yiddish', 'aliases' => ['yiddish', 'yid']],
        'YO' => ['name' => 'Yoruba', 'aliases' => ['yoruba', 'yor']],
        'ZH' => ['name' => 'Chinese', 'aliases' => ['chinese', 'zho', 'chi', 'yue', 'zhtw', 'cmn']],
        'ZU' => ['name' => 'Zulu', 'aliases' => ['zulu', 'zul']],
    ];

    /**
     * Common BCP-47 region and variant tags that encoders and uploaders use and that have
     * no full name in {@see LANGUAGE_MAP}. They are offered verbatim as an addendum in the
     * Edit Tracks language picker, so a user can select "en-US" without typing it. They are
     * ordered roughly by prevalence.
     *
     * @var list<string>
     */
    private const array COMMON_REGIONAL_TAGS = [
        'en-US', 'en-GB', 'es-ES', 'es-MX', 'es-419', 'pt-BR', 'pt-PT',
        'fr-FR', 'fr-CA', 'de-DE', 'it-IT', 'nl-NL', 'nl-BE', 'ru-RU',
        'ja-JP', 'ko-KR', 'zh-CN', 'zh-TW', 'zh-HK', 'sv-SE', 'nb-NO',
    ];

    /** The name of the region of each tag in {@see COMMON_REGIONAL_TAGS}, by its region subtag. */
    private const array REGION_NAMES = [
        'US' => 'United States', 'GB' => 'United Kingdom', 'ES' => 'Spain', 'MX' => 'Mexico', '419' => 'Latin America',
        'BR' => 'Brazil', 'PT' => 'Portugal', 'FR' => 'France', 'CA' => 'Canada', 'DE' => 'Germany', 'IT' => 'Italy',
        'NL' => 'Netherlands', 'BE' => 'Belgium', 'RU' => 'Russia', 'JP' => 'Japan', 'KR' => 'South Korea', 'CN' => 'China',
        'TW' => 'Taiwan', 'HK' => 'Hong Kong', 'SE' => 'Sweden', 'NO' => 'Norway',
    ];

    /** The tags that name a language or a variety of their own, which {@see normalizeToIso2()} reduces to a wider one. */
    private const array OWN_TAGS = ['yue' => 'yue', 'cmn' => 'cmn', 'pob' => 'pt-br', 'zhtw' => 'zh-tw'];

    /**
     * The codes of {@see LANGUAGE_MAP} that a file name does not name a language with, because each
     * is a word that titles hold, as `Black.Ice.srt` holds `ice`. A track's own tag still counts.
     */
    private const array FILE_NAME_WORDS = ['ice'];

    /**
     * The tags Tabularr learned to read after it had stored tracks that carry them, by the uppercase
     * ISO 639-1 code each one names. Such a track has no normalized language on record until its
     * file is read again.
     */
    private const array TAGS_STORED_UNREAD = ['ice' => 'IS', 'fao' => 'FO', 'ltz' => 'LB', 'pus' => 'PS'];

    /**
     * The language each written form of it belongs to, by lowercase ISO 639-1 code. Files are mostly
     * tagged with the form, as a Norwegian film's tracks are tagged `nb`, and titles with the language.
     */
    private const array WRITTEN_FORMS = ['nb' => 'no', 'nn' => 'no'];

    /**
     * ISO 639-2 codes that name no language, with their names. They are offered by the
     * language catalog and stay out of {@see LANGUAGE_MAP}, so {@see normalizeToIso2()}
     * never answers one.
     *
     * @var array<string, string>
     */
    private const array SPECIAL_CODES = [
        'und' => 'Undetermined',
        'mul' => 'Multiple languages',
        'zxx' => 'No linguistic content',
    ];

    /**
     * ISO 639-2 codes of languages that have no ISO 639-1 code, with their names. They are named
     * and offered by the language catalog, and stay out of {@see LANGUAGE_MAP}, so
     * {@see normalizeToIso2()} never reads one as a wider language. Some release writers tag
     * English tracks `enm`, the code of Middle English, and Tabularr keeps that tag as written and
     * never reads it as `en`, so a filter, a column, or a rule on English never matches it and
     * every default that keeps English lists `enm` beside `en`.
     *
     * @var array<string, string>
     */
    private const array UNMAPPED_LANGUAGES = [
        self::ENGLISH_BESIDE => 'Middle English',
    ];

    /** The code of Middle English, which every default that keeps English lists beside `en`. */
    private const string ENGLISH_BESIDE = 'enm';

    /**
     * The metadata providers' original-language codes that the map would read otherwise, with
     * the name each stands for. TMDB's `cn` and TheTVDB's `yue` are Cantonese, which the map
     * folds into Chinese, `sh` is the retired Serbo-Croatian code, and `xx` means no language.
     *
     * @var array<string, string|null>
     */
    private const array PROVIDER_LANGUAGE_CODES = [
        'cn'  => 'Cantonese',
        'sh'  => 'Serbo-Croatian',
        'xx'  => null,
        'yue' => 'Cantonese',
    ];

    public function normalizeToIso2(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $value = trim($input);
        if ($value === '') {
            return null;
        }

        $normalized = strtolower($value);
        $normalized = str_replace(['_', '.'], '-', $normalized);
        $normalized = preg_replace('/\s*-\s*/', '-', (string) $normalized);
        $normalized = preg_replace('/\s+/', ' ', (string) $normalized);
        $normalized = preg_replace('/-+/', '-', (string) $normalized);
        if ($normalized === null) {
            return null;
        }

        $normalized = trim($normalized, " -");
        if ($normalized === '') {
            return null;
        }

        $directMatch = $this->matchIso2FromMap($normalized);
        if ($directMatch !== null) {
            return $directMatch;
        }

        $primarySubtag = $this->extractPrimaryLanguageSubtag($normalized);
        if ($primarySubtag !== null) {
            $primaryMatch = $this->matchIso2FromMap($primarySubtag);
            if ($primaryMatch !== null) {
                return $primaryMatch;
            }

            if (preg_match('/^[a-z]{2}$/', $primarySubtag) === 1) {
                return strtoupper($primarySubtag);
            }
        }

        if (preg_match('/^[a-z]{2}$/', $normalized) === 1) {
            return strtoupper($normalized);
        }

        return null;
    }

    public function getIso2FromName(?string $name): ?string
    {
        return $this->normalizeToIso2($name);
    }

    public function getNameFromIso2(?string $iso2): ?string
    {
        $normalized = $this->normalizeToIso2($iso2);
        if ($normalized === null) {
            return null;
        }

        return self::LANGUAGE_MAP[$normalized]['name'] ?? null;
    }

    /**
     * The language name a metadata provider's original-language code stands for, or null for
     * a code that names no language.
     *
     * TMDB answers ISO 639-1 and TheTVDB ISO 639-2, such as `tl` and `tgl` for Tagalog. The codes
     * {@see PROVIDER_LANGUAGE_CODES} holds read from there, and every other through
     * {@see getNameFromIso2()}, which knows both forms.
     */
    public function nameFromProviderCode(?string $code): ?string
    {
        $key = strtolower(trim((string) $code));
        if (array_key_exists($key, self::PROVIDER_LANGUAGE_CODES)) {
            return self::PROVIDER_LANGUAGE_CODES[$key];
        }

        return $this->getNameFromIso2($key);
    }

    /**
     * The three-letter ISO 639-2 code of a two-letter one, such as `fra` for `fr`, or null
     * when the map does not know the code. An MP4 stores a track's language only as three
     * letters, so ffmpeg drops a two-letter one there.
     */
    public function iso639Code(?string $iso2): ?string
    {
        $language = self::LANGUAGE_MAP[strtoupper(trim((string) $iso2))] ?? null;
        if ($language === null) {
            return null;
        }
        foreach ($language['aliases'] as $alias) {
            if (preg_match('/^[a-z]{3}$/', $alias) === 1) {
                return $alias;
            }
        }

        return null;
    }

    /**
     * The three letters an MP4 holds for a language, such as `eng` for `en` and `por` for `pt-BR`,
     * or null when the tag names no known language. A region and a script are lost. A
     * three-letter code stays as it is, apart from `pob`, which no standard has.
     */
    public function mp4Code(string $language): ?string
    {
        $primary = preg_split('/[-_]/', strtolower(trim($language)), 2)[0] ?? '';
        if (preg_match('/^[a-z]{3}$/', $primary) === 1 && $primary !== 'pob') {
            return $primary;
        }

        return $this->iso639Code($this->normalizeToIso2($language));
    }

    /**
     * @return array<string, string>
     */
    public function getIso2ToNameMap(): array
    {
        $result = [];

        foreach (self::LANGUAGE_MAP as $iso2 => $language) {
            $result[$iso2] = $language['name'];
        }

        return $result;
    }

    /**
     * Every language the map knows, by uppercase ISO 639-1 code, with its name and the
     * aliases {@see normalizeToIso2()} accepts for it.
     *
     * @return array<string, array{name: string, aliases: array<int, string>}>
     */
    public function languages(): array
    {
        return self::LANGUAGE_MAP;
    }

    /**
     * The ISO 639-2 codes that name no language, `und`, `mul` and `zxx`, with their names.
     *
     * @return array<string, string>
     */
    public function specialCodes(): array
    {
        return self::SPECIAL_CODES;
    }

    /**
     * The languages {@see UNMAPPED_LANGUAGES} holds, such as `enm` with Middle English.
     *
     * @return array<string, string>
     */
    public function unmappedLanguages(): array
    {
        return self::UNMAPPED_LANGUAGES;
    }

    /**
     * The code of a language {@see UNMAPPED_LANGUAGES} holds that a value names by its code or its
     * name, such as `enm` for `ENM` and for `Middle English`, or null for any other value.
     */
    public function unmappedLanguageCode(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        if (isset(self::UNMAPPED_LANGUAGES[$value])) {
            return $value;
        }
        $code = array_search($value, array_map(strtolower(...), self::UNMAPPED_LANGUAGES), true);

        return is_string($code) ? $code : null;
    }

    /** The name of a language {@see UNMAPPED_LANGUAGES} holds, such as Middle English for `enm`, or null. */
    public function unmappedLanguageName(?string $value): ?string
    {
        $code = $this->unmappedLanguageCode($value);

        return $code === null ? null : self::UNMAPPED_LANGUAGES[$code];
    }

    /**
     * Curated BCP-47 regional tags, such as en-US and pt-BR, offered verbatim in the Edit
     * Tracks language picker, for encoders that specify that detail.
     *
     * @return list<string>
     */
    public function getCommonRegionalTags(): array
    {
        return self::COMMON_REGIONAL_TAGS;
    }

    /**
     * The name of every regional tag the Edit Tracks language picker offers, which its Language
     * field and its Select bar show too: each common regional tag as its language with its region,
     * such as `English (United States)` for en-US, and each tag of
     * {@see SettingsRegistry::REGIONAL_LANGUAGE_NAMES} as that list names it. The keys keep the
     * tags' own casing. A track title's `{language_name}` writes these names too, through
     * {@see trackTitleNameMap()}, but {@see displayName()} still names en-US `English`, because a
     * report says the language alone.
     *
     * @return array<string, string>
     */
    public function regionalTagNames(): array
    {
        $names = [];
        foreach (self::COMMON_REGIONAL_TAGS as $tag) {
            [$language, $region] = explode('-', $tag, 2) + [1 => ''];
            $names[$tag] = $this->displayName($language) . ' (' . (self::REGION_NAMES[$region] ?? $region) . ')';
        }
        foreach (SettingsRegistry::REGIONAL_LANGUAGE_NAMES as $tag => $name) {
            $names[$tag] = $name;
        }

        return $names;
    }

    /**
     * The whole tag of a track language in one comparable form, or null when it names no known
     * language. Its script and region stay, so `pt-BR` and `pt-PT` differ while `jpn`, `ja`, and
     * `Japanese` are equal. {@see normalizeToIso2()} reduces each to the language alone.
     */
    public function wholeTag(?string $value): ?string
    {
        $tag = str_replace('_', '-', strtolower(trim((string) $value)));
        $tag = self::OWN_TAGS[$tag] ?? $tag;
        $normalized = $this->normalizeToIso2($tag);
        if ($normalized === null) {
            return null;
        }
        [$language, $rest] = explode('-', $tag, 2) + [1 => ''];
        $language = in_array($language, self::OWN_TAGS, true) ? $language : strtolower($normalized);
        if (preg_match('/^[a-z0-9]{2,8}(?:-[a-z0-9]{1,8})*$/', $rest) !== 1) {
            return $language;
        }

        return $language . '-' . $rest;
    }

    /**
     * The written forms a language holds, such as `nb` and `nn` for `no`, by lowercase ISO 639-1
     * code. A form holds none, because Bokmål is not Nynorsk.
     *
     * @return list<string>
     */
    public function writtenFormsOf(string $code): array
    {
        return array_map(strval(...), array_keys(self::WRITTEN_FORMS, strtolower($code), true));
    }

    /**
     * The tags that a track stored before Tabularr read them may carry with no normalized language,
     * such as `ice` for `IS`, so a search asks for the tag itself too.
     *
     * @param string $iso2 an uppercase ISO 639-1 code
     * @return list<string>
     */
    public function tagsStoredUnreadFor(string $iso2): array
    {
        return array_map(strval(...), array_keys(self::TAGS_STORED_UNREAD, $iso2, true));
    }

    /** Whether a part of a file name is a word of its title although a track's tag spelled so names a language. */
    public static function isFileNameWord(string $segment): bool
    {
        return in_array(strtolower(trim($segment)), self::FILE_NAME_WORDS, true);
    }

    /** The language a lowercase code is a written form of, such as `no` for `nb`, or the code itself. */
    public function wholeLanguageOf(string $code): string
    {
        return self::WRITTEN_FORMS[$code] ?? $code;
    }

    /**
     * The other tags that {@see wholeTag()} reads as a lowercase regional tag, such as `pob` for
     * `pt-br` and `zhtw` for `zh-tw`.
     *
     * @return list<string>
     */
    public function otherTagsFor(string $regionalTag): array
    {
        return array_values(array_filter(
            array_map(strval(...), array_keys(self::OWN_TAGS, $regionalTag, true)),
            static fn(string $tag): bool => $tag !== $regionalTag,
        ));
    }

    /**
     * The codes of a run's language list as a sentence names them, which is the list without
     * `enm` when an English code stands in it too. The English default lists `enm` beside `en`
     * for the English tracks some release writers tag with the code of Middle English, so a
     * sentence names that list English, as in "the run works on English tracks", while a list
     * with Middle English and no English keeps it, as in "the run works on Middle English tracks".
     *
     * @param list<string> $codes
     * @return list<string>
     */
    public function listedLanguages(array $codes): array
    {
        $english = array_any($codes, fn(string $code): bool => strcasecmp($this->normalizeToIso2($code) ?? '', 'en') === 0);

        return $english
            ? array_values(array_filter($codes, static fn(string $code): bool => strtolower(trim($code)) !== self::ENGLISH_BESIDE))
            : $codes;
    }

    /**
     * A language's name as a sentence that lists a run's languages writes it, as in "the run works
     * only on English or undetermined tracks". It is the name {@see displayName()} gives, or the name
     * of the code's ISO 639-1 form when that gives none, as English for `eng`, and the code as
     * written when neither names it. `und` is named "undetermined", in lower case because it names
     * no language, where {@see displayName()} leaves it out so that a track with no language is
     * named by its other facts. A blank code answers ''.
     */
    public function listedName(string $code): string
    {
        $value = trim($code);
        if (strtolower($value) === 'und') {
            return strtolower(self::SPECIAL_CODES['und']);
        }
        $name = $this->displayName($value);
        if ($name === '' || strcasecmp($name, $value) === 0) {
            $iso2 = $this->normalizeToIso2($value);
            $isoName = $iso2 === null ? '' : $this->displayName($iso2);
            $name = $isoName !== '' ? $isoName : $value;
        }

        return $name;
    }

    /**
     * The display name for a raw language code, which reports and notices write.
     *
     * A regional override in {@see SettingsRegistry::REGIONAL_LANGUAGE_NAMES} wins, so
     * `es-419` reads "Spanish (Latin America)". Failing that it is the ISO2 name of the
     * normalized code, then the name of a language {@see UNMAPPED_LANGUAGES} holds, such as
     * Middle English for `enm`, and failing that the raw code verbatim. `und` and a blank code
     * answer '', and `mul` and `zxx` answer their names, such as "Multiple languages".
     *
     * It never truncates with `substr($code, 0, 2)`, because the normalizer preserves
     * regional identity.
     */
    public function displayName(string $code): string
    {
        $value = trim($code);
        if ($value === '' || strtolower($value) === 'und') {
            return '';
        }

        $lower = strtolower($value);
        if (isset(self::SPECIAL_CODES[$lower])) {
            return self::SPECIAL_CODES[$lower];
        }
        foreach (SettingsRegistry::REGIONAL_LANGUAGE_NAMES as $tag => $name) {
            if (strtolower($tag) === $lower) {
                return $name;
            }
        }

        return $this->getNameFromIso2($value) ?? $this->unmappedLanguageName($value) ?? $value;
    }

    /**
     * The names Edit Tracks gives `{language_name}`, on the server and in the dialog alike: the
     * ISO2 map, `MUL` and `ZXX` named as {@see displayName()} names them, each language of
     * {@see UNMAPPED_LANGUAGES}, such as `ENM` named Middle English, and each regional tag
     * named with its region as {@see regionalTagNames()} names it, so a pt-BR track and a pt-PT
     * track get different titles. The keys are in capitals, such as `EN` and `PT-BR`, because a
     * track's tag is looked up in capitals when its own casing finds nothing. `und` keeps the
     * compiler's and the dialog's own word.
     *
     * @return array<string, string>
     */
    public function trackTitleNameMap(): array
    {
        $map = $this->getIso2ToNameMap();
        foreach (self::SPECIAL_CODES as $code => $name) {
            if ($code !== 'und') {
                $map[strtoupper($code)] = $name;
            }
        }
        foreach (self::UNMAPPED_LANGUAGES as $code => $name) {
            $map[strtoupper($code)] = $name;
        }
        foreach ($this->regionalTagNames() as $tag => $name) {
            $map[strtoupper($tag)] = $name;
        }

        return $map;
    }

    private function matchIso2FromMap(string $normalized): ?string
    {
        foreach (self::LANGUAGE_MAP as $iso2 => $language) {
            if ($normalized === strtolower($iso2) || $normalized === strtolower($language['name'])) {
                return $iso2;
            }

            if (in_array($normalized, $language['aliases'], true)) {
                return $iso2;
            }
        }

        return null;
    }

    private function extractPrimaryLanguageSubtag(string $normalized): ?string
    {
        if (strpos($normalized, '-') === false) {
            return null;
        }

        $parts = explode('-', $normalized);
        if ($parts === [] || $parts[0] === '') {
            return null;
        }

        $primary = $parts[0];
        if (preg_match('/^[a-z]{2,3}$/', $primary) !== 1) {
            return null;
        }

        $hasSecondarySubtag = false;
        $partCount = count($parts);
        for ($i = 1; $i < $partCount; $i++) {
            $part = $parts[$i];
            if ($part === '' || preg_match('/^[a-z0-9]+$/', $part) !== 1) {
                return null;
            }

            $length = strlen($part);
            if ($length === 1) {
                // BCP-47 extension/private-use marker: allow and stop strict parsing.
                return $hasSecondarySubtag ? $primary : null;
            }

            if ($length < 2 || $length > 8) {
                return null;
            }

            $hasSecondarySubtag = true;
        }

        return $hasSecondarySubtag ? $primary : null;
    }
}
