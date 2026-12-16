<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\TitleFolders;

use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\TitleFolderComparer;
use App\MediaManager\TitleFolders\TitleFolderComparison;
use App\MediaManager\TitleFolders\TitleFolderDifference as D;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The comparer sorts each difference into its kind, the most serious first. The id cases are
 * the shapes Sonarr 4, Sonarr 5 and Radarr answered in the lab and on a real library.
 */
final class TitleFolderComparerTest extends TestCase
{
    /** @return iterable<string, array{MediaManagerFolderSuggestion, list<D>}> */
    public static function cases(): iterable
    {
        yield 'the same name' => [self::sonarr('Show (2020) {tvdb-1}', 'Show (2020) {tvdb-1}', '1'), []];
        yield 'Sonarr followed a retired id and the folder kept it' => [
            self::sonarr('Moone Boy (2012) {tvdb-260871}', 'Moone Boy (2012) {tvdb-473779}', '473779'),
            [D::IdChanged],
        ];
        yield 'an id change the folder id lookup did not tie to another title' => [
            self::sonarr('Romance (2002) {tvdb-475104}', 'The Romance (2021) {tvdb-438923}', '438923'),
            [D::IdChanged, D::TitleChanged, D::YearChanged],
        ];
        yield 'Sonarr holds another series than the folder names' => [self::romance(), [D::WrongTitleHeld]];
        yield 'Radarr holds a deleted id and the folder names a live movie' => [
            new MediaManagerFolderSuggestion('Naruto OVA 9 (2011) {tmdb-189349}', null, true, 'tmdb', '999999991', goneAtSource: true, heldTitle: 'Naruto OVA 9 (2011)', folderId: '189349', folderIdTitle: 'Naruto OVA 9: Chunin Exam on Fire! and Naruto vs. Konohamaru! (2011)'),
            [D::WrongTitleHeld, D::IdGoneAtSource],
        ];
        yield 'a deleted id Sonarr still answers' => [
            new MediaManagerFolderSuggestion('56 Days (2026) {tvdb-443312}', '56 Days (2026) {tvdb-99999991}', true, 'tvdb', '99999991', goneAtSource: true),
            [D::IdChanged, D::IdGoneAtSource],
        ];
        yield 'a deleted id Radarr answers nothing for' => [
            new MediaManagerFolderSuggestion('Naruto OVA 9 (2011) {tmdb-189349}', null, true, 'tmdb', '999999991', goneAtSource: true),
            [D::IdChanged, D::IdGoneAtSource],
        ];
        yield 'a replacement the media manager has not followed' => [
            new MediaManagerFolderSuggestion('Show (2020) {tvdb-1}', 'Show (2020) {tvdb-2}', true, 'tvdb', '1', replacementId: '2'),
            [D::IdGoneAtSource],
        ];
        yield 'no id in the folder' => [self::sonarr('Show (2020)', 'Show (2020) {tvdb-1}', '1'), [D::IdMissing]];
        yield 'a corrected year' => [self::sonarr('Show (2019) {tvdb-1}', 'Show (2020) {tvdb-1}', '1'), [D::YearChanged]];
        yield 'an apostrophe' => [self::sonarr('Marvels Agents (2013) {tvdb-1}', 'Marvel\'s Agents (2013) {tvdb-1}', '1'), [D::CaseOrPunctuation]];
        yield 'letter case and accents' => [self::sonarr('pokemon (1997) {tvdb-1}', 'Pokémon (1997) {tvdb-1}', '1'), [D::CaseOrPunctuation]];
        yield 'a colon spelled as a dash' => [self::sonarr('9-1-1 - Nashville (2025) {tvdb-1}', '9-1-1: Nashville (2025) {tvdb-1}', '1'), [D::CaseOrPunctuation]];
        yield 'another token spelling of the same id' => [self::sonarr('Show (2020) [tvdbid-1]', 'Show (2020) {tvdb-1}', '1'), [D::CaseOrPunctuation]];
        yield 'an empty tag in the folder' => [self::sonarr('Show (2020) {tvdb-1} {tmdb-}', 'Show (2020) {tvdb-1}', '1'), [D::CaseOrPunctuation]];
        yield 'a tag the media manager can fill in now' => [self::sonarr('Show (2020) {tvdb-1} {tmdb-}', 'Show (2020) {tvdb-1} {tmdb-2}', '1'), [D::IdMissing]];
        yield 'a cut from the end' => [
            self::sonarr('Magical Girl Lyrical Nanoha EXCEEDS (2026) {tvdb-1}', 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze Vengeance (2026) {tvdb-1}', '1'),
            [D::Shortened],
        ];
        yield 'a qualifier left out' => [self::sonarr('The Office (2005) {tvdb-73244}', 'The Office (US) (2005) {tvdb-73244}', '73244'), [D::Shortened]];
        yield 'words left out' => [self::sonarr('Law Order SVU (1999) {tvdb-1}', 'Law & Order: Special Victims Unit SVU (1999) {tvdb-1}', '1'), [D::Shortened]];
        yield 'no year in the folder' => [self::sonarr('Show {tvdb-1}', 'Show (2020) {tvdb-1}', '1'), [D::Shortened]];
        yield 'a renamed title' => [self::sonarr('Old Name (2020) {tvdb-1}', 'New Name (2020) {tvdb-1}', '1'), [D::TitleChanged]];
    }

    /** @param list<D> $kinds */
    #[DataProvider('cases')]
    public function testEachDifferenceIsSortedIntoItsKind(MediaManagerFolderSuggestion $suggestion, array $kinds): void
    {
        $comparison = (new TitleFolderComparer())->compare($suggestion);

        self::assertSame($kinds, $comparison->kinds);
        self::assertSame($kinds !== [], $comparison->differs());
    }

    public function testTheIdsReadAsTypeAndValue(): void
    {
        $comparison = (new TitleFolderComparer())->compare(self::sonarr('Receiver (2024) {tvdb-447835}', 'Receiver (2024) {tvdb-447826}', '447826'));

        self::assertSame(['tvdb-447835', 'tvdb-447826'], [$comparison->folderId, $comparison->managerId]);
        self::assertSame('ID changed', $comparison->labels());
        self::assertSame(2, $comparison->mostSerious()?->rank());
    }

    /**
     * Sonarr's suggested name for a folder it holds the wrong series for is the other series'
     * name, so the comparison offers no folder and compares neither title nor year.
     */
    public function testAWrongTitleHeldOffersNoFolder(): void
    {
        $comparison = (new TitleFolderComparer())->compare(self::romance());

        self::assertNull($comparison->suggestedFolder);
        self::assertSame(['tvdb-475104', 'tvdb-438923', 'Wrong title held'], [$comparison->folderId, $comparison->managerId, $comparison->labels()]);
        self::assertSame(1, $comparison->mostSerious()?->rank());
    }

    public function testTheKindsRankAsThePlanOrdersThem(): void
    {
        self::assertSame(range(1, 9), array_map(static fn(D $kind): int => $kind->rank(), D::cases()));
        self::assertSame(1, D::WrongTitleHeld->rank());
        self::assertSame([D::WrongTitleHeld, D::IdChanged, D::IdGoneAtSource], array_values(array_filter(D::cases(), static fn(D $kind): bool => $kind->isIdKind())));
    }

    public function testAKeptNameHidesEveryDifferenceButAnIdOne(): void
    {
        $keep = new MediaTitleFolderChoice(7, 'Law Order SVU (1999) {tvdb-1}', 'tvdb-1', '2026-11-13 10:00:00');
        $comparer = new TitleFolderComparer();

        self::assertTrue($keep->hides($comparer->compare(self::sonarr('Law Order SVU (1999) {tvdb-1}', 'Law & Order: Special Victims Unit SVU (1999) {tvdb-1}', '1'))));
        self::assertFalse($keep->hides($comparer->compare(self::sonarr('Law Order SVU (1999) {tvdb-1}', 'Law Order SVU (1999) {tvdb-2}', '2'))), 'the media manager holds another id');
        self::assertFalse($keep->hides($comparer->compare(self::sonarr('Law Order SVU {tvdb-1}', 'Law Order SVU (1999) {tvdb-1}', '1'))), 'the folder was renamed since');
        self::assertFalse($keep->hides(new TitleFolderComparison('Law Order SVU (1999) {tvdb-1}', null, [D::IdGoneAtSource], 'tvdb', 'tvdb-1', 'tvdb-1')));
        self::assertFalse((new MediaTitleFolderChoice(9, 'Romance (2002) {tvdb-475104}', 'tvdb-438923', '2026-11-13 10:00:00'))->hides($comparer->compare(self::romance())), 'the media manager holds the wrong title');
        self::assertTrue((new MediaTitleFolderChoice(8, 'Home Videos', '', '2026-11-13 10:00:00'))->hides(TitleFolderComparison::notManaged('Home Videos')));
    }

    /**
     * Romance as a real Sonarr 5 library held it on 2026-11-13: series TVDB 438923, while the
     * lookup by the folder's TVDB 475104 answered the live MBC series of 2002.
     */
    private static function romance(): MediaManagerFolderSuggestion
    {
        return new MediaManagerFolderSuggestion(
            'Romance (2002) {tvdb-475104}',
            'The Romance (2021) {tvdb-438923}',
            true,
            'tvdb',
            '438923',
            heldTitle    : 'The Romance (2021)',
            folderId     : '475104',
            folderIdTitle: 'Romance (2002)',
        );
    }

    private static function sonarr(string $current, string $suggested, string $managerId): MediaManagerFolderSuggestion
    {
        return new MediaManagerFolderSuggestion($current, $suggested, true, 'tvdb', $managerId);
    }
}
