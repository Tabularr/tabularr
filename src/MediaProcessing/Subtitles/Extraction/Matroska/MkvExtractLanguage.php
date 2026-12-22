<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * The language code mkvextract writes on the `id:` line of a VobSub `.idx` file, read from the
 * track's language as mkvextract reads it.
 *
 * mkvextract parses the track's LanguageIETF, or its Language, or "eng" when it has neither, as a
 * BCP 47 tag with no normalization, and writes the ISO 639-1 code of the tag's language where it
 * has one, its ISO 639-2 code otherwise, and "--" for a tag it cannot parse. This class answers
 * only the tags whose language it is sure of: a language alone, or with a script, a region, or
 * both, whose code is in {@see self::CODES}. That list holds every ISO 639-1 and ISO 639-2 code,
 * the terminology codes and the four retired codes mkvtoolnix still reads, where mkvtoolnix 92.0
 * and 104.0 give the same answer, which leaves out `bh` and `bih` and the codes `qaa` to `qtz`
 * kept for local use. It was made from those versions' `src/common/iso639_language_list.cpp` by
 * the lab script in the private notes' `verify/subtitle-reader-on-windows-and-vobsub-2026-12-22`.
 * Every other tag answers null, and the reader leaves that track to mkvextract.
 */
final class MkvExtractLanguage
{
    /** What mkvextract writes for each language code it reads. */
    private const array CODES = [
        'aa' => 'aa', 'aar' => 'aa', 'ab' => 'ab', 'abk' => 'ab', 'ace' => 'ace', 'ach' => 'ach', 'ada' => 'ada', 'ady' => 'ady',
        'ae' => 'ae', 'af' => 'af', 'afa' => 'afa', 'afh' => 'afh', 'afr' => 'af', 'ain' => 'ain', 'ak' => 'ak', 'aka' => 'ak',
        'akk' => 'akk', 'alb' => 'sq', 'ale' => 'ale', 'alg' => 'alg', 'alt' => 'alt', 'am' => 'am', 'amh' => 'am', 'an' => 'an',
        'ang' => 'ang', 'anp' => 'anp', 'apa' => 'apa', 'ar' => 'ar', 'ara' => 'ar', 'arc' => 'arc', 'arg' => 'an', 'arm' => 'hy',
        'arn' => 'arn', 'arp' => 'arp', 'art' => 'art', 'arw' => 'arw', 'as' => 'as', 'asm' => 'as', 'ast' => 'ast', 'ath' => 'ath',
        'aus' => 'aus', 'av' => 'av', 'ava' => 'av', 'ave' => 'ae', 'awa' => 'awa', 'ay' => 'ay', 'aym' => 'ay', 'az' => 'az',
        'aze' => 'az', 'ba' => 'ba', 'bad' => 'bad', 'bai' => 'bai', 'bak' => 'ba', 'bal' => 'bal', 'bam' => 'bm', 'ban' => 'ban',
        'baq' => 'eu', 'bas' => 'bas', 'bat' => 'bat', 'be' => 'be', 'bej' => 'bej', 'bel' => 'be', 'bem' => 'bem', 'ben' => 'bn',
        'ber' => 'ber', 'bg' => 'bg', 'bho' => 'bho', 'bi' => 'bi', 'bik' => 'bik', 'bin' => 'bin', 'bis' => 'bi', 'bla' => 'bla',
        'bm' => 'bm', 'bn' => 'bn', 'bnt' => 'bnt', 'bo' => 'bo', 'bod' => 'bo', 'bos' => 'bs', 'br' => 'br', 'bra' => 'bra',
        'bre' => 'br', 'bs' => 'bs', 'btk' => 'btk', 'bua' => 'bua', 'bug' => 'bug', 'bul' => 'bg', 'bur' => 'my', 'byn' => 'byn',
        'ca' => 'ca', 'cad' => 'cad', 'cai' => 'cai', 'car' => 'car', 'cat' => 'ca', 'cau' => 'cau', 'ce' => 'ce', 'ceb' => 'ceb',
        'cel' => 'cel', 'ces' => 'cs', 'ch' => 'ch', 'cha' => 'ch', 'chb' => 'chb', 'che' => 'ce', 'chg' => 'chg', 'chi' => 'zh',
        'chk' => 'chk', 'chm' => 'chm', 'chn' => 'chn', 'cho' => 'cho', 'chp' => 'chp', 'chr' => 'chr', 'chu' => 'cu', 'chv' => 'cv',
        'chy' => 'chy', 'cmc' => 'cmc', 'cnr' => 'cnr', 'co' => 'co', 'cop' => 'cop', 'cor' => 'kw', 'cos' => 'co', 'cpe' => 'cpe',
        'cpf' => 'cpf', 'cpp' => 'cpp', 'cr' => 'cr', 'cre' => 'cr', 'crh' => 'crh', 'crp' => 'crp', 'cs' => 'cs', 'csb' => 'csb',
        'cu' => 'cu', 'cus' => 'cus', 'cv' => 'cv', 'cy' => 'cy', 'cym' => 'cy', 'cze' => 'cs', 'da' => 'da', 'dak' => 'dak',
        'dan' => 'da', 'dar' => 'dar', 'day' => 'day', 'de' => 'de', 'del' => 'del', 'den' => 'den', 'deu' => 'de', 'dgr' => 'dgr',
        'din' => 'din', 'div' => 'dv', 'doi' => 'doi', 'dra' => 'dra', 'dsb' => 'dsb', 'dua' => 'dua', 'dum' => 'dum', 'dut' => 'nl',
        'dv' => 'dv', 'dyu' => 'dyu', 'dz' => 'dz', 'dzo' => 'dz', 'ee' => 'ee', 'efi' => 'efi', 'egy' => 'egy', 'eka' => 'eka',
        'el' => 'el', 'ell' => 'el', 'elx' => 'elx', 'en' => 'en', 'eng' => 'en', 'enm' => 'enm', 'eo' => 'eo', 'epo' => 'eo',
        'es' => 'es', 'est' => 'et', 'et' => 'et', 'eu' => 'eu', 'eus' => 'eu', 'ewe' => 'ee', 'ewo' => 'ewo', 'fa' => 'fa',
        'fan' => 'fan', 'fao' => 'fo', 'fas' => 'fa', 'fat' => 'fat', 'ff' => 'ff', 'fi' => 'fi', 'fij' => 'fj', 'fil' => 'fil',
        'fin' => 'fi', 'fiu' => 'fiu', 'fj' => 'fj', 'fo' => 'fo', 'fon' => 'fon', 'fr' => 'fr', 'fra' => 'fr', 'fre' => 'fr',
        'frm' => 'frm', 'fro' => 'fro', 'frr' => 'frr', 'frs' => 'frs', 'fry' => 'fy', 'ful' => 'ff', 'fur' => 'fur', 'fy' => 'fy',
        'ga' => 'ga', 'gaa' => 'gaa', 'gay' => 'gay', 'gba' => 'gba', 'gd' => 'gd', 'gem' => 'gem', 'geo' => 'ka', 'ger' => 'de',
        'gez' => 'gez', 'gil' => 'gil', 'gl' => 'gl', 'gla' => 'gd', 'gle' => 'ga', 'glg' => 'gl', 'glv' => 'gv', 'gmh' => 'gmh',
        'gn' => 'gn', 'goh' => 'goh', 'gon' => 'gon', 'gor' => 'gor', 'got' => 'got', 'grb' => 'grb', 'grc' => 'grc', 'gre' => 'el',
        'grn' => 'gn', 'gsw' => 'gsw', 'gu' => 'gu', 'guj' => 'gu', 'gv' => 'gv', 'gwi' => 'gwi', 'ha' => 'ha', 'hai' => 'hai',
        'hat' => 'ht', 'hau' => 'ha', 'haw' => 'haw', 'he' => 'he', 'heb' => 'he', 'her' => 'hz', 'hi' => 'hi', 'hil' => 'hil',
        'him' => 'him', 'hin' => 'hi', 'hit' => 'hit', 'hmn' => 'hmn', 'hmo' => 'ho', 'ho' => 'ho', 'hr' => 'hr', 'hrv' => 'hr',
        'hsb' => 'hsb', 'ht' => 'ht', 'hu' => 'hu', 'hun' => 'hu', 'hup' => 'hup', 'hy' => 'hy', 'hye' => 'hy', 'hz' => 'hz',
        'ia' => 'ia', 'iba' => 'iba', 'ibo' => 'ig', 'ice' => 'is', 'id' => 'id', 'ido' => 'io', 'ie' => 'ie', 'ig' => 'ig',
        'ii' => 'ii', 'iii' => 'ii', 'ijo' => 'ijo', 'ik' => 'ik', 'iku' => 'iu', 'ile' => 'ie', 'ilo' => 'ilo', 'ina' => 'ia',
        'inc' => 'inc', 'ind' => 'id', 'ine' => 'ine', 'inh' => 'inh', 'io' => 'io', 'ipk' => 'ik', 'ira' => 'ira', 'iro' => 'iro',
        'is' => 'is', 'isl' => 'is', 'it' => 'it', 'ita' => 'it', 'iu' => 'iu', 'iw' => 'he', 'ja' => 'ja', 'jav' => 'jv',
        'jbo' => 'jbo', 'jpn' => 'ja', 'jpr' => 'jpr', 'jrb' => 'jrb', 'jv' => 'jv', 'ka' => 'ka', 'kaa' => 'kaa', 'kab' => 'kab',
        'kac' => 'kac', 'kal' => 'kl', 'kam' => 'kam', 'kan' => 'kn', 'kar' => 'kar', 'kas' => 'ks', 'kat' => 'ka', 'kau' => 'kr',
        'kaw' => 'kaw', 'kaz' => 'kk', 'kbd' => 'kbd', 'kg' => 'kg', 'kha' => 'kha', 'khi' => 'khi', 'khm' => 'km', 'kho' => 'kho',
        'ki' => 'ki', 'kik' => 'ki', 'kin' => 'rw', 'kir' => 'ky', 'kj' => 'kj', 'kk' => 'kk', 'kl' => 'kl', 'km' => 'km',
        'kmb' => 'kmb', 'kn' => 'kn', 'ko' => 'ko', 'kok' => 'kok', 'kom' => 'kv', 'kon' => 'kg', 'kor' => 'ko', 'kos' => 'kos',
        'kpe' => 'kpe', 'kr' => 'kr', 'krc' => 'krc', 'krl' => 'krl', 'kro' => 'kro', 'kru' => 'kru', 'ks' => 'ks', 'ku' => 'ku',
        'kua' => 'kj', 'kum' => 'kum', 'kur' => 'ku', 'kut' => 'kut', 'kv' => 'kv', 'kw' => 'kw', 'ky' => 'ky', 'la' => 'la',
        'lad' => 'lad', 'lah' => 'lah', 'lam' => 'lam', 'lao' => 'lo', 'lat' => 'la', 'lav' => 'lv', 'lb' => 'lb', 'lez' => 'lez',
        'lg' => 'lg', 'li' => 'li', 'lim' => 'li', 'lin' => 'ln', 'lit' => 'lt', 'ln' => 'ln', 'lo' => 'lo', 'lol' => 'lol',
        'loz' => 'loz', 'lt' => 'lt', 'ltz' => 'lb', 'lu' => 'lu', 'lua' => 'lua', 'lub' => 'lu', 'lug' => 'lg', 'lui' => 'lui',
        'lun' => 'lun', 'luo' => 'luo', 'lus' => 'lus', 'lv' => 'lv', 'mac' => 'mk', 'mad' => 'mad', 'mag' => 'mag', 'mah' => 'mh',
        'mai' => 'mai', 'mak' => 'mak', 'mal' => 'ml', 'man' => 'man', 'mao' => 'mi', 'map' => 'map', 'mar' => 'mr', 'mas' => 'mas',
        'may' => 'ms', 'mdf' => 'mdf', 'mdr' => 'mdr', 'men' => 'men', 'mg' => 'mg', 'mga' => 'mga', 'mh' => 'mh', 'mi' => 'mi',
        'mic' => 'mic', 'min' => 'min', 'mis' => 'mis', 'mk' => 'mk', 'mkd' => 'mk', 'mkh' => 'mkh', 'ml' => 'ml', 'mlg' => 'mg',
        'mlt' => 'mt', 'mn' => 'mn', 'mnc' => 'mnc', 'mni' => 'mni', 'mno' => 'mno', 'moh' => 'moh', 'mol' => 'ro', 'mon' => 'mn',
        'mos' => 'mos', 'mr' => 'mr', 'mri' => 'mi', 'ms' => 'ms', 'msa' => 'ms', 'mt' => 'mt', 'mul' => 'mul', 'mun' => 'mun',
        'mus' => 'mus', 'mwl' => 'mwl', 'mwr' => 'mwr', 'my' => 'my', 'mya' => 'my', 'myn' => 'myn', 'myv' => 'myv', 'na' => 'na',
        'nah' => 'nah', 'nai' => 'nai', 'nap' => 'nap', 'nau' => 'na', 'nav' => 'nv', 'nb' => 'nb', 'nbl' => 'nr', 'nd' => 'nd',
        'nde' => 'nd', 'ndo' => 'ng', 'nds' => 'nds', 'ne' => 'ne', 'nep' => 'ne', 'new' => 'new', 'ng' => 'ng', 'nia' => 'nia',
        'nic' => 'nic', 'niu' => 'niu', 'nl' => 'nl', 'nld' => 'nl', 'nn' => 'nn', 'nno' => 'nn', 'no' => 'no', 'nob' => 'nb',
        'nog' => 'nog', 'non' => 'non', 'nor' => 'no', 'nqo' => 'nqo', 'nr' => 'nr', 'nso' => 'nso', 'nub' => 'nub', 'nv' => 'nv',
        'nwc' => 'nwc', 'ny' => 'ny', 'nya' => 'ny', 'nym' => 'nym', 'nyn' => 'nyn', 'nyo' => 'nyo', 'nzi' => 'nzi', 'oc' => 'oc',
        'oci' => 'oc', 'oj' => 'oj', 'oji' => 'oj', 'om' => 'om', 'or' => 'or', 'ori' => 'or', 'orm' => 'om', 'os' => 'os',
        'osa' => 'osa', 'oss' => 'os', 'ota' => 'ota', 'oto' => 'oto', 'pa' => 'pa', 'paa' => 'paa', 'pag' => 'pag', 'pal' => 'pal',
        'pam' => 'pam', 'pan' => 'pa', 'pap' => 'pap', 'pau' => 'pau', 'peo' => 'peo', 'per' => 'fa', 'phi' => 'phi', 'phn' => 'phn',
        'pi' => 'pi', 'pl' => 'pl', 'pli' => 'pi', 'pol' => 'pl', 'pon' => 'pon', 'por' => 'pt', 'pra' => 'pra', 'pro' => 'pro',
        'ps' => 'ps', 'pt' => 'pt', 'pus' => 'ps', 'qu' => 'qu', 'que' => 'qu', 'raj' => 'raj', 'rap' => 'rap', 'rar' => 'rar',
        'rm' => 'rm', 'rn' => 'rn', 'ro' => 'ro', 'roa' => 'roa', 'roh' => 'rm', 'rom' => 'rom', 'ron' => 'ro', 'ru' => 'ru',
        'rum' => 'ro', 'run' => 'rn', 'rup' => 'rup', 'rus' => 'ru', 'rw' => 'rw', 'sa' => 'sa', 'sad' => 'sad', 'sag' => 'sg',
        'sah' => 'sah', 'sai' => 'sai', 'sal' => 'sal', 'sam' => 'sam', 'san' => 'sa', 'sas' => 'sas', 'sat' => 'sat', 'sc' => 'sc',
        'scc' => 'sr', 'scn' => 'scn', 'sco' => 'sco', 'scr' => 'hr', 'sd' => 'sd', 'se' => 'se', 'sel' => 'sel', 'sem' => 'sem',
        'sg' => 'sg', 'sga' => 'sga', 'sgn' => 'sgn', 'shn' => 'shn', 'si' => 'si', 'sid' => 'sid', 'sin' => 'si', 'sio' => 'sio',
        'sit' => 'sit', 'sk' => 'sk', 'sl' => 'sl', 'sla' => 'sla', 'slk' => 'sk', 'slo' => 'sk', 'slv' => 'sl', 'sm' => 'sm',
        'sma' => 'sma', 'sme' => 'se', 'smi' => 'smi', 'smj' => 'smj', 'smn' => 'smn', 'smo' => 'sm', 'sms' => 'sms', 'sn' => 'sn',
        'sna' => 'sn', 'snd' => 'sd', 'snk' => 'snk', 'so' => 'so', 'sog' => 'sog', 'som' => 'so', 'son' => 'son', 'sot' => 'st',
        'spa' => 'es', 'sq' => 'sq', 'sqi' => 'sq', 'sr' => 'sr', 'srd' => 'sc', 'srn' => 'srn', 'srp' => 'sr', 'srr' => 'srr',
        'ss' => 'ss', 'ssa' => 'ssa', 'ssw' => 'ss', 'st' => 'st', 'su' => 'su', 'suk' => 'suk', 'sun' => 'su', 'sus' => 'sus',
        'sux' => 'sux', 'sv' => 'sv', 'sw' => 'sw', 'swa' => 'sw', 'swe' => 'sv', 'syc' => 'syc', 'syr' => 'syr', 'ta' => 'ta',
        'tah' => 'ty', 'tai' => 'tai', 'tam' => 'ta', 'tat' => 'tt', 'te' => 'te', 'tel' => 'te', 'tem' => 'tem', 'ter' => 'ter',
        'tet' => 'tet', 'tg' => 'tg', 'tgk' => 'tg', 'tgl' => 'tl', 'th' => 'th', 'tha' => 'th', 'ti' => 'ti', 'tib' => 'bo',
        'tig' => 'tig', 'tir' => 'ti', 'tiv' => 'tiv', 'tk' => 'tk', 'tkl' => 'tkl', 'tl' => 'tl', 'tlh' => 'tlh', 'tli' => 'tli',
        'tmh' => 'tmh', 'tn' => 'tn', 'to' => 'to', 'tog' => 'tog', 'ton' => 'to', 'tpi' => 'tpi', 'tr' => 'tr', 'ts' => 'ts',
        'tsi' => 'tsi', 'tsn' => 'tn', 'tso' => 'ts', 'tt' => 'tt', 'tuk' => 'tk', 'tum' => 'tum', 'tup' => 'tup', 'tur' => 'tr',
        'tut' => 'tut', 'tvl' => 'tvl', 'tw' => 'tw', 'twi' => 'tw', 'ty' => 'ty', 'tyv' => 'tyv', 'udm' => 'udm', 'ug' => 'ug',
        'uga' => 'uga', 'uig' => 'ug', 'uk' => 'uk', 'ukr' => 'uk', 'umb' => 'umb', 'und' => 'und', 'ur' => 'ur', 'urd' => 'ur',
        'uz' => 'uz', 'uzb' => 'uz', 'vai' => 'vai', 've' => 've', 'ven' => 've', 'vi' => 'vi', 'vie' => 'vi', 'vo' => 'vo',
        'vol' => 'vo', 'vot' => 'vot', 'wa' => 'wa', 'wak' => 'wak', 'wal' => 'wal', 'war' => 'war', 'was' => 'was', 'wel' => 'cy',
        'wen' => 'wen', 'wln' => 'wa', 'wo' => 'wo', 'wol' => 'wo', 'xal' => 'xal', 'xh' => 'xh', 'xho' => 'xh', 'yao' => 'yao',
        'yap' => 'yap', 'yi' => 'yi', 'yid' => 'yi', 'yo' => 'yo', 'yor' => 'yo', 'ypk' => 'ypk', 'za' => 'za', 'zap' => 'zap',
        'zbl' => 'zbl', 'zen' => 'zen', 'zgh' => 'zgh', 'zh' => 'zh', 'zha' => 'za', 'zho' => 'zh', 'znd' => 'znd', 'zu' => 'zu',
        'zul' => 'zu', 'zun' => 'zun', 'zxx' => 'zxx', 'zza' => 'zza',
    ];

    /**
     * The code mkvextract writes for a track whose LanguageIETF and Language elements hold these
     * values, null for an element the track lacks, and null as the answer where this class is not sure.
     */
    public static function idxCode(?string $languageIetf, ?string $language): ?string
    {
        $tag = strtolower($languageIetf ?? $language ?? 'eng');
        if (preg_match('/^([a-z]{2,3})(?:-[a-z]{4})?(?:-(?:[a-z]{2}|[0-9]{3}))?$/', $tag, $match) !== 1) {
            return null;
        }

        return self::CODES[$match[1]] ?? null;
    }
}
