<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;

/**
 * Which letters a clean title, such as `{Series CleanTitle}`, is written with: as the title has them, or
 * as plain Latin letters, so `Café Straße` is `Cafe Strasse`.
 *
 * Each media manager writes its file names one of these ways, and a name Tabularr gives is the one the
 * media manager would give, because it would otherwise want to rename the file back. Sonarr 4 keeps the
 * letters. Sonarr 5 and Radarr write plain ones, and they differ in three letters of Icelandic and Old
 * English. A letter of another alphabet, such as a Greek or a Cyrillic one, always stays, and so does a
 * mark that is a character of its own after its letter.
 *
 * The table holds what Radarr 7.0.3 and Sonarr 5.0.0.2742 wrote for 4,280 letters in the lab, which
 * `tests/Fixtures/clean-title-letters.json` keeps, and Radarr 6.3 answered as Radarr 7 did.
 */
enum CleanTitleLetters
{
    case AsWritten;
    case Sonarr5;
    case Radarr;

    /** The letters Sonarr 5 changes and Radarr keeps. */
    private const array SONARR_5_ONLY = ['Ð' => 'D', 'ð' => 'd', 'þ' => 'th'];

    /** Each plain text with the letters it is written for. */
    private const array PLAIN = [
        'A' => 'ÀÁÂÃÄÅĀĂĄǍǞǠǺȀȂȦȺᴀḀẠẢẤẦẨẪẬẮẰẲẴẶⱯ',
        'a' => 'àáâãäåāăąǎǟǡǻȁȃȧɐᶏḁẚạảấầẩẫậắằẳẵặₐⱥ',
        'AA' => 'Ꜳ',
        'aa' => 'ꜳ',
        'AE' => 'ÆǢǼᴁ',
        'ae' => 'æǣǽᴂ',
        'AO' => 'Ꜵ',
        'ao' => 'ꜵ',
        'AU' => 'Ꜷ',
        'au' => 'ꜷ',
        'AV' => 'ꜸꜺ',
        'av' => 'ꜹꜻ',
        'AY' => 'Ꜽ',
        'ay' => 'ꜽ',
        'B' => 'ƁƂɃʙᴃḂḄḆ',
        'b' => 'ƀƃɓᵬᶀḃḅḇ',
        'C' => 'ÇĆĈĊČƇȻᴄḈꜾ',
        'c' => 'çćĉċčƈȼɕḉↄꜿ',
        'D' => 'ĎĐƊƋǅǲᴅḊḌḎḐḒꝹ',
        'd' => 'ďđƌȡɖɗᵭᶁᶑḋḍḏḑḓꝺ',
        'DZ' => 'ǄǱ',
        'dz' => 'ǆǳ',
        'E' => 'ÈÉÊËĒĔĖĘĚƎƐȄȆȨɆᴇḔḖḘḚḜẸẺẼẾỀỂỄỆⱻ',
        'e' => 'èéêëēĕėęěǝȅȇȩɇɘɛᶒᶓḕḗḙḛḝẹẻẽếềểễệₑⱸ',
        'ET' => 'Ꝫ',
        'et' => 'ꝫ',
        'F' => 'ƑḞꜰꝻ',
        'f' => 'ƒᵮᶂḟꝼ',
        'ff' => 'ﬀ',
        'ffi' => 'ﬃ',
        'ffl' => 'ﬄ',
        'fi' => 'ﬁ',
        'fl' => 'ﬂ',
        'G' => 'ĜĞĠĢƓǤǦǴɢʛḠꝽ',
        'g' => 'ĝğġģǥǧǵɠɡᵷᵹᶃḡ',
        'H' => 'ĤĦȞʜḢḤḦḨḪⱧ',
        'h' => 'ĥħȟɥɦʮʯḣḥḧḩḫẖⱨ',
        'hv' => 'ƕ',
        'I' => 'ÌÍÎÏĨĪĬĮİƗǏȈȊɪḬḮỈỊ',
        'i' => 'ìíîïĩīĭįıǐȉȋɨᴉᵢᶖḭḯỉị',
        'IJ' => 'Ĳ',
        'ij' => 'ĳ',
        'IS' => 'Ꝭ',
        'is' => 'ꝭ',
        'J' => 'ĴɈᴊ',
        'j' => 'ĵǰȷɉɟʄʝⱼ',
        'K' => 'ĶƘǨᴋḰḲḴⱩꝀꝂꝄ',
        'k' => 'ķƙǩʞᶄḱḳḵⱪꝁꝃꝅ',
        'L' => 'ĹĻĽĿŁǈȽʟᴌḶḸḺḼⱠⱢꝈꞀ',
        'l' => 'ĺļľŀłƚȴɫɬɭᶅḷḹḻḽⱡꝉꞁ',
        'LJ' => 'Ǉ',
        'lj' => 'ǉ',
        'M' => 'ƜᴍḾṀṂⱮ',
        'm' => 'ɯɰɱᵯᶆḿṁṃ',
        'N' => 'ÑŃŅŇƝǋǸȠɴᴎṄṆṈṊ',
        'n' => 'ñńņňƞǹȵɲɳᵰᶇṅṇṉṋ',
        'NJ' => 'Ǌ',
        'nj' => 'ǌ',
        'O' => 'ÒÓÔÕÖØŌŎŐƆƟƠǑǪǬǾȌȎȪȬȮȰᴏᴐṌṎṐṒỌỎỐỒỔỖỘỚỜỞỠỢꝊꝌ',
        'o' => 'òóôõöøōŏőơǒǫǭǿȍȏȫȭȯȱɔɵᴑᴓᶗṍṏṑṓọỏốồổỗộớờởỡợₒⱺꝋꝍ',
        'OE' => 'Œɶ',
        'oe' => 'œᴔ',
        'OI' => 'Ƣ',
        'oi' => 'ƣ',
        'OO' => 'Ꝏ',
        'oo' => 'ꝏ',
        'OU' => 'Ȣᴕ',
        'ou' => 'ȣ',
        'P' => 'ƤᴘṔṖⱣꝐꝒꝔ',
        'p' => 'ƥᵱᵽᶈṕṗꝑꝓꝕ',
        'Q' => 'ꝖꝘ',
        'q' => 'ɋʠꝗꝙ',
        'R' => 'ŔŖŘȐȒɌʀʁᴙᴚṘṚṜṞⱤꞂ',
        'r' => 'ŕŗřȑȓɍɹɺɻɼɽɾɿᵣᵲᵳᶉṙṛṝṟⱹꞃ',
        'S' => 'ŚŜŞŠȘṠṢṤṦṨꜱꞄ',
        's' => 'śŝşšſșȿʂᵴᶊṡṣṥṧṩẛẜẝꞅ',
        'SS' => 'ẞ',
        'ss' => 'ß',
        'st' => 'ﬆ',
        'T' => 'ŢŤŦƬƮȚȾᴛṪṬṮṰꞆ',
        't' => 'ţťŧƫƭțȶʇʈᵵṫṭṯṱẗⱦꞇ',
        'th' => 'ᵺ',
        'TZ' => 'Ꜩ',
        'tz' => 'ꜩ',
        'U' => 'ÙÚÛÜŨŪŬŮŰŲƯǓǕǗǙǛȔȖᴜṲṴṶṸṺỤỦỨỪỬỮỰ',
        'u' => 'ùúûüũūŭůűųưǔǖǘǚǜȕȗᴝᵤᶙṳṵṷṹṻụủứừửữự',
        'ue' => 'ᵫ',
        'um' => 'ꝸ',
        'V' => 'ƲɅᴠṼṾꝞ',
        'v' => 'ʋʌᵥᶌṽṿⱱⱴꝟ',
        'VY' => 'Ꝡ',
        'vy' => 'ꝡ',
        'W' => 'ŴᴡẀẂẄẆẈⱲ',
        'w' => 'ŵʍẁẃẅẇẉẘⱳ',
        'X' => 'ẊẌ',
        'x' => 'ᶍẋẍₓ',
        'Y' => 'ÝŶŸƳȲɎʏẎỲỴỶỸỾ',
        'y' => 'ýÿŷƴȳɏʎẏẙỳỵỷỹỿ',
        'Z' => 'ŹŻŽƵȤᴢẐẒẔⱫ',
        'z' => 'źżžƶȥɀʐʑᵶᶎẑẓẕⱬ',
    ];

