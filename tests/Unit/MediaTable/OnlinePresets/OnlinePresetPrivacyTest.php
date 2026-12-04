<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\OnlinePresets;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\Web\Services\IconProxyUrls;
use PHPUnit\Framework\TestCase;
use Tests\Integration\Web\Controllers\OnlinePresetControllerTest;
use Tests\Integration\Web\Controllers\PresetSourceTravelsTest;
use Tests\Unit\Web\Controllers\IconProxyControllerTest;

/**
 * Holds what the app's pages say of Online Presets to what it does: the privacy page's rows each name the
 * test that proves them, and every place that says what is asked says all three.
 */
final class OnlinePresetPrivacyTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string PRIVACY = self::ROOT . '/site/content/manual/reference/privacy.md';

    /**
     * Each row of the section, with the tests of what it says.
     *
     * @var array<string, list<array{class-string, string}>>
     */
    private const array ROWS = [
        'When' => [[OnlinePresetsTest::class, 'testTheListIsAskedForOnceADayForAllKinds'], [OnlinePresetsTest::class, 'testThatAPresetWasSavedIsToldOnceAndOnlyWhileItIsOn']],
        'What it sends' => [[OnlinePresetClientTest::class, 'testARequestSaysTheAppAndItsReleaseAndNothingElse'], [OnlinePresetClientTest::class, 'testThatAPresetWasSavedIsPostedWithNothingInIt']],
        'What the website sees' => [[\Tests\Unit\Presets\PresetPrivacyTest::class, 'testEachRowOfThePageIsProved']],
        'The icons of a style' => [[IconProxyControllerTest::class, 'testTheSecondRequestForAnIconAsksNobody'], [IconProxyControllerTest::class, 'testARequestThatNamesNoIconAsksNobody']],
        'What is kept here' => [[OnlinePresetsTest::class, 'testOffRemovesTheKeptList'], [PresetSourceTravelsTest::class, 'testOneFromOnlineKeepsItsMarkThroughAnEditAndACopy']],
        'What it does with an answer' => [[OnlinePresetClientTest::class, 'testARequestGoesOverHttpsAloneWithAChosenCertificateCheckAndNoRedirect'], [OnlinePresetClientTest::class, 'testAnAnswerIsCutOffAtItsSize'], [OnlinePresetControllerTest::class, 'testAFilterThatWouldLoseARuleIsRefusedAndShowsNothing']],
    ];

    public function testEachRowOfThePrivacyPageIsProved(): void
    {
        preg_match_all('/^\| ([^|]+) \| .+ \|$/m', $this->section(), $rows);

        self::assertSame(['Question', ...array_keys(self::ROWS)], array_map(trim(...), $rows[1]), 'A row of the page is not listed here with its test, or one is gone.');
        foreach (self::ROWS as $row => $tests) {
            foreach ($tests as [$class, $method]) {
                self::assertTrue(method_exists($class, $method), "{$class}::{$method} is gone, and the page still says: {$row}");
            }
        }
    }

    public function testThePageIsTheCodesOwn(): void
    {
        $section = $this->section();

        self::assertStringContainsString('are on from the start, and you can turn', $section);
        self::assertTrue(SettingsRegistry::defaultBool(OnlinePresets::SETTING));
        self::assertStringContainsString('`https://' . OnlinePresetClient::HOST . '`, and for the list, a preset, and a save no other address', $section);
        foreach ([IconProxyUrls::iconifyUpstream('mdi', 'home'), IconProxyUrls::selfhstUpstream('plex')] as $catalog) {
            self::assertStringContainsString('`' . Cast::toString(parse_url($catalog, PHP_URL_HOST)) . '`', $section);
        }
        self::assertStringContainsString('keeps for a day', $section);
        self::assertSame(86_400, SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS);
        self::assertStringContainsString('This server\'s internet address', $section);
        self::assertStringStartsWith('Tabularr/', OnlinePresetClient::userAgent());
        self::assertStringContainsString('[Online Presets](#online-presets), which is on until you turn it off', (string) file_get_contents(self::PRIVACY));
    }

    /**
     * The one wording of what Tabularr asks the website, which the hint, the Online Presets setting
     * that the Settings → Media Table page and Setup's Features step both draw from `Feature`, and
     * the two manual pages share, so that none reads as if the list were asked for at
     * each preview. Each place names the website just before it, as in "Tabularr asks
     * presets.tabularr.com for its list of presets", so that "its list" has something to refer to.
     */
    private const string WHAT_IS_ASKED = ' for its list of presets at most once a day, asks once for each preset you preview, and tells the site once more when you save one.';

    public function testEveryPlaceThatSaysWhatIsAskedSaysAllThree(): void
    {
        $places = [
            'web/assets/js/app/online-presets.js' => [self::WHAT_IS_ASKED],
            'src/Web/Config/Feature.php' => [self::WHAT_IS_ASKED],
            'site/content/manual/media-table/columns.md' => [self::WHAT_IS_ASKED, 'this server\'s internet address'],
            'site/content/manual/settings/media-table.md' => [self::WHAT_IS_ASKED, 'this server\'s internet address'],
            'site/content/manual/reference/privacy.md' => ['Once for the list, which comes in up to ' . OnlinePresetClient::MOST_LIST_PARTS . ' parts asked for together', 'Once for each preset you preview', 'Once more when you save one', 'internet address'],
            'site/content/manual/reference/website-privacy.md' => ['one for each part of the list, one for each preset previewed, and once more when one is saved'],
        ];
        $this->assertSaid($places);
    }

    /** {@see \Tests\Integration\Presets\SourcesOverMariaDbTest} and {@see PresetSourceTravelsTest} hold what they say. */
    public function testEveryPlaceThatSaysWhereAnAuthorsNameGoesSaysThatCopiesKeepIt(): void
    {
        $this->assertSaid([
            'site/content/manual/reference/website-privacy.md' => ['Your GitHub login is in the copies people take of your presets', 'A copy that somebody took before, in their Tabularr or as a file, keeps your login', 'Copies that people took before keep your name'],
            'site/content/manual/reference/privacy.md' => ['as their GitHub name', 'also after the author deleted their account there', 'A preset you made names nobody'],
            'presets/templates/submit.php' => ['It is in the copies people take, and they keep it when you delete your account.'],
        ]);
    }

    /** @param array<string, list<string>> $places */
    private function assertSaid(array $places): void
    {
        foreach ($places as $file => $texts) {
            foreach ($texts as $text) {
                self::assertStringContainsString($text, (string) file_get_contents(self::ROOT . '/' . $file), $file);
            }
        }
    }

    private function section(): string
    {
        self::assertSame(1, preg_match('/^## Online Presets$(.*?)^## /ms', (string) file_get_contents(self::PRIVACY), $found));

        return $found[1] ?? '';
    }
}
