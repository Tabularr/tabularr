<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * Tells Croatian, Serbian, and Bosnian apart by how a text spells and which words it picks.
 *
 * The three share nearly every common word, so a list of words separates them only in a long text.
 * Two habits decide sooner. Serbian writes `e` where Croatian and Bosnian write `ije` or `je`, as in
 * `vreme` and `vrijeme`, and that shows in every form of the word, listed or not. Croatian says
 * `tko`, `netko`, and `točno` where Serbian and Bosnian say `ko`, `neko`, and `tačno`. Bosnian is
 * therefore the text that spells as Croatian does and picks the words that Serbian does.
 */
final class SerboCroatianForms
{
    /** Beginnings of words that Croatian and Bosnian write with `ije` or `je`. */
    private const string IJE = '/^(?:po|na|u|iz|raz|pri|ne|do|od|za|s|o)?(?:vrijem|lijep|ljep|cijel|dijel|dijet|djec|djev|djel|riječ|uvijek|vijest|svijet|svjet'
        . '|smije[šmt]|smjel|smjet|mjest|vjer[auoen]|čovječ|čovjek|mjesec|pjes|pjev|sjeć|sjed[ien]|sjest|vidje|voljel|živje|htje|nedjelj|tjedn|sljed|slijed|gdje|ovdje|ondje|dvije'
        . '|mlijek|bijel|bijes|rijek|riješ|rješ|cijen|zahtij|primijet|razumije|savjet|osjeć|osjet|vjetar|snijeg|tijel|sjever|mijenj|lijev|lijek|liječ|ljet[ouan]'
        . '|vjenč|prije$|poslije$|bježa|bježi|vrijed|stijen|zvijezd|zapovijed|smiješ|nasmij|ljekar|umrije|razmjen|primjer)/u';

    /** Beginnings of the same words as Serbian writes them. */
    private const string E = '/^(?:po|na|u|iz|raz|pri|ne|do|od|za|s|o)?(?:vreme$|lep[aoieu]?$|lepš|ceo$|cel[auoe]$|del[aou]$|dete$|deteta|detet|deca|dece|decu|deci|decom|devoj|reč$|rečima|uvek|vesti?$'
        . '|svet$|sveta$|svetu$|smem$|smeš$|smemo$|smete$|mest[oau]$|ver(?:uj|ova)|čovek|čoveč|mesec|pesm|peva|seća[mšj]|sede[ot]|sedi[mšt]?$|vide[ot]$|videl|vole[ot]$|volel|žive[ot]$|živel|hte[ot]$|htel|nedelj'
        . '|sled|gde|ovde|onde|dve$|mlek|bes$|besan|rek[aeiou]$|reši|reše|razume|savet|oseć|oset|vetar|sneg|telo$|tela$|sever|menja|lev[aoiu]$|lek$|lekar|leto$|leta$|venča|pre$|posle$|beži|bežanj'
        . '|vredi|zvezd|smeš|nasmej|umre[ot]$|primer)/u';

    /** The words and beginnings of words that Croatian picks, and Bosnian and Serbian do not. */
    private const string CROATIAN = '/^(?:tko|netko|nitko|svatko|itko|točno|točan|točn[aeiou]|netočn|tjed(?:an|n[aeiu]|nima)|glazb|tisuć|obitelj|kruh|vlak|kolodvor|liječnik|sustav|zrakoplov|tvrtk|nazočn|ravnatelj|redatelj|kazališt'
        . '|povijest|juh[aeu]|siječn|veljač|ožujk|travnj|svibnj|lipnj|srpnj|rujn|listopad|studen[io]|prosin|nogomet|žlic|mobitel|nju?zin?|njezin|gospodarstv|opće$|sveučilišt|zemljovid)/u';

    /** The words and beginnings of words that Serbian and Bosnian pick, and Croatian does not. */
    private const string SERBIAN = '/^(?:šta|ko|neko|niko|svako|iko|tačno|tačan|tačn[aeiou]|netačn|hiljad|sedmic|muzik|porodic|hljeb|hleb|voz(?:a|om|u)?|kafu|kafa|kafe|supa|supu|istorij|historij|ljekar|lekar|sistem|učestv|izvin|januar|februar|aprila?|juna?|jula?|avgust|septemb|oktob|novemb|decemb|fudbal|kompanij|fabrik|uslov|bioskop|pozorišt|direktor)$/u';

    /** Words of one kind that a text must hold for each of the other kind before the kind says anything. */
    private const float CLEAR_LEAD = 2.5;

    /** Words that Croatian does not pick, below which a text says nothing of Bosnian, and from which it is Bosnian. */
    private const int MIN_WORDS = 2;
    private const int FULL_WORDS = 8;

    /** Words only Croatian picks that a text must hold before it is Croatian rather than Bosnian. */
    private const int CROATIAN_WORDS = 3;

    private function __construct() {}

    /** The language of the two whose spelling a normalized word has, `HR` or `SR`, or null when it says neither. */
    public static function spelledAs(string $word): ?string
    {
        $ije = preg_match(self::IJE, $word) === 1;
        if ($ije !== (preg_match(self::E, $word) === 1)) {
            return $ije ? 'HR' : 'SR';
        }

        return null;
    }

    /**
     * Whether a text that spells as Croatian and Bosnian do is the one or the other, and how sure that
     * is from 0 to 1. Null for a text that does not spell so, which is Serbian or too short to say.
     *
     * @param array<array-key, int> $wordCounts how often each normalized word occurred
     * @return array{string, float}|null `HR` or `BS`, and the certainty
     */
    public static function croatianOrBosnian(array $wordCounts): ?array
    {
        $ije = 0;
        $e = 0;
        $serbian = 0;
        $croatian = 0;
        foreach ($wordCounts as $word => $count) {
            $word = (string) $word;
            $spelling = self::spelledAs($word);
            $ije += $spelling === 'HR' ? $count : 0;
            $e += $spelling === 'SR' ? $count : 0;
            $serbian += preg_match(self::SERBIAN, $word) === 1 ? $count : 0;
            $croatian += preg_match(self::CROATIAN, $word) === 1 ? $count : 0;
        }
        if ($ije === 0 || $ije < self::CLEAR_LEAD * $e) {
            return null;
        }
        if ($serbian >= self::MIN_WORDS && $serbian >= self::CLEAR_LEAD * $croatian) {
            return ['BS', min(1.0, (float) ($serbian - self::MIN_WORDS) / (self::FULL_WORDS - self::MIN_WORDS))];
        }
        if ($croatian < self::CLEAR_LEAD * $serbian) {
            return ['HR', 0.0];
        }

        return ['HR', min(1.0, (float) $croatian / self::CROATIAN_WORDS)];
    }
}
