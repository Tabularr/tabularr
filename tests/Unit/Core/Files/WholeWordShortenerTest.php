<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileNameTitleKind;
use App\Core\Files\MountTable;
use App\Core\Files\NameLengthUnit;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\TitleCutRules;
use App\Core\Files\WholeWordFit;
use App\Core\Files\WholeWordShortener;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see WholeWordShortener} cuts a title only after a whole word, keeps at least the fewest
 * characters the rules ask for, never cuts a title no longer than that, keeps every protected
 * token, and cuts the show's title only when the rules allow it and only once the episode title
 * is at its fewest characters. A slow, simple answer checks the cut for every limit.
 */
final class WholeWordShortenerTest extends TestCase
{
    private const string FOLDER = '/tv/Show/Season 01';

    private static function fit(string $name, int $limit, ?TitleCutRules $rules = null, bool $pairedSidecar = false, HostPlatform $host = HostPlatform::Linux): WholeWordFit
    {
        return new WholeWordShortener($host)->fit(self::FOLDER, $name, [], $pairedSidecar, $limit, '', $rules ?? new TitleCutRules(3, false, 3));
    }

    /**
     * A word ends at a space, the wide space U+3000, a dot, or an underscore, so a title joined by
     * any of them is cut after a whole word.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function wordSeparators(): iterable
    {
        yield 'a space' => ['One Two Three Four Five Six', 'One Two Three Four...'];
        yield 'the wide space' => ["誰も\u{3000}知らない\u{3000}長い\u{3000}旅の\u{3000}終わりに\u{3000}ついに", "誰も\u{3000}知らない\u{3000}長い\u{3000}旅の..."];
        yield 'a dot' => ['One.Two.Three.Four.Five.Six', 'One.Two.Three.Four...'];
        yield 'an underscore' => ['One_Two_Three_Four_Five_Six', 'One_Two_Three_Four...'];
    }

    #[DataProvider('wordSeparators')]
    public function testAWordEndsAtASpaceAWideSpaceADotOrAnUnderscore(string $title, string $expected): void
    {
        $name = 'Show - S01E01 - ' . $title . ' [WEBDL-1080p]-GRP.mkv';
        $cut = 'Show - S01E01 - ' . $expected . ' [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, MountMapResolver::utf16Length(self::FOLDER . '/' . $cut) + strlen('.en.forced'));

        self::assertSame($cut, $fit->fittedName);
        self::assertSame([self::characters($title), self::characters(substr($expected, 0, -3))], [$fit->titleCharacters, $fit->titleCharactersKept]);
        self::assertFalse($fit->titleInCharacters);
    }

    /**
     * A title with no space, dot, or underscore is cut after a whole character, a character being
     * what a reader sees as one, so a Thai vowel mark stays with its letter, the cut name is valid
     * UTF-8, and it keeps every protected token and its extension. A slow, simple answer finds the
     * most characters that fit for each limit.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function titlesWithoutSpaces(): iterable
    {
        $japanese = '誰も知らない長い旅の終わりについに家に帰ってきたあの夜の物語をもう一度だけ語ろう';
        $thai = 'การเดินทางอันยาวนานกลับบ้านผ่านทะเลทรายสู่เมืองเก่าในยามรุ่งอรุณ';
        foreach ([0, 7, 20, 33] as $over) {
            yield "Japanese, {$over} past the fewest" => [$japanese, $over];
            yield "Thai, {$over} past the fewest" => [$thai, $over];
        }
    }

    #[DataProvider('titlesWithoutSpaces')]
    public function testATitleWithoutSpacesIsCutAfterAWholeCharacter(string $title, int $over): void
    {
        $name = 'Show - S01E01 - ' . $title . ' [WEBDL-1080p]-GRP.mkv';
        preg_match_all('/\X/u', $title, $characters);
        $characters = $characters[0];
        $kept = 3 + $over;
        $expected = 'Show - S01E01 - ' . implode('', array_slice($characters, 0, $kept)) . '... [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, MountMapResolver::utf16Length(self::FOLDER . '/' . $expected) + strlen('.en.forced'));

        self::assertSame($expected, $fit->fittedName);
        self::assertTrue($fit->titleInCharacters);
        self::assertSame([count($characters), $kept], [$fit->titleCharacters, $fit->titleCharactersKept]);
        self::assertTrue(mb_check_encoding((string) $fit->fittedName, 'UTF-8'));
        self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen((string) $fit->fittedName));
    }

    /** A title without spaces of no more characters than its floor is never cut. */
    public function testATitleWithoutSpacesOfNoMoreCharactersThanTheFewestIsNeverCut(): void
    {
        $name = 'Show - S01E01 - 長い旅 [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, 20);

        self::assertNull($fit->fittedName);
        self::assertTrue($fit->titleInCharacters);
        self::assertFalse($fit->titleCanBeCut());
    }

