<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

/**
 * Converts between the ISO 3166-1 alpha-3 codes TheTVDB names countries by, in lower case such
 * as `phl`, and the alpha-2 codes the app and TMDB use, such as `PH`.
 *
 * The table holds ICU's territory aliases, retired codes included, so `bur` reads as Myanmar. A
 * retired code that names no single country today, such as `sun`, converts to nothing. It also
 * holds `xkx` for Kosovo, which TheTVDB uses and ICU does not list, because ISO leaves Kosovo's
 * code to its users, and the European Union and the World Bank chose `XKX` beside TMDB's `XK`.
 */
final class TvdbCountries
{
    /** @var array<string, string> Alpha-3 in lower case to alpha-2. */
    private const array ALPHA2 = [
        'abw' => 'AW', 'afg' => 'AF', 'ago' => 'AO', 'aia' => 'AI', 'ala' => 'AX', 'alb' => 'AL', 'and' => 'AD', 'are' => 'AE',
        'arg' => 'AR', 'arm' => 'AM', 'asc' => 'AC', 'asm' => 'AS', 'ata' => 'AQ', 'atf' => 'TF', 'atg' => 'AG', 'aus' => 'AU',
        'aut' => 'AT', 'aze' => 'AZ', 'bdi' => 'BI', 'bel' => 'BE', 'ben' => 'BJ', 'bes' => 'BQ', 'bfa' => 'BF', 'bgd' => 'BD',
        'bgr' => 'BG', 'bhr' => 'BH', 'bhs' => 'BS', 'bih' => 'BA', 'blm' => 'BL', 'blr' => 'BY', 'blz' => 'BZ', 'bmu' => 'BM',
        'bol' => 'BO', 'bra' => 'BR', 'brb' => 'BB', 'brn' => 'BN', 'btn' => 'BT', 'bur' => 'MM', 'bvt' => 'BV', 'bwa' => 'BW',
        'caf' => 'CF', 'can' => 'CA', 'cck' => 'CC', 'che' => 'CH', 'chl' => 'CL', 'chn' => 'CN', 'civ' => 'CI', 'cmr' => 'CM',
        'cod' => 'CD', 'cog' => 'CG', 'cok' => 'CK', 'col' => 'CO', 'com' => 'KM', 'cpt' => 'CP', 'cpv' => 'CV', 'cri' => 'CR',
        'cub' => 'CU', 'cuw' => 'CW', 'cxr' => 'CX', 'cym' => 'KY', 'cyp' => 'CY', 'cze' => 'CZ', 'ddr' => 'DE', 'deu' => 'DE',
        'dga' => 'DG', 'dji' => 'DJ', 'dma' => 'DM', 'dnk' => 'DK', 'dom' => 'DO', 'dza' => 'DZ', 'ecu' => 'EC', 'egy' => 'EG',
        'eri' => 'ER', 'esh' => 'EH', 'esp' => 'ES', 'est' => 'EE', 'eth' => 'ET', 'fin' => 'FI', 'fji' => 'FJ', 'flk' => 'FK',
        'fra' => 'FR', 'fro' => 'FO', 'fsm' => 'FM', 'fxx' => 'FR', 'gab' => 'GA', 'gbr' => 'GB', 'geo' => 'GE', 'ggy' => 'GG',
        'gha' => 'GH', 'gib' => 'GI', 'gin' => 'GN', 'glp' => 'GP', 'gmb' => 'GM', 'gnb' => 'GW', 'gnq' => 'GQ', 'grc' => 'GR',
        'grd' => 'GD', 'grl' => 'GL', 'gtm' => 'GT', 'guf' => 'GF', 'gum' => 'GU', 'guy' => 'GY', 'hkg' => 'HK', 'hmd' => 'HM',
        'hnd' => 'HN', 'hrv' => 'HR', 'hti' => 'HT', 'hun' => 'HU', 'idn' => 'ID', 'imn' => 'IM', 'ind' => 'IN', 'iot' => 'IO',
        'irl' => 'IE', 'irn' => 'IR', 'irq' => 'IQ', 'isl' => 'IS', 'isr' => 'IL', 'ita' => 'IT', 'jam' => 'JM', 'jey' => 'JE',
        'jor' => 'JO', 'jpn' => 'JP', 'kaz' => 'KZ', 'ken' => 'KE', 'kgz' => 'KG', 'khm' => 'KH', 'kir' => 'KI', 'kna' => 'KN',
        'kor' => 'KR', 'kwt' => 'KW', 'lao' => 'LA', 'lbn' => 'LB', 'lbr' => 'LR', 'lby' => 'LY', 'lca' => 'LC', 'lie' => 'LI',
        'lka' => 'LK', 'lso' => 'LS', 'ltu' => 'LT', 'lux' => 'LU', 'lva' => 'LV', 'mac' => 'MO', 'maf' => 'MF', 'mar' => 'MA',
        'mco' => 'MC', 'mda' => 'MD', 'mdg' => 'MG', 'mdv' => 'MV', 'mex' => 'MX', 'mhl' => 'MH', 'mkd' => 'MK', 'mli' => 'ML',
        'mlt' => 'MT', 'mmr' => 'MM', 'mne' => 'ME', 'mng' => 'MN', 'mnp' => 'MP', 'moz' => 'MZ', 'mrt' => 'MR', 'msr' => 'MS',
        'mtq' => 'MQ', 'mus' => 'MU', 'mwi' => 'MW', 'mys' => 'MY', 'myt' => 'YT', 'nam' => 'NA', 'ncl' => 'NC', 'ner' => 'NE',
        'nfk' => 'NF', 'nga' => 'NG', 'nic' => 'NI', 'niu' => 'NU', 'nld' => 'NL', 'nor' => 'NO', 'npl' => 'NP', 'nru' => 'NR',
        'nzl' => 'NZ', 'omn' => 'OM', 'pak' => 'PK', 'pan' => 'PA', 'pcn' => 'PN', 'per' => 'PE', 'phl' => 'PH', 'plw' => 'PW',
        'png' => 'PG', 'pol' => 'PL', 'pri' => 'PR', 'prk' => 'KP', 'prt' => 'PT', 'pry' => 'PY', 'pse' => 'PS', 'pyf' => 'PF',
        'qat' => 'QA', 'reu' => 'RE', 'rou' => 'RO', 'rus' => 'RU', 'rwa' => 'RW', 'sau' => 'SA', 'sdn' => 'SD', 'sen' => 'SN',
        'sgp' => 'SG', 'sgs' => 'GS', 'shn' => 'SH', 'sjm' => 'SJ', 'slb' => 'SB', 'sle' => 'SL', 'slv' => 'SV', 'smr' => 'SM',
        'som' => 'SO', 'spm' => 'PM', 'srb' => 'RS', 'ssd' => 'SS', 'stp' => 'ST', 'sur' => 'SR', 'svk' => 'SK', 'svn' => 'SI',
        'swe' => 'SE', 'swz' => 'SZ', 'sxm' => 'SX', 'syc' => 'SC', 'syr' => 'SY', 'taa' => 'TA', 'tca' => 'TC', 'tcd' => 'TD',
        'tgo' => 'TG', 'tha' => 'TH', 'tjk' => 'TJ', 'tkl' => 'TK', 'tkm' => 'TM', 'tls' => 'TL', 'tmp' => 'TL', 'ton' => 'TO',
        'tto' => 'TT', 'tun' => 'TN', 'tur' => 'TR', 'tuv' => 'TV', 'twn' => 'TW', 'tza' => 'TZ', 'uga' => 'UG', 'ukr' => 'UA',
        'umi' => 'UM', 'ury' => 'UY', 'usa' => 'US', 'uzb' => 'UZ', 'vat' => 'VA', 'vct' => 'VC', 'ven' => 'VE', 'vgb' => 'VG',
        'vir' => 'VI', 'vnm' => 'VN', 'vut' => 'VU', 'wlf' => 'WF', 'wsm' => 'WS', 'xkx' => 'XK', 'yem' => 'YE', 'ymd' => 'YE',
        'zaf' => 'ZA', 'zar' => 'CD', 'zmb' => 'ZM', 'zwe' => 'ZW',
    ];

    /** The retired alpha-3 codes ICU still lists beside a current one, which `alpha3()` never answers. */
    private const array RETIRED = ['bur', 'ddr', 'fxx', 'tmp', 'ymd', 'zar'];

    /** The alpha-2 code of an alpha-3 one, or '' for a code the table does not hold. */
    public static function alpha2(string $alpha3): string
    {
        return self::ALPHA2[strtolower(trim($alpha3))] ?? '';
    }

    /** The alpha-3 code TheTVDB uses for an alpha-2 one, or '' for a code the table does not hold. */
    public static function alpha3(string $alpha2): string
    {
        $wanted = strtoupper(trim($alpha2));
        foreach (self::ALPHA2 as $three => $two) {
            if ($two === $wanted && !in_array($three, self::RETIRED, true)) {
                return $three;
            }
        }

        return '';
    }
}
