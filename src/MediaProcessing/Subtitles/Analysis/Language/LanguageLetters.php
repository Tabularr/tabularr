<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The letters each language writes, which tell close neighbors apart where their words do not.
 *
 * A letter decides more than a word does, because a language that has no `ы` never writes one, while
 * any word may be borrowed. `TextLanguageDetector` uses the letters twice. A word with a letter that
 * only one of two close languages writes counts for that language, whether or not a list holds the
 * word, so `ы` and `і` separate Russian, Ukrainian, and Belarusian. And a text in which many words
 * hold a letter that its leading language does not write is in another language, one that may have no
 * list, so the detector is not sure of the leader.
 *
 * The letters are given in lower case and as the detector normalizes them, so Romanian lists `ş` and
 * `ţ`. A language of the Latin script lists only its letters outside `a` to `z`, with the accented
 * letters it keeps in borrowed words. A language of another script lists its whole alphabet.
 */
final class LanguageLetters
{
    private const string RUSSIAN = 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя';

    private const string ARABIC = 'ءابتثجحخدذرزسشصضطظعغفقكلمنهويئؤ';

    /** @var array<string, string> Keyed as `LanguageVocabulary` keys its lists. */
    private const array LETTERS = [
        'EN' => 'éèêëïöçñàâ',
        'ES' => 'áéíóúüñ',
        'PT' => 'áâãàçéêíóôõúü',
        'GL' => 'áéíóúüïñ',
        'CA' => 'àèéíïòóúüç',
        'FR' => 'àâæçéèêëîïôœùûüÿ',
        'IT' => 'àèéìíîòóùú',
        'RO' => 'ăâîşţ',
        'PL' => 'ąćęłńóśźż',
        'CS' => 'áčďéěíňóřšťúůýž',
        'SK' => 'áäčďéíĺľňóôŕšťúýž',
        'HU' => 'áéíóöőúüű',
        'FI' => 'äöåšž',
        'ET' => 'äöõüšž',
        'SV' => 'åäöéàü',
        'DA' => 'æøåé',
        'NB' => 'æøåéèêòóôü',
        'NN' => 'æøåéèêòóôü',
        'IS' => 'áéíóúýðþæö',
        'FO' => 'áíóúýðæø',
        'DE' => 'äöüßé',
        'LB' => 'äëéöüèêôûïß',
        'NL' => 'éëïóöüèêáà',
        'AF' => 'êëéèîïôöûüáíóúŉ',
        'TR' => 'çğıöşüâîû',
        'AZ' => 'çəğıöşü',
        'UZ' => 'çğşñ',
        'KU' => 'çêîşû',
        'SQ' => 'çë',
        'SW' => '',
        'ID' => 'é',
        'MS' => 'é',
        'TL' => 'ñáàâéèêíìîóòôúùû',
        'VI' => 'àáảãạăằắẳẵặâầấẩẫậèéẻẽẹêềếểễệìíỉĩịòóỏõọôồốổỗộơờớởỡợùúủũụưừứửữựỳýỷỹỵđ',
        'HR' => 'čćđšž',
        'SR' => 'čćđšž',
        'SL' => 'čšžćđ',
        'LT' => 'ąčęėįšųūž',
        'LV' => 'āčēģīķļņōŗšūž',
        'EU' => 'ñüç',
        'CY' => 'âêîôûŵŷäëïöáéíóúàèìòùẃẁỳ',
        'GA' => 'áéíóú',
        'MT' => 'ċġħżàèéìíîòóùú',
        'EO' => 'ĉĝĥĵŝŭ',
        'LA' => 'āăēĕīĭōŏūŭæœë',
        'BR' => 'êñùüâîôûéèà',
        'HT' => 'èòàéóáôï',
        'MI' => 'āēīōū',
        'RU' => self::RUSSIAN,
        'UK' => 'абвгґдеєжзиіїйклмнопрстуфхцчшщьюя',
        'BE' => 'абвгґдеёжзійклмнопрстуўфхцчшыьэюя',
        'BG' => 'абвгдежзийклмнопрстуфхцчшщъьюяѝ',
        'SR_CYRL' => 'абвгдђежзијклљмнњопрстћуфхцчџш',
        'MK' => 'абвгдѓежзѕијкќлљмнњопрстуфхцчџшѐѝ',
        'MN' => self::RUSSIAN . 'өү',
        'KK' => self::RUSSIAN . 'әғқңөұүһі',
        'KY' => self::RUSSIAN . 'ңөү',
        'TG' => 'абвгдеёжзийклмнопрстуфхчшъэюяғӣқӯҳҷ',
        'UZ_CYRL' => 'абвгдеёжзийклмнопрстуфхцчшъьэюяўқғҳ',
        'AR' => self::ARABIC,
        'FA' => self::ARABIC . 'پچژگ',
        'UR' => self::ARABIC . 'پچژگٹڈڑںےہھۓۂ',
        'PS' => self::ARABIC . 'پچژگټډړږښڼېۍځڅګ',
        'KU_ARAB' => self::ARABIC . 'پچژگڕڵڤۆێەھ',
    ];

    /**
     * The letters of a script that a language does not write, for a language whose own letters are most
     * of its script. Bengali lacks the two Assamese ones, Hebrew the joined ones of Yiddish, Amharic the
     * ones of Tigrinya, and Marathi and Nepali the dot that Hindi sets below a letter.
     *
     * @var array<string, string>
     */
    private const array NOT_WRITTEN = [
        'BN' => 'ৰৱ',
        'HE' => 'װױײ',
        'AM' => 'ቐ-ቝኣ',
        'HI' => 'ळ',
        'MR' => "\u{093C}",
        'NE' => "ळ\u{093C}",
    ];

    /**
     * The letters from `a` to `z` of a language that writes even names without the others. Latvian
     * spells William as Viljams, so a text with `y` in many words is Latgalian or another language.
     *
     * @var array<string, string>
     */
    private const array PLAIN_LETTERS = ['LV' => 'a-pr-vz'];

    /**
     * A pattern that finds a letter a language does not write in a normalized word of its script, or
     * null for a language whose script has no such letter.
     *
     * @param string $key the key of the language's list in `LanguageVocabulary`, such as `SR_CYRL`, or
     *                    the uppercase two-letter code of a language that its script names
     */
    public static function foreignTo(string $key): ?string
    {
        if (isset(self::NOT_WRITTEN[$key])) {
            return '/[' . self::NOT_WRITTEN[$key] . ']/u';
        }
        if (!isset(self::LETTERS[$key])) {
            return null;
        }

        return "/[^'\\p{M}" . (self::PLAIN_LETTERS[$key] ?? 'a-z') . self::LETTERS[$key] . ']/u';
    }
}