    /**
     * The way the media manager of a title of `$kind` writes its clean titles. `$managerType` is the
     * type of the connection that holds the title, or of the one that manages its library while none
     * does, and `$version` the version that connection was last seen at. A title with neither, and one
     * whose version nobody has seen yet, is written with plain letters, and a movie's are Radarr's.
     */
    public static function of(?MediaKind $kind, string $managerType, string $version): self
    {
        $plainSince = ConnectionTypes::find($managerType)->plainCleanTitlesSince ?? '';

        return match (true) {
            $version !== '' && $plainSince !== '' && version_compare($version, $plainSince, '<') => self::AsWritten,
            $kind === MediaKind::Movie => self::Radarr,
            default                    => self::Sonarr5,
        };
    }

    public function write(string $title): string
    {
        if ($this === self::AsWritten || preg_match('/[\x80-\xFF]/', $title) !== 1) {
            return $title;
        }

        return strtr($title, self::table($this === self::Sonarr5));
    }

    /**
     * The plain text of each letter, Sonarr 5's or Radarr's, each built once, because a rename over a
     * library writes a clean title for every file.
     *
     * @return array<string, string>
     */
    private static function table(bool $sonarr5): array
    {
        /** @var array<int, array<string, string>> $tables */
        static $tables = [];
        if (!isset($tables[(int) $sonarr5])) {
            $table = [];
            foreach (self::PLAIN as $plain => $letters) {
                foreach (mb_str_split($letters) as $letter) {
                    $table[$letter] = $plain;
                }
            }
            $tables[0] = $table;
            $tables[1] = [...$table, ...self::SONARR_5_ONLY];
        }

        return $tables[(int) $sonarr5];
    }
}
