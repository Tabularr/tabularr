<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use FeedbackSite\Inbox\Cookies as InboxCookies;
use FeedbackSite\Inbox\SessionFile;
use PHPUnit\Framework\TestCase;
use PresetSite\Accounts\Sessions;
use PresetSite\Accounts\SignInAttempts;
use PresetSite\Backup\Dump;
use PresetSite\Backup\WeeklyExport;
use PresetSite\Fetch\Fetcher;
use PresetSite\Http\Cookies;
use Site\View\LayoutView;
use Tests\Integration\Feedback\FeedbackOverMariaDbTest;
use Tests\Integration\Presets\AccountsOverMariaDbTest;
use Tests\Integration\Presets\ApiOverMariaDbTest;
use Tests\Integration\Presets\CollectionsOverMariaDbTest;
use Tests\Integration\Presets\CommunityOverMariaDbTest;
use Tests\Integration\Presets\ReviewingOverMariaDbTest;
use Tests\Integration\Presets\SubmittingOverMariaDbTest;
use Tests\Unit\Feedback\FeedbackInboxTest;
use Tests\Unit\Feedback\FeedbackLedgerTest;

/**
 * Holds the page about privacy to what the websites do: each row of its tables names a test that proves
 * how long the thing is kept, and each number in it is the code's own.
 */