    /**
     * A scene name keeps its episode number, year, quality, source, codec, and release group, so
     * its title is cut at a dot between the title's words, and a cut name fitted again at the
     * same limit is left as it is.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function sceneNames(): iterable
    {
        yield 'an episode joined by dots' => [
            'Show.S01E01.The.Very.Long.Episode.Title.Goes.Here.And.On.Again.1080p.WEB.x264-GRP.mkv',
            'Show.S01E01.The.Very.Long.Episode...1080p.WEB.x264-GRP.mkv',
        ];
        yield 'an episode with a service and audio' => [
            'Show.S01E01.The.Very.Long.Episode.Title.Goes.Here.1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv',
            'Show.S01E01.The.Very.Long...1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv',
        ];
        yield 'a movie joined by dots' => [
            'The.Very.Long.Movie.Title.About.Many.Things.2019.1080p.BluRay.x264-GRP.mkv',
            'The.Very.Long.Movie...2019.1080p.BluRay.x264-GRP.mkv',
        ];
        yield 'a name joined by underscores' => [
            'Some_Long_Show_Name_S01E01_The_Episode_Title_Goes_On_1080p_WEB_x264-GRP.mkv',
            'Some_Long_Show_Name_S01E01_The_Episode_Title..._1080p_WEB_x264-GRP.mkv',
        ];
    }

    #[DataProvider('sceneNames')]
    public function testASceneNameIsCutAtADotInsideItsTitleAndKeepsEverythingElse(string $name, string $expected): void
    {
        $fit = self::fit($name, self::limitFor($expected));

        self::assertSame($expected, $fit->fittedName);
        self::assertFalse($fit->titleInCharacters);
        self::assertSame($expected, self::fit($expected, self::limitFor($expected))->fittedName, 'a second run changes nothing');
    }

    /**
     * Sonarr's and Radarr's default formats write the quality without brackets, as in
     * "WEBDL-1080p Proper" or "Bluray-1080p", and a cut keeps it whole after the cut title.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function defaultFormatNames(): iterable
    {
        yield 'Sonarr' => [
            'Show - S01E01 - One Two Three Four Five Six WEBDL-1080p Proper.mkv',
            'Show - S01E01 - One Two Three... WEBDL-1080p Proper.mkv',
        ];
        yield 'Sonarr, a daily episode' => [
            'Show - 2024-03-15 - One Two Three Four Five Six HDTV-720p.mkv',
            'Show - 2024-03-15 - One Two Three... HDTV-720p.mkv',
        ];
        yield 'Radarr' => [
            'A Movie Title of Many Words (2009) Bluray-1080p.mkv',
            'A Movie Title... (2009) Bluray-1080p.mkv',
        ];
        yield 'Radarr, a remux' => [
            'A Movie Title of Many Words (2009) Remux-2160p.mkv',
            'A Movie Title... (2009) Remux-2160p.mkv',
        ];
    }

    #[DataProvider('defaultFormatNames')]
    public function testADefaultFormatNameKeepsItsQualityWhole(string $name, string $expected): void
    {
        $fit = self::fit($name, self::limitFor($expected));

        self::assertSame($expected, $fit->fittedName);
        self::assertSame($expected, self::fit($expected, self::limitFor($expected))->fittedName, 'a second run changes nothing');
    }

    /** A short movie title before a quality without brackets is the title, and the quality is never cut. */
    public function testAShortMovieTitleIsNeverSwappedForItsQuality(): void
    {
        $fit = self::fit('Up (2009) Bluray-1080p.mkv', 20, new TitleCutRules(1, false, 1));

        self::assertNull($fit->fittedName);
        self::assertTrue($fit->titleInCharacters, 'the title is the one word "Up"');
        self::assertSame(2, $fit->titleCharacters);
    }

