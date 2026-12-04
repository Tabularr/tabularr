<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexKind;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see SubtitleRegexProfile} and the categories {@see SubtitleRegexCleaner} scores
 * with: a section's name gives its kind, and a category turned off scores nothing.
 */
final class SubtitleRegexProfileTest extends TestCase
{
    #[DataProvider('sectionProvider')]
    public function testASectionNameGivesItsKind(string $section, ?SubtitleRegexKind $kind): void
    {
        self::assertSame($kind, SubtitleRegexKind::ofSection($section));
    }

    /** @return array<string, array{string, SubtitleRegexKind|null}> */
    public static function sectionProvider(): array
    {
        return [
            'a bare purge section' => ['PURGE_REGEX', SubtitleRegexKind::Purge],
            'a purge category' => ['PURGE_REGEX_NAMES', SubtitleRegexKind::Purge],
            'a warning category' => ['WARNING_REGEX_WEBSITES', SubtitleRegexKind::Warning],
            'an always warn category' => ['ALWAYS_WARN_REGEX_CREDITS', SubtitleRegexKind::AlwaysWarn],
            'a keep list category' => ['WHITELIST_REGEX_COMPANIES', SubtitleRegexKind::Whitelist],
            'a longer word is not the kind' => ['WARNING_REGEXES', null],
            'the settings section' => ['META', null],
            'a misspelled kind' => ['PURGE_REGX_NAMES', null],
        ];
    }

    public function testTheProfileKeepsFileOrderAndListsUnknownSections(): void
    {
        $profile = SubtitleRegexProfile::fromSections([
            'META' => ['language_codes' => ''],
            'PURGE_REGEX_NAMES' => ['regex1' => '/alpha/ui', 'regex2' => '/beta/ui'],
            'WARNING_REGEX' => ['regex1' => '/gamma/ui'],
            'PURGE_REGX_TYPO' => ['regex1' => '/delta/ui'],
            'PURGE_REGEX_WEBSITES' => ['regex1' => '/epsilon/ui'],
        ]);

        self::assertSame(['PURGE_REGEX_NAMES', 'WARNING_REGEX', 'PURGE_REGEX_WEBSITES'], array_map(
            static fn($category): string => $category->section,
            $profile->categories,
        ));
        self::assertSame(['PURGE_REGX_TYPO'], $profile->unknownSections);
        self::assertSame(['/alpha/ui', '/beta/ui', '/epsilon/ui'], $profile->patterns(SubtitleRegexKind::Purge));
        self::assertSame(['/epsilon/ui'], $profile->patterns(SubtitleRegexKind::Purge, ['PURGE_REGEX_NAMES']));
        self::assertSame([], $profile->patterns(SubtitleRegexKind::Whitelist));
        self::assertSame('remove_websites', $profile->categories[2]->optionKey());
        self::assertFalse($profile->isEmpty());
        self::assertTrue(SubtitleRegexProfile::fromSections(['META' => []])->isEmpty());
    }

    /** A purge category turned off no longer removes the line its pattern matches. */
    public function testAPurgeCategoryThatIsOffScoresNothing(): void
    {
        $profile = self::profile();

        $on = $this->score('Subtitles by marzipan', $profile, new SubtitleCleaningOptions());
        $off = $this->score('Subtitles by marzipan', $profile, new SubtitleCleaningOptions(disabledRegexCategories: ['PURGE_REGEX_NAMES']));

        self::assertSame(3, $on->getCleanerData()->getRegexMatches());
        self::assertSame(-1, $off->getCleanerData()->getRegexMatches());
    }

    /** The keep list is a category like any other, and off it protects nothing. */
    public function testAKeepListCategoryThatIsOffProtectsNothing(): void
    {
        $profile = self::profile();

        $on = $this->score('Captions by CaptionMax', $profile, new SubtitleCleaningOptions());
        $off = $this->score('Captions by CaptionMax', $profile, new SubtitleCleaningOptions(disabledRegexCategories: ['WHITELIST_REGEX_COMPANIES']));

        self::assertSame(1, $on->getCleanerData()->getWhitelistRegexMatches());
        self::assertSame(0, $off->getCleanerData()->getWhitelistRegexMatches());
    }

    /**
     * A match two categories of one kind share counts once, as it did when the patterns
     * shared one section, so splitting a section never raises a score.
     */
    public function testAMatchTwoCategoriesShareCountsOnce(): void
    {
        $split = SubtitleRegexProfile::fromSections([
            'PURGE_REGEX_NAMES' => ['regex1' => '/marzipan/ui'],
            'PURGE_REGEX_CREDITS' => ['regex1' => '/marzi\w+/ui'],
        ]);
        $joined = SubtitleRegexProfile::fromSections([
            'PURGE_REGEX' => ['regex1' => '/marzipan/ui', 'regex2' => '/marzi\w+/ui'],
        ]);

        $fromSplit = $this->score('marzipan', $split, new SubtitleCleaningOptions());
        $fromJoined = $this->score('marzipan', $joined, new SubtitleCleaningOptions());

        self::assertSame(3, $fromSplit->getCleanerData()->getRegexMatches());
        self::assertSame($fromJoined->getCleanerData()->getRegexMatches(), $fromSplit->getCleanerData()->getRegexMatches());
    }

    private static function profile(): SubtitleRegexProfile
    {
        return SubtitleRegexProfile::fromSections([
            'WHITELIST_REGEX_COMPANIES' => ['regex1' => '/CaptionMax/ui'],
            'PURGE_REGEX_NAMES' => ['regex1' => '/marzipan/ui'],
        ]);
    }

    private function score(string $text, SubtitleRegexProfile $profile, SubtitleCleaningOptions $options): SubtitleLine
    {
        $line = (new SubtitleLineFactory())->create();
        $line->setText($text);
        $line->setStartTime(30.0);
        $file = new SubtitleFile('/subs/a.srt', new SubtitleCleanerFileData());
        $file->setLines([$line]);

        self::assertTrue((new SubtitleRegexCleaner())->runRegexCleaner($file, $profile, $options)->isSuccess());

        return $line;
    }
}
