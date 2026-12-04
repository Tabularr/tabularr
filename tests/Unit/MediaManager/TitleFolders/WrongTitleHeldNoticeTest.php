<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\TitleFolders;

use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\TitleFolderComparer;
use App\MediaManager\TitleFolders\WrongTitleHeldNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The notice calls the folder right, and gives the fix in the media manager, only when the
 * folder's name names the title its id answers and not the held one. Every other folder gets
 * both titles to check, because a mistyped id answers a live title too.
 */
final class WrongTitleHeldNoticeTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, string, bool}> */
    public static function folders(): iterable
    {
        yield 'Romance, held as The Romance (2021)' => ['Romance (2002) {tvdb-475104}', '475104', 'Romance (2002)', '438923', 'The Romance (2021)', true];
        yield 'a folder name that shortens the id title' => ['The Office (2005) {tvdb-73244}', '73244', 'The Office (US) (2005)', '9', 'Other Show (2019)', true];
        yield 'a folder name in other letter case and punctuation' => ['Marvels Agents (2013) {tvdb-1}', '1', 'Marvel\'s Agents (2013)', '9', 'Other Show (2019)', true];
        yield 'Save Your Last Dance for Me, whose name TheTVDB spells otherwise' => ['Save Your Last Dance for Me (2004) {tvdb-475105}', '475105', 'Save the Last Dance For Me (2004)', '84821', 'Aim for the Ace! (2004)', false];
        yield 'a mistyped id that names an unrelated live series' => ['Receiver (2024) {tvdb-475104}', '475104', 'Romance (2002)', '447826', 'Receiver (2024)', false];
        yield 'the id title in another year' => ['Romance (2003) {tvdb-475104}', '475104', 'Romance (2002)', '438923', 'The Romance (2021)', false];
        yield 'a name that fits both titles' => ['Naruto OVA 9 (2011) {tmdb-189349}', '189349', 'Naruto OVA 9 (2011)', '999999991', 'Naruto OVA 9 (2011)', false];
    }

    #[DataProvider('folders')]
    public function testTheFolderIsRightOnlyWhenItsNameNamesTheIdTitleAndNotTheHeldOne(string $folder, string $folderId, string $idTitle, string $managerId, string $heldTitle, bool $right): void
    {
        $suggestion = self::suggestion($folder, $folderId, $idTitle, $managerId, $heldTitle);

        self::assertSame($right, WrongTitleHeldNotice::folderIsRight($suggestion));
        self::assertSame($right, str_starts_with(WrongTitleHeldNotice::fix($suggestion, 'Main'), 'The folder is right'));
    }

    public function testARightFolderGetsTheFixInTheMediaManager(): void
    {
        $suggestion = self::suggestion('Romance (2002) {tvdb-475104}', '475104', 'Romance (2002)', '438923', 'The Romance (2021)');

        self::assertSame('Main holds The Romance (2021), tvdb-438923, and the folder names Romance (2002), tvdb-475104', WrongTitleHeldNotice::summary($suggestion, 'Main'));
        self::assertSame(
            'The folder is right and Main holds the wrong series. In Main, remove the series without deleting its files, then add it again by searching tvdb:475104.',
            WrongTitleHeldNotice::fix($suggestion, 'Main'),
        );
    }

    public function testAnUnsettledFolderNamesBothTitlesAndGivesNoReAdd(): void
    {
        $series = self::suggestion('Receiver (2024) {tvdb-475104}', '475104', 'Romance (2002)', '447826', 'Receiver (2024)');
        $movie = new MediaManagerFolderSuggestion('Naruto OVA 9 (2011) {tmdb-189349}', null, true, 'tmdb', '999999991', goneAtSource: true, heldTitle: '', folderId: '189349', folderIdTitle: 'Naruto OVA 9 (2011)');

        self::assertSame(
            'The folder name does not settle which series is right. Check whether it holds Romance (2002) or Receiver (2024), then correct the series in Main or the ID in the folder name.',
            WrongTitleHeldNotice::fix($series, 'Main'),
        );
        self::assertSame('Main holds Receiver (2024), tvdb-447826, and the folder names Romance (2002), tvdb-475104', WrongTitleHeldNotice::summary($series, 'Main'));
        self::assertStringNotContainsString('searching', WrongTitleHeldNotice::fix($series, 'Main'));
        self::assertTrue(WrongTitleHeldNotice::folderIsRight($movie), 'a held title with no name cannot compete');
        self::assertStringContainsString('remove the movie without deleting its files, then add it again by searching tmdb:189349', WrongTitleHeldNotice::fix($movie, 'Films'));
    }

    public function testTheTitleComparisonIsTheReports(): void
    {
        self::assertTrue(TitleFolderComparer::namesTitle('Romance (2002) {tvdb-475104}', 'Romance (2002)'));
        self::assertTrue(TitleFolderComparer::namesTitle('Romance {tvdb-475104}', 'Romance (2002)'), 'a folder with no year is shortened, not another title');
        self::assertFalse(TitleFolderComparer::namesTitle('Romance (2002) {tvdb-475104}', 'The Romance (2021)'));
        self::assertFalse(TitleFolderComparer::namesTitle('Romance (2002)', ''));
    }

    private static function suggestion(string $folder, string $folderId, string $idTitle, string $managerId, string $heldTitle): MediaManagerFolderSuggestion
    {
        return new MediaManagerFolderSuggestion($folder, null, true, 'tvdb', $managerId, heldTitle: $heldTitle, folderId: $folderId, folderIdTitle: $idTitle);
    }
}
