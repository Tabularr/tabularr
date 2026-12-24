<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The country flag that stands for a language, and the flag of a country.
 *
 * A language is read through {@see LanguageUtils}, so a code, a three-letter code, a BCP 47 tag,
 * and an English name draw one flag. A flag is an ISO 3166-1 alpha-2 code that has a vendored
 * drawing, and a value with none answers null.
 */
final class LanguageFlags
{
    /**
     * The flag of each language in {@see LanguageUtils}. A language left out has no flag.
     *
     * @var array<string, string>
     */
    private const array FLAGS = [
        'AF' => 'ZA', 'AR' => 'SA', 'BE' => 'BY', 'BG' => 'BG', 'BM' => 'ML', 'BN' => 'BD', 'BR' => 'FR', 'BS' => 'BA',
        'CA' => 'AD', 'CS' => 'CZ', 'CY' => 'GB', 'DA' => 'DK', 'DE' => 'DE', 'DZ' => 'BT', 'EL' => 'GR', 'EN' => 'US',
        'ES' => 'ES', 'ET' => 'EE', 'FA' => 'IR', 'FI' => 'FI', 'FO' => 'FO', 'FR' => 'FR', 'GA' => 'IE', 'GL' => 'ES', 'GU' => 'IN',
        'HE' => 'IL', 'HI' => 'IN', 'HR' => 'HR', 'HT' => 'HT', 'HU' => 'HU', 'HY' => 'AM', 'ID' => 'ID', 'IS' => 'IS',
        'IT' => 'IT', 'JA' => 'JP', 'KA' => 'GE', 'KG' => 'CD', 'KK' => 'KZ', 'KM' => 'KH', 'KN' => 'IN', 'KO' => 'KR',
        'LB' => 'LU', 'LT' => 'LT', 'LV' => 'LV', 'MI' => 'NZ', 'MK' => 'MK', 'ML' => 'IN', 'MN' => 'MN', 'MR' => 'IN', 'MS' => 'MY',
        'MY' => 'MM', 'NB' => 'NO', 'NL' => 'NL', 'NN' => 'NO', 'NO' => 'NO', 'PA' => 'IN', 'PL' => 'PL', 'PS' => 'AF', 'PT' => 'PT',
        'RO' => 'RO', 'RU' => 'RU', 'SA' => 'IN', 'SK' => 'SK', 'SL' => 'SI', 'SM' => 'WS', 'SR' => 'RS', 'ST' => 'LS',
        'SU' => 'ID', 'SV' => 'SE', 'TA' => 'IN', 'TE' => 'IN', 'TG' => 'TJ', 'TH' => 'TH', 'TL' => 'PH', 'TR' => 'TR',
        'UK' => 'UA', 'UR' => 'PK', 'VI' => 'VN', 'WO' => 'SN', 'XH' => 'ZA', 'YO' => 'NG', 'ZH' => 'CN', 'ZU' => 'ZA',
    ];

    /**
     * The flags {@see FLAGS} cannot answer: a regional variant that draws its own country, and a
     * language the language table does not hold.
     *
     * @var array<string, string>
     */
    private const array EXCEPTIONS = [
        'pt-br' => 'BR', 'portuguese (brazil)' => 'BR',
        'es-419' => 'MX', 'spanish (latin america)' => 'MX',
        'nl-be' => 'BE', 'flemish' => 'BE',
        'cn' => 'CN', 'cantonese' => 'CN',
        'filipino' => 'PH', 'norwegian bokmål' => 'NO',
        'ceb' => 'PH', 'cebuano' => 'PH',
        'enm' => 'GB', 'middle english' => 'GB',
        'frc' => 'US', 'cajun french' => 'US',
        'frm' => 'FR', 'middle french' => 'FR',
        'haw' => 'US', 'hawaiian' => 'US',
        'jam' => 'JM', 'jamaican creole' => 'JM',
        'nap' => 'IT', 'neapolitan' => 'IT',
        'scn' => 'IT', 'sicilian' => 'IT',
        'sco' => 'GB', 'scots' => 'GB',
        'tkl' => 'TK', 'tokelau' => 'TK',
        'tvl' => 'TV', 'tuvalu' => 'TV',
    ];

    /** Every code with a drawing under `web/assets/flags/`. */
    private const string DRAWN
        = 'AC AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ '
        . 'BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CP CR '
        . 'CU CV CW CX CY CZ DE DG DJ DK DM DO DZ EA EC EE EG EH ER ES ET EU FI FJ FK FM '
        . 'FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT '
        . 'HU IC ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY '
        . 'KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ '
        . 'MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG '
        . 'PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK '
        . 'SL SM SN SO SR SS ST SV SX SY SZ TA TC TD TF TG TH TJ TK TL TM TN TO TR TT TV '
        . 'TW TZ UA UG UM UN US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';

    /** The longest value read as a language. The longest name in the tables has 23 characters. */
    private const int MAX_LENGTH = 64;

    public function __construct(private readonly LanguageUtils $languageUtils = new LanguageUtils()) {}

    /** The flag of the language a value names, or null when it names none or that one has no flag. */
    public function languageFlag(string $value): ?string
    {
        $tag = mb_strtolower(str_replace(['_', '.'], '-', trim($value)), 'UTF-8');
        if ($tag === '' || strlen($tag) > self::MAX_LENGTH) {
            return null;
        }
        for ($prefix = $tag; ; $prefix = substr($prefix, 0, $dash)) {
            if (isset(self::EXCEPTIONS[$prefix])) {
                return self::EXCEPTIONS[$prefix];
            }
            $dash = strrpos($prefix, '-');
            if ($dash === false) {
                break;
            }
        }
        $code = $this->languageUtils->normalizeToIso2($tag);

        return $code === null ? null : (self::FLAGS[$code] ?? null);
    }

    /** The flag of the country an ISO 3166-1 alpha-2 code names, or null. */
    public function countryFlag(string $value): ?string
    {
        $code = strtoupper(trim($value));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 && str_contains(' ' . self::DRAWN . ' ', ' ' . $code . ' ') ? $code : null;
    }

    /** The Regional Indicator Symbol pair of a flag, such as 🇺🇸 for `US`. */
    public static function glyph(string $flag): string
    {
        $glyph = '';
        foreach (str_split($flag) as $letter) {
            $glyph .= mb_chr(0x1F1E6 + ord($letter) - ord('A'), 'UTF-8');
        }

        return $glyph;
    }
}