final class PresetPrivacyTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string PAGE = self::ROOT . '/site/content' . LayoutView::PRIVACY . '.md';

    /** The tables that hold nothing of anyone. */
    public const array OF_NOBODY = ['schema_versions', 'site_values', 'totals'];

    /**
     * Each thing kept, by how its row starts: what its last cell says, the tables it is in, and the tests of
     * its end. The last is empty for what another company does.
     *
     * @var array<string, array{until: string, tables: list<string>, tests: list<array{class-string, string}>}>
     */
    public const array KEPT = [
        'A line in the host’s access log' => ['until' => 'The host deletes it. Hostinger says 7 days', 'tables' => [], 'tests' => []],
        'On presets.tabularr.com, a scrambled form of your internet address' => ['until' => 'The day is over in UTC', 'tables' => ['limits', 'limit_keys'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testTheHourForgetsWhatIsCountedNoLonger'], [AccountsOverMariaDbTest::class, 'testTheKeyOfADayIsForgottenWithItsCounts'],
        ]],
        'The same of the internet address of a machine whose Tabularr shows Online Presets' => ['until' => 'The day is over in UTC', 'tables' => ['limits', 'limit_keys'], 'tests' => [
            [ApiOverMariaDbTest::class, 'testASavedPresetIsCountedOnceADayForAnAddressWithNoPersonInIt'], [ApiOverMariaDbTest::class, 'testARequestCountsAgainstThePagesOfAMinute'],
            [CommunityOverMariaDbTest::class, 'testTheHourForgetsWhatIsCountedNoLonger'], [AccountsOverMariaDbTest::class, 'testTheKeyOfADayIsForgottenWithItsCounts'],
        ]],
        'Your GitHub number and login' => ['until' => 'You delete your account, or you have not signed in for two years and sent nothing', 'tables' => ['people'], 'tests' => [
            [AccountsOverMariaDbTest::class, 'testDeletingTheAccountLeavesNothingOfIt'], [AccountsOverMariaDbTest::class, 'testTheNightDeletesWhatIsKeptNoLonger'],
        ]],
        'A scrambled form of each sign-in' => ['until' => '10 minutes, and deleted in the night after', 'tables' => ['sign_ins'], 'tests' => [
            [AccountsOverMariaDbTest::class, 'testAStateCountsOnceInItsOwnBrowserAndForTenMinutes'], [AccountsOverMariaDbTest::class, 'testTheNightDeletesWhatIsKeptNoLonger'],
        ]],
        'A scrambled form of each session' => ['until' => '30 days, or you sign out', 'tables' => ['sessions'], 'tests' => [
            [AccountsOverMariaDbTest::class, 'testAnyoneSignsInOnceTheSiteIsOpen'], [AccountsOverMariaDbTest::class, 'testSigningOutEverywhereEndsEverySession'],
            [AccountsOverMariaDbTest::class, 'testTheNightDeletesWhatIsKeptNoLonger'], [AccountsOverMariaDbTest::class, 'testAnAccountThatTakesItsPermissionBackIsSignedOutEverywhere'],
        ]],
        'A preset you prepare' => ['until' => 'You send or discard it, or a day is over', 'tables' => ['drafts', 'draft_drawings'], 'tests' => [
            [SubmittingOverMariaDbTest::class, 'testADraftIsKeptForADay'], [SubmittingOverMariaDbTest::class, 'testADraftIsDeletedWhenAsked'],
        ]],
        'The presets you sent' => ['until' => 'You withdraw or delete it, or delete your account. One that was removed and has no author goes after two years', 'tables' => ['presets', 'versions', 'drawings', 'release_results'], 'tests' => [
            [ReviewingOverMariaDbTest::class, 'testAnAuthorDeletesTheirPresetAndWithdrawsNothingPublic'], [ReviewingOverMariaDbTest::class, 'testADeletedAccountTakesItsPublicPresetsWithItOtherwise'], [ReviewingOverMariaDbTest::class, 'testTheNightDeletesWhatIsKeptNoLonger'],
        ]],
        'The collections you sent' => ['until' => 'You delete one, or delete your account', 'tables' => ['collections', 'collection_presets'], 'tests' => [
            [CollectionsOverMariaDbTest::class, 'testAnAuthorDeletesTheirOwnAndTheirAccountTakesTheRest'], [CollectionsOverMariaDbTest::class, 'testWhatLeavesAPresetLeavesTheCollection'],
        ]],
        'Your ratings' => ['until' => 'You take it back, or the preset or your account is deleted', 'tables' => ['ratings'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testARatingNeedsADownloadAndShowsFromFiveOn'], [CommunityOverMariaDbTest::class, 'testDeletingAnAccountTakesItsRatingsAndCountsAgain'],
            [CommunityOverMariaDbTest::class, 'testAPresetThatIsDeletedTakesEverythingAboutIt'], [CommunityOverMariaDbTest::class, 'testRemovingAPresetWithoutAReportUpholdsNothing'],
        ]],
        'Which presets you copied or downloaded' => ['until' => 'The preset or your account is deleted', 'tables' => ['person_downloads'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testDeletingAnAccountTakesItsRatingsAndCountsAgain'], [CommunityOverMariaDbTest::class, 'testAPresetThatIsDeletedTakesEverythingAboutIt'],
        ]],
        'That your rating is among many' => ['until' => 'The next night lists them anew', 'tables' => ['bursts', 'burst_people'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testTheNightListsBurstsAndNothingElse'],
        ]],
        'What was decided about your presets' => ['until' => 'Two years. When you delete your account, it names nobody', 'tables' => ['decisions'], 'tests' => [
            [ReviewingOverMariaDbTest::class, 'testTheNightDeletesWhatIsKeptNoLonger'], [ReviewingOverMariaDbTest::class, 'testABlockedAccountSendsNothingMore'],
        ]],
        'If your account is blocked' => ['until' => 'The block ends', 'tables' => ['blocks'], 'tests' => [[ReviewingOverMariaDbTest::class, 'testABlockedAccountSendsNothingMore']]],
        'If your ratings do not count' => ['until' => 'They count again', 'tables' => ['voids'], 'tests' => [[CommunityOverMariaDbTest::class, 'testVoidingCountsTheScoreAgainAndOutlivesTheAccount']]],
        'The reason, the text, and the time' => ['until' => '12 months after it is closed, or the preset is deleted', 'tables' => ['reports'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testTheNightDeletesOldReportsAndCountsAgain'], [CommunityOverMariaDbTest::class, 'testAPresetThatIsDeletedTakesEverythingAboutIt'],
        ]],
        'Your email address, if you give one' => ['until' => 'The report is closed', 'tables' => ['reports'], 'tests' => [[CommunityOverMariaDbTest::class, 'testAReportKeepsNoAddressAndLosesTheEmailWhenItIsClosed']]],
        'A scrambled form of your internet address, with a random key' => ['until' => 'The report is closed. The key goes with the preset’s last open report', 'tables' => ['reports', 'report_keys'], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testAReportKeepsNoAddressAndLosesTheEmailWhenItIsClosed'], [CommunityOverMariaDbTest::class, 'testTheNightDeletesOldReportsAndCountsAgain'],
        ]],
        'The kind, the message, Tabularr Details' => ['until' => '12 months after it arrived', 'tables' => [], 'tests' => [
            [FeedbackOverMariaDbTest::class, 'testTheNightDeletesAMessageTwelveMonthsAfterItArrived'], [FeedbackOverMariaDbTest::class, 'testAMessageIsWrittenWithWhatTheFormSaysAndNoInternetAddress'],
        ]],
        'A scrambled form of the internet address a message came from' => ['until' => 'The day is over in UTC', 'tables' => [], 'tests' => [
            [FeedbackLedgerTest::class, 'testANewDayDeletesTheKeyAndTheSendersAndKeepsTheFormsOpen'], [FeedbackLedgerTest::class, 'testTheFileHoldsNoMessageAndNoPlainAddress'],
        ]],
        'A copy of the preset website’s database each night' => ['until' => Dump::NIGHTS . ' nights', 'tables' => [], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testFourteenNightsAreKeptAndAHalfWrittenOneIsNot'], [CommunityOverMariaDbTest::class, 'testTheNightsBackupHoldsEverythingButWhatLastsADay'],
        ]],
        'One of those copies each week' => ['until' => '35 days, once a newer one is there', 'tables' => [], 'tests' => [[PresetBackupTest::class, 'testACopyIsDeletedAfterFourWeeksAndTheLastOneStays']]],
        'Each week, the presets that are public' => ['until' => 'Four weeks on the host, and 35 days on the maintainer’s computer', 'tables' => [], 'tests' => [
            [CommunityOverMariaDbTest::class, 'testTheWeeksExportHoldsWhatIsPublicWithItsAuthorAndItsLicense'], [PresetBackupTest::class, 'testACopyIsDeletedAfterFourWeeksAndTheLastOneStays'],
        ]],
        'A log of what went wrong' => ['until' => 'Three months', 'tables' => [], 'tests' => [[PresetHostTest::class, 'testTheLogIsOneLineForEachEntryAndKeepsThreeMonths']]],
        '`tabularr-theme`' => ['until' => 'A year after you last chose', 'tables' => [], 'tests' => [[self::class, 'testTheCookiesAreTheCodesOwn']]],
        '`' . Cookies::SIGN_IN . '`' => ['until' => '10 minutes', 'tables' => [], 'tests' => [[self::class, 'testTheCookiesAreTheCodesOwn']]],
        '`' . Cookies::SESSION . '`' => ['until' => '30 days, or you sign out', 'tables' => [], 'tests' => [[self::class, 'testTheCookiesAreTheCodesOwn']]],
        '`' . InboxCookies::SIGN_IN . '`' => ['until' => '10 minutes', 'tables' => [], 'tests' => [
            [self::class, 'testTheCookiesAreTheCodesOwn'], [FeedbackInboxTest::class, 'testTheOperatorSignsInWithPkceAndTheTokenIsRevokedAtOnce'],
        ]],
        '`' . InboxCookies::SESSION . '`' => ['until' => '12 hours, or the maintainer signs out', 'tables' => [], 'tests' => [
            [self::class, 'testTheCookiesAreTheCodesOwn'], [FeedbackInboxTest::class, 'testASessionLastsTwelveHoursAndEndsWhenTheConfigNamesAnotherOperator'],
        ]],
    ];

    public function testEachRowOfThePageIsProved(): void
    {
        $rows = self::rows();
        self::assertCount(count(self::KEPT), $rows, 'A row of the page is not listed here with its test, or one is gone.');
        foreach (self::KEPT as $start => ['until' => $until, 'tests' => $tests]) {
            $row = array_find($rows, static fn(array $cells): bool => str_starts_with(str_replace(["'", '*'], ['’', ''], $cells[0]), $start));
            self::assertNotNull($row, "The page has no row that starts with: {$start}");
            self::assertStringStartsWith($until, str_replace("'", '’', $row[count($row) - 1]), $start);
            foreach ($tests as [$class, $method]) {
                self::assertTrue(method_exists($class, $method), "{$class}::{$method} is gone, and the page still says: {$start}");
            }
        }
    }

    public function testTheNumbersAreTheCodesOwn(): void
    {
        self::assertSame(30 * 86_400, Sessions::SECONDS);
        self::assertSame(600, SignInAttempts::SECONDS);
        self::assertSame(14, Dump::NIGHTS);
        self::assertSame(4, WeeklyExport::WEEKS);
        self::assertSame(35, Fetcher::DAYS + 7, 'A copy that is fetched each week is kept longer than the page says.');
    }

    public function testTheCookiesAreTheCodesOwn(): void
    {
        $script = (string) file_get_contents(self::ROOT . '/site/public/assets/theme.js');
        self::assertStringContainsString('tabularr-theme', $script);
        self::assertStringContainsString('31536000', str_replace('_', '', $script));
        self::assertSame(['__Host-presets-session', '__Host-presets-sign-in'], [Cookies::SESSION, Cookies::SIGN_IN]);
        self::assertSame(['__Host-feedback-session', '__Host-feedback-sign-in'], [InboxCookies::SESSION, InboxCookies::SIGN_IN]);
        self::assertSame([600, 12 * 3_600], [SessionFile::SIGN_IN_SECONDS, SessionFile::SESSION_SECONDS]);
    }

    /**
     * The nightly copy is the preset website's alone, so the page says whose database it copies and
     * that no feedback message is in it, which holds while the preset website's tables and the
     * feedback website's tables share no name.
     */
    public function testTheNightlyCopyNamesThePresetWebsiteAndHoldsNoFeedback(): void
    {
        $row = array_find(self::rows(), static fn(array $cells): bool => str_starts_with(str_replace("'", '’', $cells[0]), 'A copy of the preset website’s database each night'));
        self::assertNotNull($row, 'The page does not say whose database the nightly copy is.');
        self::assertStringContainsString('It holds no feedback messages', $row[0]);
        $presetTables   = self::tablesIn(self::ROOT . '/presets/database');
        $feedbackTables = array_diff(self::tablesIn(self::ROOT . '/feedback/database'), ['schema_versions']);
        self::assertContains('messages', $feedbackTables, 'The feedback website keeps its messages in another table, so this shows nothing.');
        self::assertSame([], array_values(array_intersect($feedbackTables, $presetTables)), 'The preset website’s copy would hold a table of the feedback website.');
    }

    public function testThePageIsLinkedFromBothHostsAndSaysWhenItChanged(): void
    {
        self::assertFileExists(self::PAGE);
        self::assertStringContainsString('LayoutView::PRIVACY', (string) file_get_contents(self::ROOT . '/site/templates/layout.php'));
        self::assertMatchesRegularExpression('/Last changed on 20\d{2}-\d{2}-\d{2}\./', (string) file_get_contents(self::PAGE));
        foreach (['sign-in', 'account', 'report'] as $template) {
            self::assertStringContainsString('$view->privacy', (string) file_get_contents(self::ROOT . "/presets/templates/{$template}.php"), $template);
        }
    }

    /**
     * The tables that the SQL files of a folder create.
     *
     * @return list<string>
     */
    private static function tablesIn(string $folder): array
    {
        $tables = [];
        foreach (glob($folder . '/*.sql') ?: [] as $file) {
            preg_match_all('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/mi', (string) file_get_contents($file), $found);
            array_push($tables, ...$found[1]);
        }

        return $tables;
    }

    /**
     * The rows of the page's tables that say how long something is kept.
     *
     * @return list<list<string>>
     */
    private static function rows(): array
    {
        $rows    = [];
        $isTable = false;
        foreach (explode("\n", (string) file_get_contents(self::PAGE)) as $line) {
            if (!str_starts_with($line, '|')) {
                $isTable = false;
                continue;
            }
            $cells = array_map(trim(...), explode('|', trim($line, '|')));
            if ($cells[count($cells) - 1] === 'Until') {
                $isTable = true;
            } elseif ($isTable && !str_starts_with($line, '|---')) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }
}