    /** A title in letters that are not Latin, with no digit, cannot be holding a quality, so it is cut after a character with nothing protected after it. */
    public function testATitleOfNoLatinLetterIsCutAfterACharacterWithNothingAfterIt(): void
    {
        $name = 'Show - S01E01 - 誰も知らない長い旅の終わりについに家に帰ってきた.mkv';

        $fit = self::fit($name, MountMapResolver::utf16Length(self::FOLDER . '/Show - S01E01 - 誰も知らない....mkv') + strlen('.en.forced'));

        self::assertSame('Show - S01E01 - 誰も知らない....mkv', $fit->fittedName);
    }

    /**
     * A cut never gives a name longer than the one it had. Keeping the 16 characters of "Alpha
     * Beta Gamma" from "Alpha Beta Gamma I" drops " I" and adds "...", so that cut is never made,
     * and the counts the folder advice reads are those of the whole name.
     */
    public function testACutIsNeverLongerThanTheNameItHad(): void
    {
        $name = 'Show - S01E01 - Alpha Beta Gamma I [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor($name) - 1, new TitleCutRules(16, false, 3));

        self::assertNull($fit->fittedName);
        self::assertTrue($fit->fewestWouldNotBeShorter);
        self::assertFalse($fit->titleCanBeCut());
        self::assertSame($fit->pathUnits, $fit->fewestPathUnits, 'the name at its fewest characters is the name itself');
        self::assertSame($fit->lossForWholeName(), $fit->lossAtFloors());
    }

    /** With a floor of 10 characters, the same title is cut to "Alpha Beta", which is shorter, and never to 3 words. */
    public function testACutThatIsNotShorterIsPassedOverForOneThatIs(): void
    {
        $name = 'Show - S01E01 - Alpha Beta Gamma I [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor($name) - 1, new TitleCutRules(10, false, 3));

        self::assertSame('Show - S01E01 - Alpha Beta... [WEBDL-1080p]-GRP.mkv', $fit->fittedName);
        self::assertLessThan(strlen($name), strlen((string) $fit->fittedName));
    }

    /**
     * For every title of short words and every limit, a fitted name is never longer than the name
     * it came from, in bytes or in UTF-16 units.
     *
     * @return iterable<string, array{string}>
     */
    public static function titlesOfShortWords(): iterable
    {
        yield 'one letter last' => ['Alpha Beta Gamma I'];
        yield 'two letters last' => ['Alpha Beta Gamma Io'];
        yield 'dots and one letter' => ['A.B.C.D.E'];
        yield 'one letter each' => ['A B C D E F G'];
        yield 'two Thai characters' => ['ก ข ค ง'];
    }

    #[DataProvider('titlesOfShortWords')]
    public function testAFittedNameIsNeverLongerThanTheName(string $title): void
    {
        $name = 'Show - S01E01 - ' . $title . ' [WEBDL-1080p]-GRP.mkv';
        foreach ([1, 2, 3] as $fewest) {
            foreach (range(self::limitFor($name) - 12, self::limitFor($name)) as $limit) {
                $fitted = self::fit($name, $limit, new TitleCutRules($fewest, false, 3))->fittedName;
                if ($fitted !== null && $fitted !== $name) {
                    self::assertLessThan(strlen($name), strlen($fitted), "{$fewest} {$limit}");
                    self::assertLessThan(MountMapResolver::utf16Length($name), MountMapResolver::utf16Length($fitted), "{$fewest} {$limit}");
                }
            }
        }
    }

