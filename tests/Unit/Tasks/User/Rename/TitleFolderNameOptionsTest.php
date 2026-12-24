<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Files\TitleFolderCut;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Rename\TitleFolderNameOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The options of the two tasks that rename title folders: what each makes of a folder name, the
 * reason the name is kept for, and when a later run works it out again.
 */
final class TitleFolderNameOptionsTest extends TestCase
{
    private const string JOURNEY = 'A Journey Through Another World: Raising Kids While Adventuring (2024) {tvdb-442839}';

    private const array REPLACE = [TitleFolderNameOptions::REPLACE_CHARACTERS => true];

    private const array SHORTEN = [TitleFolderNameOptions::SHORTEN_TITLES => true];

    /** @param array<string, mixed> $options */
    private static function options(array $options = []): TitleFolderNameOptions
    {
        $run = new TaskRunOptions();
        $run->initialize([...TitleFolderNameOptions::DEFAULTS, ...$options]);
        $logger = self::createStub(LoggerInterface::class);

        return new TitleFolderNameOptions($run, new SpecialCharacterOptions($run, new StringUtils($logger), $logger));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function names(): iterable
    {
        yield 'neither option changes a name' => [[], 'Café ★ Life: A Title That Is Much Longer Than Fifty Characters (2020) {tvdb-1}', 'Café ★ Life: A Title That Is Much Longer Than Fifty Characters (2020) {tvdb-1}', ''];

        $characters = MediaTitleFolderChoice::REASON_CHARACTERS;
        yield 'a symbol becomes the replacement and an accented letter stays' => [self::REPLACE, 'Café ★ Life (2020) {tvdb-1}', 'Café _ Life (2020) {tvdb-1}', $characters];
        yield 'accented letters are replaced when asked' => [[...self::REPLACE, 'transliterate_accents' => true], 'Café Life (2020)', 'Cafe Life (2020)', $characters];
        yield 'a blank replacement leaves no doubled or trailing space' => [[...self::REPLACE, 'replacement_character' => ''], 'Lucky ★ Star ★ (2007) {tvdb-1}', 'Lucky Star (2007) {tvdb-1}', $characters];
        yield 'a title that is only a symbol stays' => [[...self::REPLACE, 'replacement_character' => ''], '★ (2007)', '★ (2007)', ''];
        yield 'a title that is only a symbol is never a name of dots, which is the folder above' => [[...self::REPLACE, 'replacement_character' => '.'], '★★', '★★', ''];
        yield 'a name of tags alone does not end in a space' => [[...self::REPLACE, 'replacement_character' => ' ', 'extra_characters' => [')']], '[REC] (2019)', '[REC] (2019', $characters];
        yield 'an ID tag survives every extra character' => [[...self::REPLACE, 'extra_characters' => ['{}[]-tvdb4=', 'i']], 'Wild-Life (2020) {tvdb-442839} [tmdbid=41]', 'W_l__L_fe (2020) {tvdb-442839} [tmdbid=41]', $characters];
        yield 'an ID tag in parentheses survives too, and a title in parentheses is cleaned' => [[...self::REPLACE, 'extra_characters' => ['-()', '4']], 'Wild-Life (Mal-4) (tvdbid-442) (imdb=tt0411)', 'Wild_Life _Mal___ (tvdbid-442) (imdb=tt0411)', $characters];
        yield 'an ID tag that opens the name survives too' => [[...self::REPLACE, 'extra_characters' => ['{-']], '{imdb-tt0111161} Wild-Life', '{imdb-tt0111161} Wild_Life', $characters];
        yield 'a cleaned name does not end in a dot' => [self::REPLACE, 'To Be Continued…', 'To Be Continued', $characters];
        yield 'a name with nothing to replace keeps its ending' => [self::REPLACE, 'S.W.A.T. (2017)', 'S.W.A.T. (2017)', ''];

        $length = MediaTitleFolderChoice::REASON_TITLE_LENGTH;
        yield 'a long title is cut after a whole word to at most 50 characters' => [self::SHORTEN, self::JOURNEY, 'A Journey Through Another World: Raising Kids... (2024) {tvdb-442839}', $length];
        yield 'a title of exactly the most characters stays' => [[...self::SHORTEN, 'most_title_characters' => 12], 'Twelve Chars (2020)', 'Twelve Chars (2020)', ''];
        yield 'a title one character longer is cut' => [[...self::SHORTEN, 'most_title_characters' => 11], 'Twelve Chars (2020)', 'Twelve... (2020)', $length];
        yield 'the year and the tags do not count' => [[...self::SHORTEN, 'most_title_characters' => 10], 'Short Name (2020) [1080p] {edition-Extended Cut} {tmdb-1}', 'Short Name (2020) [1080p] {edition-Extended Cut} {tmdb-1}', ''];
        yield 'an ID tag in parentheses is never cut' => [[...self::SHORTEN, 'most_title_characters' => 16], 'Alpha Beta Gamma Delta (tvdbid-442839)', 'Alpha Beta... (tvdbid-442839)', $length];
        yield 'what follows the year stays whole' => [[...self::SHORTEN, 'most_title_characters' => 20], 'The Long Movie Title Goes On (2019) - Bluray-1080p', 'The Long Movie... (2019) - Bluray-1080p', $length];
        yield 'a tag that opens the name stays' => [[...self::SHORTEN, 'most_title_characters' => 10], '[Group] Alpha Beta Gamma Delta (2020)', '[Group] Alpha... (2020)', $length];
        yield 'a title without spaces is cut after a whole character' => [[...self::SHORTEN, 'most_title_characters' => 10], '進撃の巨人という名前のとても長い作品 (2013)', '進撃の巨人とい... (2013)', $length];
        yield 'a first word longer than the most characters is cut inside it' => [[...self::SHORTEN, 'most_title_characters' => 10], 'Supercalifragilistic Songs (1964)', 'Superca... (1964)', $length];
        yield 'a title that ends the name is cut without dots' => [[...self::SHORTEN, 'most_title_characters' => 20], 'Alpha Beta Gamma Delta Epsilon', 'Alpha Beta Gamma', $length];

        // Sonarr cuts a title to 50 characters itself and then writes its colon as " - ", so its name has 51.
        yield 'a title Sonarr cut is cut again without doubling its dots' => [self::SHORTEN, 'Atelier Ryza - Ever Darkness & the Secret Hideou... (2023) {tvdb-427868}', 'Atelier Ryza - Ever Darkness & the Secret... (2023) {tvdb-427868}', $length];
        yield 'no sign of a dropped word is left before the dots' => [self::SHORTEN, 'Osamake - Romcom Where the Childhood Friend Won\'... (2021) {tvdb-394145}', 'Osamake - Romcom Where the Childhood Friend... (2021) {tvdb-394145}', $length];
        yield 'a title that ends in a sign is cut before it' => [self::SHORTEN, 'Atelier Escha & Logy - -Alchemists of The Dusk Sky- (2014)', 'Atelier Escha & Logy - -Alchemists of The Dusk... (2014)', $length];
        yield 'signs between two words are dropped with the second word' => [[...self::SHORTEN, 'most_title_characters' => 25], 'Atelier Escha & Logy - -Alchemists of The Dusk Sky- (2014)', 'Atelier Escha & Logy... (2014)', $length];

        $both = MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH;
        yield 'the characters come before the length' => [[...self::REPLACE, ...self::SHORTEN, 'replacement_character' => '', 'most_title_characters' => 16], 'Alpha ★ ★ Beta Gamma Delta (2020)', 'Alpha Beta... (2020)', $both];
        yield 'a title the characters make short enough is not cut' => [[...self::REPLACE, ...self::SHORTEN, 'replacement_character' => '', 'most_title_characters' => 10], 'Alpha ★ Beta (2020)', 'Alpha Beta (2020)', $characters];
        yield 'a replaced parenthesis does not let the cut reach the year' => [[...self::REPLACE, ...self::SHORTEN, 'extra_characters' => ['()'], 'most_title_characters' => 14], 'Alpha Beta Gamma Delta (2020) {tvdb-1}', 'Alpha Beta... _2020_ {tvdb-1}', $both];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('names')]
    public function testEachOptionMakesTheNameItSays(array $options, string $given, string $expected, string $reason): void
    {
        $names = self::options($options);

        self::assertSame($expected, $names->nameFor($given));
        self::assertSame($reason, $names->reasonFor($given));
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function managerTitles(): iterable
    {
        $melloi = "Lord El-Melloi II's Case Files {Rail Zeppelin} Grace note";
        yield 'a title with braces is cut where the media manager says it ends' => [50, $melloi . ' (2019) {tvdb-366478}', $melloi, "Lord El-Melloi II's Case Files {Rail Zeppelin}... (2019) {tvdb-366478}"];
        yield 'without the media manager the braces end the title' => [50, $melloi . ' (2019) {tvdb-366478}', '', $melloi . ' (2019) {tvdb-366478}'];
        yield 'the title the media manager cleaned for a folder is found' => [30, 'Alpha - Beta {Gamma} Delta Epsilon Zeta (2020) {tvdb-1}', 'Alpha: Beta {Gamma} Delta Epsilon Zeta', 'Alpha - Beta {Gamma} Delta... (2020) {tvdb-1}'];
        yield 'a title in brackets is cut where the media manager says it ends' => [20, 'Alpha [Beta] Gamma Delta Epsilon (2020)', 'Alpha [Beta] Gamma Delta Epsilon', 'Alpha [Beta]... (2020)'];
        yield 'a cut never ends inside braces' => [40, $melloi . ' (2019) {tvdb-366478}', $melloi, "Lord El-Melloi II's Case Files... (2019) {tvdb-366478}"];
        yield 'a title the name does not start with keeps the braces as the end' => [10, 'Other Name {Gamma} Delta Epsilon (2020)', 'Alpha {Gamma} Delta Epsilon', 'Other Name {Gamma} Delta Epsilon (2020)'];
        yield 'a folder that writes the title in another case is found' => [40, "lord el-melloi ii's case files {rail zeppelin} grace note (2019) {tvdb-366478}", $melloi, "lord el-melloi ii's case files... (2019) {tvdb-366478}"];
        yield 'a title whose colon the media manager deleted is found' => [25, 'Mobile Suit Gundam [The Witch from Mercury] Season Two (2022) {tvdb-1}', 'Mobile Suit Gundam: [The Witch from Mercury] Season Two', 'Mobile Suit Gundam... (2022) {tvdb-1}'];
        yield 'a title whose colon the media manager wrote as a dash is found' => [25, 'Mobile Suit Gundam- [The Witch from Mercury] Season Two (2022) {tvdb-1}', 'Mobile Suit Gundam: [The Witch from Mercury] Season Two', 'Mobile Suit Gundam... (2022) {tvdb-1}'];
        yield 'a title with no braces keeps its year whole' => [16, 'Alpha Beta Gamma Delta (2020) {tvdb-1}', 'Alpha Beta Gamma Delta (2020)', 'Alpha Beta... (2020) {tvdb-1}'];
    }

    /**
     * A title of the media manager's that holds braces or brackets is the title in the folder's
     * name, so Shorten Long Titles cuts it and keeps the year and the tags after it.
     */
    #[DataProvider('managerTitles')]
    public function testTheMediaManagersTitleSaysWhereATitleWithBracesEnds(int $most, string $given, string $managerTitle, string $expected): void
    {
        $names = self::options([...self::SHORTEN, 'most_title_characters' => $most]);

        self::assertSame($expected, $names->nameFor($given, $managerTitle));
        self::assertSame($expected === $given ? '' : MediaTitleFolderChoice::REASON_TITLE_LENGTH, $names->reasonFor($given, $managerTitle));
    }

    /** A name Sonarr cut to 51 characters is cut once, so cutting the result again changes nothing. */
    public function testACutNameIsNotCutAgain(): void
    {
        foreach (['Atelier Ryza - Ever Darkness & the Secret... (2023)', 'Osamake - Romcom Where the Childhood Friend... (2021)', 'Atelier Escha & Logy - -Alchemists of The Dusk... (2014)'] as $name) {
            self::assertSame($name, self::options([...self::REPLACE, ...self::SHORTEN])->nameFor($name));
        }
    }

    /** @param array<string, mixed> $options */
    private static function again(array $options, string $reason): bool
    {
        return self::options($options)->workOutAgain(new MediaTitleFolderChoice(1, 'A', '', 'now', $reason));
    }

    /** A run works out a kept name again only with every option on that gave it, and never one a person or another task kept. */
    public function testAKeptNameIsWorkedOutAgainOnlyWithTheOptionsThatGaveIt(): void
    {
        $both = [...self::REPLACE, ...self::SHORTEN];

        self::assertTrue(self::again(self::REPLACE, MediaTitleFolderChoice::REASON_CHARACTERS));
        self::assertFalse(self::again(self::SHORTEN, MediaTitleFolderChoice::REASON_CHARACTERS));
        self::assertTrue(self::again(self::SHORTEN, MediaTitleFolderChoice::REASON_TITLE_LENGTH));
        self::assertFalse(self::again(self::REPLACE, MediaTitleFolderChoice::REASON_TITLE_LENGTH));
        self::assertTrue(self::again($both, MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH));
        self::assertFalse(self::again(self::REPLACE, MediaTitleFolderChoice::REASON_CHARACTERS_AND_LENGTH));
        self::assertFalse(self::again([], MediaTitleFolderChoice::REASON_CHARACTERS));
        self::assertFalse(self::again($both, MediaTitleFolderChoice::REASON_SHORTENED));
        self::assertFalse(self::again($both, ''), 'a name a person kept');
    }

    /** Both tasks offer the options, off, with the special character options under their switch, labeled and started as the file name task has them. */
    public function testBothTasksOfferTheOptionsOff(): void
    {
        $registry = new TaskRegistry();
        $files = $registry->get(TaskKeys::of(StripSpecialCharacters::class));
        self::assertNotNull($files);
        $fileLabels = array_column($files->getOptionsSchema(), 'label', 'key');
        foreach ([SyncTitleFolderName::class, RenameTitleFoldersFromTemplate::class] as $class) {
            $definition = $registry->get(TaskKeys::of($class));
            self::assertNotNull($definition);
            $defaults = $definition->getDefaultOptions();
            self::assertFalse($defaults['replace_special_characters'] ?? null, $class);
            self::assertFalse($defaults['shorten_long_titles'] ?? null, $class);
            self::assertSame(50, $defaults['most_title_characters'] ?? null, $class);
            $labels = array_column($definition->getOptionsSchema(), 'label', 'key');
            $switches = array_column($definition->getOptionsSchema(), 'depends_on', 'key');
            self::assertSame('Replace Special Characters', $labels['replace_special_characters'] ?? null);
            self::assertSame('Shorten Long Titles', $labels['shorten_long_titles'] ?? null);
            self::assertSame(['Most Characters in the Title', 'shorten_long_titles'], [$labels['most_title_characters'] ?? null, $switches['most_title_characters'] ?? null]);
            foreach (['replacement_character', 'transliterate_accents', 'extra_characters'] as $key) {
                self::assertSame('replace_special_characters', $switches[$key] ?? null, $key);
                self::assertSame($fileLabels[$key] ?? 'missing', $labels[$key] ?? null, $key);
                self::assertSame($files->getDefaultOptions()[$key] ?? 'missing', $defaults[$key] ?? null, $key);
            }
        }
    }

    /**
     * Replacements the cleaning keeps, which leaves out one such as ~, because the cleaning writes
     * every ~ as a dash.
     *
     * @return iterable<string, array{string}>
     */
    public static function replacements(): iterable
    {
        foreach (['_', '-', '.', '+', '!', '#', '=', '\'', '★', '--'] as $replacement) {
            yield $replacement => [$replacement];
        }
    }

    /**
     * With "(" and ")" among the extra characters the year is written with the replacement, and
     * Shorten Long Titles and Shorten the Title Folder of Shorten Long Paths for Windows, which works
     * from the folder's own name, keep it in the same place and give the same name, which a second
     * run of either leaves as it is.
     */
    #[DataProvider('replacements')]
    public function testBothCutsKeepAYearWrittenWithTheReplacement(string $replacement): void
    {
        $given = 'A Journey Through Another World - Raising Kids While Adventuring (2024) {tvdb-442839}';
        $characters = [...self::REPLACE, 'replacement_character' => $replacement, 'extra_characters' => ['()']];
        $year = $replacement . '2024' . $replacement;

        $named = self::options([...$characters, ...self::SHORTEN])->nameFor($given);
        self::assertSame('A Journey Through Another World - Raising Kids... ' . $year . ' {tvdb-442839}', $named);
        self::assertSame($named, self::options([...$characters, ...self::SHORTEN])->nameFor($named), 'a second run of Shorten Long Titles changes nothing');

        $cleaned = self::options($characters)->nameFor($given);
        self::assertSame($named, TitleFolderCut::cut($cleaned, mb_strlen($cleaned) - mb_strlen($named), 20), 'Shorten the Title Folder gives the same name');
        self::assertNull(TitleFolderCut::cut($named, 0, 20), 'a second run of Shorten the Title Folder changes nothing');
        self::assertSame('A Journey Through Another World... ' . $year . ' {tvdb-442839}', TitleFolderCut::cut($named, 10, 20));
    }

    /** A space or a blank replacement leaves the year alone, and both cuts keep it there too. */
    public function testBothCutsKeepAYearASpaceOrABlankLeavesAlone(): void
    {
        $given = 'A Journey Through Another World - Raising Kids While Adventuring (2024) {tvdb-442839}';
        foreach ([' ', ''] as $replacement) {
            $characters = [...self::REPLACE, 'replacement_character' => $replacement, 'extra_characters' => ['()']];

            $named = self::options([...$characters, ...self::SHORTEN])->nameFor($given);
            self::assertSame('A Journey Through Another World - Raising Kids... 2024 {tvdb-442839}', $named);
            self::assertSame($named, self::options([...$characters, ...self::SHORTEN])->nameFor($named));
            $cleaned = self::options($characters)->nameFor($given);
            self::assertSame($named, TitleFolderCut::cut($cleaned, mb_strlen($cleaned) - mb_strlen($named), 20));
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function separatorsThatAreTheReplacement(): iterable
    {
        foreach (['_', '-', '.', '--'] as $sign) {
            yield $sign . ' before one tag' => [$sign, $sign, '{tvdbid=1}'];
            yield $sign . ' between two tags' => [$sign, $sign, '{tvdbid=1}' . $sign . '[tmdbid=5]'];
            yield $sign . ' and a year that ends the name' => [$sign, $sign, ''];
        }
        yield 'a dash beside an underscore' => ['-', '_', '{tvdbid=1}'];
        yield 'an underscore beside a letter' => ['_', 'x', '{tvdbid=1}'];
        yield 'an underscore beside a digit' => ['_', '0', '{tvdbid=1}'];
        yield 'an underscore beside a dot that ends the name' => ['_', '.', ''];
    }

    /**
     * The separator of a folder format can be the replacement too, as in
     * `Starship!_(2026)_{tvdbid=1}`, and both cuts then count the one before the year with the
     * title, so for the same room both keep the same words.
     */
    #[DataProvider('separatorsThatAreTheReplacement')]
    public function testBothCutsCountTheSeparatorBeforeTheYearWithTheTitle(string $separator, string $replacement, string $tags): void
    {
        $given = 'Reborn as a Space Mercenary - I Woke Up Piloting the Strongest Starship!' . $separator . '(2026)' . ($tags === '' ? '' : $separator . $tags);
        $characters = [...self::REPLACE, 'replacement_character' => $replacement, 'extra_characters' => ['()']];
        $cleaned = self::options($characters)->nameFor($given);
        $named = self::options([...$characters, ...self::SHORTEN])->nameFor($given);

        self::assertStringStartsWith('Reborn as a Space Mercenary - I Woke Up...' . $replacement . '2026', $named);
        self::assertSame($named, TitleFolderCut::cut($cleaned, mb_strlen($cleaned) - mb_strlen($named), 20, [2026]), 'with the year from the library');
        if ($replacement !== '0') {
            self::assertSame($named, TitleFolderCut::cut($cleaned, mb_strlen($cleaned) - mb_strlen($named), 20), 'without a year from the library');
        }
        self::assertNull(TitleFolderCut::cut($named, 0, 20, [2026]), 'a folder an earlier run shortened that fits stays as it is');
    }
}
