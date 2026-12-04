<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Core\Utils\LanguageUtils;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * The codes TheTVDB is asked in, from the app's provider language and certification country.
 *
 * TheTVDB names languages by ISO 639-2 code, such as `eng`, with two of its own: `pt` for
 * Portuguese as spoken in Brazil and `zhtw` for Chinese as written in Taiwan. It names countries
 * by ISO 3166-1 alpha-3 code, such as `usa`.
 */
final readonly class TvdbLocale
{
    /** The language a tag the app cannot map falls back to, which TheTVDB always holds. */
    private const string FALLBACK_LANGUAGE = 'eng';

    public function __construct(private LanguageUtils $languages) {}

    /** TheTVDB's code for the locale's language, such as `eng` for `en-US`. */
    public function language(MetadataProviderLocale $locale): string
    {
        $tag = strtolower(str_replace('_', '-', trim($locale->language)));

        return match (true) {
            $tag === 'pt-br'                                        => 'pt',
            $tag === 'zh-tw' || str_starts_with($tag, 'zh-hant')    => 'zhtw',
            default                                                 => $this->languages->iso639Code(explode('-', $tag)[0]) ?? self::FALLBACK_LANGUAGE,
        };
    }

    /** TheTVDB's code for the locale's certification country, such as `usa` for `US`, or ''. */
    public function certificationCountry(MetadataProviderLocale $locale): string
    {
        return TvdbCountries::alpha3($locale->certificationCountry);
    }
}