    /**
     * On a Windows host a name holds 255 UTF-16 units, as NTFS counts, so a name of three-byte
     * letters whose path is within the limit is kept up to 255 letters, and a cut one keeps the
     * room for a subtitle in units rather than in bytes.
     */
    public function testOnWindowsANameIsKeptOrCutByUtf16Units(): void
    {
        $words = str_repeat('物語 ', 40) . str_repeat('語', 60);
        $name = 'Show - S01E01 - ' . $words . ' [WEBDL-1080p]-GRP.mkv';
        self::assertGreaterThan(255, strlen($name));
        self::assertLessThanOrEqual(255, MountMapResolver::utf16Length($name));

        self::assertSame($name, self::fit($name, 400, host: HostPlatform::Windows)->fittedName, 'NTFS holds the name');
        $onLinux = self::fit($name, 400);
        self::assertNotSame($name, $onLinux->fittedName, 'ext4 does not');
        self::assertLessThanOrEqual(245, strlen((string) $onLinux->fittedName));

        $cut = self::fit($name, 250, host: HostPlatform::Windows);
        self::assertNotNull($cut->fittedName);
        self::assertGreaterThan(255, strlen($cut->fittedName), 'a cut on Windows is not held to 255 bytes');
        self::assertLessThanOrEqual(250 - 10, MountMapResolver::utf16Length(self::FOLDER . '/' . $cut->fittedName));
    }

    /**
     * A Windows host that writes to a network share counts a name in bytes, because the Linux
     * server behind a Samba share holds 255 bytes, so a Cyrillic name of 219 letters whose path is
     * within the limit is cut on the share, and the same name on a local drive, which counts the
     * UTF-16 units NTFS counts, is kept.
     */
    public function testOnWindowsANameOnANetworkShareIsCountedInBytes(): void
    {
        $name = 'Show - S01E01 - ' . str_repeat('Долгая дорога ', 13) . '[WEBDL-1080p]-GRP.mkv';
        self::assertSame(219, MountMapResolver::utf16Length($name));
        $shares = new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => $root === 'Z:\\' ? 4 : 3);
        $shortener = new WholeWordShortener(HostPlatform::Windows, $shares);
        $rules = new TitleCutRules(3, false, 3);

        $local = $shortener->fit('C:\\media\\tv\\Show\\Season 01', $name, [], false, 400, '', $rules);
        self::assertSame($name, $local->fittedName, 'NTFS holds 255 units');
        self::assertSame(NameLengthUnit::Utf16Units, $local->unit);

        foreach (['\\\\nas\\tv\\Show\\Season 01', 'Z:\\tv\\Show\\Season 01'] as $folder) {
            $share = $shortener->fit($folder, $name, [], false, 400, '', $rules);
            self::assertNotNull($share->fittedName, $folder);
            self::assertNotSame($name, $share->fittedName, $folder);
            self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen($share->fittedName), $folder);
            self::assertSame(NameLengthUnit::Bytes, $share->unit, $folder);
        }
    }

    /** The folder Tabularr writes to decides the count, not the folder a Windows client sees through a path mapping. */
    public function testTheHostFolderDecidesTheCountWhenItDiffersFromTheClientFolder(): void
    {
        $name = 'Show - S01E01 - ' . str_repeat('Долгая дорога ', 13) . '[WEBDL-1080p]-GRP.mkv';
        $shares = new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => 3);

        $fit = new WholeWordShortener(HostPlatform::Windows, $shares)
            ->fit('C:\\media\\tv\\Show\\Season 01', $name, [], false, 400, '', new TitleCutRules(3, false, 3), '\\\\nas\\tv\\Show\\Season 01');

        self::assertSame(NameLengthUnit::Bytes, $fit->unit);
        self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen((string) $fit->fittedName));
    }

    /** How many characters `$text` holds, a character being what a reader sees as one. */
    private static function characters(string $text): int
    {
        return (int) preg_match_all('/\X/u', $text);
    }

    /** The limit at which `$name` fits exactly, with the 10 characters a `.en.forced.srt` needs beyond `.mkv`. */
    private static function limitFor(string $name): int
    {
        return strlen(self::FOLDER . '/' . $name) + strlen('.en.forced');
    }

    public function testANameThatFitsIsKept(): void
    {
        $name = 'Show - S01E01 - Pilot [WEBDL-1080p]-GRP.mkv';
        $fit = self::fit($name, 300);

        self::assertSame($name, $fit->fittedName);
        self::assertFalse($fit->shortened());
        self::assertSame(FileNameTitleKind::Episode, $fit->titleKind);
    }

    /**
     * A name a file name can hold is kept when its path is within the limit, because the task
     * shortens paths: a name in an alphabet of two or three bytes a letter comes close to the
     * 255 bytes a file name holds long before its path is long.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesNearTheByteLimitOnAShortPath(): iterable
    {
        yield 'a title with no space, three bytes a letter' => ['Show - S01E01 - ' . str_repeat('ก', 70) . ' [WEBDL-1080p]-GRP.mkv'];
        yield 'a title of many words, two bytes a letter' => ['Show - S01E01 - ' . str_repeat('Долгая дорога домой ', 5) . 'Долгая дорога [WEBDL-1080p]-GRP.mkv'];
        yield 'a name of exactly 255 bytes' => ['Show - S01E01 - ' . str_repeat('ก', 71) . ' xxx [WEBDL-1080p]-GRP.mkv'];
    }

    #[DataProvider('namesNearTheByteLimitOnAShortPath')]
    public function testANameWhosePathIsWithinTheLimitIsKeptHoweverCloseItsBytesComeTo255(string $name): void
    {
        self::assertGreaterThan(245, strlen($name), 'the name with a .en.forced.srt beside it is past 255 bytes');
        self::assertLessThanOrEqual(255, strlen($name));

        $fit = self::fit($name, 259);

        self::assertSame($name, $fit->fittedName, 'a path within the limit needs no shorter name');
        self::assertFalse($fit->shortened());
    }

    public function testACutNameStillLeavesRoomInItsBytesForASubtitleBesideIt(): void
    {
        // The path is past the limit, so the name is cut, and a cut name keeps the byte room too.
        $name = 'Show - S01E01 - ' . str_repeat('Долгая дорога домой ', 5) . 'Долгая дорога [WEBDL-1080p]-GRP.mkv';
        $fit = self::fit($name, 100);

        self::assertNotNull($fit->fittedName);
        self::assertTrue($fit->shortened());
        self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen((string) $fit->fittedName));
        self::assertLessThanOrEqual(100 - strlen('.en.forced'), mb_strlen(self::FOLDER . '/' . $fit->fittedName));
    }

    /**
     * For every limit between the shortest and the whole name, the cut keeps the most whole
     * words that fit, which a slow, simple answer finds by trying each count of words.
     *
     * @return iterable<string, array{int}>
     */
    public static function limits(): iterable
    {
        $base = self::limitFor('Show - S01E01 - One Two... [WEBDL-1080p]-GRP.mkv');
        foreach (range($base - 3, $base + 40) as $limit) {
            yield (string) $limit => [$limit];
        }
    }

    #[DataProvider('limits')]
    public function testTheCutKeepsTheMostWholeWordsThatFit(int $limit): void
    {
        $words = ['One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven'];
        $name = 'Show - S01E01 - ' . implode(' ', $words) . ' [WEBDL-1080p]-GRP.mkv';
        $fit = self::fit($name, $limit, new TitleCutRules(1, false, 3));

        $expected = null;
        for ($kept = count($words); $kept >= 1; $kept--) {
            $candidate = 'Show - S01E01 - ' . implode(' ', array_slice($words, 0, $kept)) . ($kept < count($words) ? '...' : '') . ' [WEBDL-1080p]-GRP.mkv';
            if (self::limitFor($candidate) <= $limit) {
                $expected = $candidate;
                break;
            }
        }
        self::assertSame($expected, $fit->fittedName);
    }

    /**
     * A floor of 10 characters keeps "One Two Three", the first whole words that reach 10
     * characters, because "One Two" has only 7, so a limit that only "One Two..." fits fails.
     */
    public function testATitleNeverKeepsFewerCharactersThanItsFloor(): void
    {
        $name = 'Show - S01E01 - One Two Three Four Five [WEBDL-1080p]-GRP.mkv';
        $rules = new TitleCutRules(10, false, 3);

        $fit = self::fit($name, self::limitFor('Show - S01E01 - One Two... [WEBDL-1080p]-GRP.mkv'), $rules);

        self::assertNull($fit->fittedName);
        self::assertSame([23, 13], [$fit->titleCharacters, $fit->titleCharactersKept]);
        self::assertSame(self::limitFor('Show - S01E01 - One Two Three... [WEBDL-1080p]-GRP.mkv') - strlen('.en.forced'), $fit->fewestPathUnits);
        self::assertSame(self::fit($name, 0, $rules)->fewestPathUnits - ($fit->pathLimit - $fit->reserveUnits), $fit->lossAtFloors());
        self::assertSame('Show - S01E01 - One Two Three... [WEBDL-1080p]-GRP.mkv', self::fit($name, self::limitFor('Show - S01E01 - One Two Three... [WEBDL-1080p]-GRP.mkv'), $rules)->fittedName);
    }

    /**
     * The floor counts characters, not words: with the default of 20, "A Journey Through" has 17
     * characters, so the title keeps "A Journey Through Another", the first whole words with 20 or
     * more, and a title of many short words keeps more of them than one of a few long words.
     */
    public function testTheFloorCountsCharactersAndTheCutEndsAfterAWholeWord(): void
    {
        $name = 'Show - S01E01 - A Journey Through Another World Raising Kids [WEBDL-1080p]-GRP.mkv';
        $rules = new TitleCutRules(20, false, 20);

        $fit = self::fit($name, 40, $rules);

        self::assertNull($fit->fittedName);
        self::assertSame([44, 25], [$fit->titleCharacters, $fit->titleCharactersKept]);
        self::assertSame(
            'Show - S01E01 - A Journey Through Another... [WEBDL-1080p]-GRP.mkv',
            self::fit($name, self::limitFor('Show - S01E01 - A Journey Through Another... [WEBDL-1080p]-GRP.mkv'), $rules)->fittedName,
        );
        self::assertSame(28, self::fit('Show - S01E01 - Extraordinarily Unbelievable Circumstances [WEBDL-1080p]-GRP.mkv', 40, $rules)->titleCharactersKept, 'two long words reach the floor');
    }

    /** A title no longer than its floor is never cut, however many words it has. */
    public function testATitleNoLongerThanItsFloorIsNeverCut(): void
    {
        $name = 'Show - S01E01 - One Two Three [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor($name) - 1, new TitleCutRules(13, false, 3));

        self::assertNull($fit->fittedName);
        self::assertFalse($fit->titleCanBeCut());
        self::assertSame($fit->pathUnits, $fit->fewestPathUnits);
    }

    /** A word is what stands between spaces and holds a letter or a digit, so a lone dash is not one. */
    public function testADashOnItsOwnIsNotAWord(): void
    {
        $name = 'Show - S01E01 - Coda - Two - The Return of the King [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor('Show - S01E01 - Coda - Two - The... [WEBDL-1080p]-GRP.mkv'));

        self::assertSame('Show - S01E01 - Coda - Two - The... [WEBDL-1080p]-GRP.mkv', $fit->fittedName);
        self::assertSame([35, 16], [$fit->titleCharacters, $fit->titleCharactersKept]);
    }

    /** The part index of a split video is no word of the title, so a cut keeps it and counts the words around it. */
    public function testThePartIndexOfASplitVideoIsKept(): void
    {
        $name = 'Show - S01E01 - The Return of the King Part 1 [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor('Show - S01E01 - The Return of... Part 1 [WEBDL-1080p]-GRP.mkv'));

        self::assertSame('Show - S01E01 - The Return of... Part 1 [WEBDL-1080p]-GRP.mkv', $fit->fittedName);
        self::assertSame([22, 13], [$fit->titleCharacters, $fit->titleCharactersKept]);
    }

    /** The separators after the last word kept go, so a cut never ends in "-..." or ",...". */
    public function testTheCutDropsTheSeparatorsAfterTheLastWord(): void
    {
        $name = 'Show - S01E01 - One, Two - Three, Four Five Six [x264].mkv';

        $fit = self::fit($name, self::limitFor('Show - S01E01 - One, Two - Three... [x264].mkv'));

        self::assertSame('Show - S01E01 - One, Two - Three... [x264].mkv', $fit->fittedName);
    }

    public function testEveryProtectedTokenStays(): void
    {
        $name = 'Show (2020) - S01E02E03 - 002 - Many Words In This Episode Title Here {tvdb-1}[WEBDL-1080p][EAC3 2.0] -GRP.mkv';

        $fit = self::fit($name, self::limitFor('Show (2020) - S01E02E03 - 002 - Many Words In... {tvdb-1}[WEBDL-1080p][EAC3 2.0] -GRP.mkv'));

        self::assertSame('Show (2020) - S01E02E03 - 002 - Many Words In... {tvdb-1}[WEBDL-1080p][EAC3 2.0] -GRP.mkv', $fit->fittedName);
    }

    public function testTheShowTitleStaysWholeWhenItsRuleIsOff(): void
    {
        $name = 'A Very Long Show Title of Many Words (2020) - S01E01 - One Two Three Four [x264].mkv';

        $fit = self::fit($name, self::limitFor('A Very Long... (2020) - S01E01 - One Two Three... [x264].mkv'));

        self::assertNull($fit->fittedName);
        self::assertSame([36, 36], [$fit->showCharacters, $fit->showCharactersKept]);
    }

    /** The show's title loses words only once the episode title is at its fewest characters, and keeps its own floor. */
    public function testTheShowTitleIsCutAfterTheEpisodeTitleWhenItsRuleIsOn(): void
    {
        $name = 'A Very Long Show Title of Many Words (2020) - S01E01 - One Two Three Four Five [x264].mkv';
        $rules = new TitleCutRules(13, true, 11);

        $fit = self::fit($name, self::limitFor('A Very Long Show... (2020) - S01E01 - One Two Three... [x264].mkv'), $rules);

        self::assertSame('A Very Long Show... (2020) - S01E01 - One Two Three... [x264].mkv', $fit->fittedName);
        self::assertSame([23, 13, 36, 16], [$fit->titleCharacters, $fit->titleCharactersKept, $fit->showCharacters, $fit->showCharactersKept]);
        self::assertNull(self::fit($name, self::limitFor('A Very... (2020) - S01E01 - One Two Three... [x264].mkv'), $rules)->fittedName, 'the show keeps its 11 characters');
    }

    public function testAMovieTitleIsCutAtWholeWords(): void
    {
        $name = 'The Very Long Title of a Movie About Many Things (1999) [Bluray-1080p]-GRP.mkv';

        $fit = self::fit($name, self::limitFor('The Very Long Title... (1999) [Bluray-1080p]-GRP.mkv'));

        self::assertSame('The Very Long Title... (1999) [Bluray-1080p]-GRP.mkv', $fit->fittedName);
        self::assertSame(FileNameTitleKind::Movie, $fit->titleKind);
        self::assertSame(0, $fit->showCharacters);
    }

    public function testASidecarIsNeverCut(): void
    {
        $name = 'Show - S01E01 - One Two Three Four Five.en.srt';

        $fit = new WholeWordShortener(HostPlatform::Linux)->fit(self::FOLDER, $name, null, true, strlen(self::FOLDER . '/' . $name) - 1, '', new TitleCutRules(1, true, 1));

        self::assertNull($fit->fittedName);
        self::assertTrue($fit->neverCut);
        self::assertSame(1, $fit->lossForWholeName());
    }

    /** A name cut once is left alone by a second run at the same limit. */
    public function testFittingTwiceChangesNothing(): void
    {
        $name = 'Show - S01E01 - One Two Three Four Five Six [x264].mkv';
        $limit = self::limitFor('Show - S01E01 - One Two Three Four... [x264].mkv');

        $once = (string) self::fit($name, $limit)->fittedName;

        self::assertSame($once, self::fit($once, $limit)->fittedName);
    }

    /**
     * The show's title the rules carry for every episode of the folder replaces a longer one, and
     * the episode title then keeps every word the path has room for, as the reported first episode
     * of Alya Sometimes Hides Her Feelings in Russian does when the folder's episodes all get the
     * show's title its second episode needs.
     */
    public function testTheSeriesShowTitleReplacesALongerOneAndTheEpisodeTitleKeepsWhatFits(): void
    {
        $name = 'Alya Sometimes Hides Her Feelings in... (2024) - S01E01 - 001 - [CMv2][WEBDL-1080p][8bit][x265][AAC 2.0][EN+JA] - Alya Hides Her Feelin... -LostYears.mkv';
        $series = 'Alya Sometimes Hides Her Feelings...';
        $expected = 'Alya Sometimes Hides Her Feelings... (2024) - S01E01 - 001 - [CMv2][WEBDL-1080p][8bit][x265][AAC 2.0][EN+JA] - Alya Hides Her Feelin... -LostYears.mkv';

        $fit = self::fit($name, self::limitFor($name) - 1, new TitleCutRules(12, true, 20, $series));

        self::assertSame($expected, $fit->fittedName);
        self::assertTrue($fit->showTitleMatchesSeries);
        self::assertSame([24, 24], [$fit->titleCharactersKept, $fit->titleCharacters], 'the episode title keeps every word');
        self::assertSame([33, 39], [$fit->showCharactersKept, $fit->showCharacters]);
        self::assertSame($series, $fit->showTitle);
    }

    /**
     * The folder's shared show's title replaces only a longer form of the same words: a show's
     * title that is already shorter, the same, another show's, or one the shared title would end in
     * the middle of a word keeps its own.
     *
     * @return iterable<string, array{string}>
     */
    public static function showTitlesTheSeriesTitleLeaves(): iterable
    {
        yield 'already shorter' => ['Arifureta - From...'];
        yield 'the same' => ['Arifureta - From Commonplace to...'];
        yield 'another show' => ['Another Show Entirely Here'];
        yield 'a word the cut would split' => ['Arifureta - From Commonplace toward Light'];
    }

    #[DataProvider('showTitlesTheSeriesTitleLeaves')]
    public function testTheSeriesShowTitleLeavesAShowTitleThatIsNotALongerFormOfIt(string $show): void
    {
        $name = $show . ' (2019) - S01E01 - Ep One [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, 300, new TitleCutRules(12, true, 3, 'Arifureta - From Commonplace to...'));

        self::assertSame($name, $fit->fittedName);
        self::assertFalse($fit->showTitleMatchesSeries);
    }

    /** With Shorten the Show's Title off, the shared show's title is never used. */
    public function testTheSeriesShowTitleIsNeverUsedWhenTheShowTitleIsNotCut(): void
    {
        $name = 'Arifureta - From Commonplace to World\'s Strongest (2019) - S01E01 - Ep One [WEBDL-1080p]-GRP.mkv';

        $fit = self::fit($name, 300, new TitleCutRules(12, false, 20, 'Arifureta - From Commonplace to...'));

        self::assertSame($name, $fit->fittedName);
        self::assertFalse($fit->showTitleMatchesSeries);
    }

    /** A fit names the show's title the fitted name has, which the run compares across a series. */
    public function testAFitNamesTheShowTitleOfTheFittedName(): void
    {
        $name = 'Alya Sometimes Hides Her Feelings in... (2024) - S01E02 - 002 - [CMv2][WEBDL-1080p][8bit][x265][AAC 2.0][EN+JA] - So Much for Childhood... -LostYears.mkv';

        $fit = self::fit($name, self::limitFor($name) - 1, new TitleCutRules(12, true, 20));

        self::assertSame('Alya Sometimes Hides Her Feelings...', $fit->showTitle);
        self::assertSame('Alya Sometimes Hides Her Feelings in...', $fit->currentShowTitle);
        self::assertFalse($fit->showTitleMatchesSeries);
    }

    public function testAFolderMeasuredOnTheClientCountsInTheLimit(): void
    {
        $name = 'Show - S01E01 - One Two Three Four Five Six [x264].mkv';
        $fit = new WholeWordShortener(HostPlatform::Linux)->fit('\\\\nas\\media\\tv\\Show\\Season 01', $name, [], false, 300, '', new TitleCutRules(3, false, 3));

        self::assertSame(strlen('\\\\nas\\media\\tv\\Show\\Season 01\\'), $fit->folderUnits);
        self::assertSame('.en.forced.srt', $fit->reserveSuffix);
        self::assertSame(10, $fit->reserveUnits);
    }
}
