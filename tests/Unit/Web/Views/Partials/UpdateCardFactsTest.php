<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Scheduling\Models\Schedule;
use App\Updates\OldMacApp;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Updates section on Settings → Status, which reads as the Version section beside it does:
 * one fact to a row with its label on the left, and the buttons in a row of their own under them,
 * so Check Now and the install button stay in one place whatever the state of the check.
 */
final class UpdateCardFactsTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['never_checked', 'up_to_date', 'no_release', 'available', 'refused', 'failed'] as $state) {
            yield $state => [$state];
        }
    }

    /** Every state of a configured card has the same five labeled rows, in the same order. */
    #[DataProvider('states')]
    public function testEveryStateHasTheSameLabeledRows(string $state): void
    {
        $xpath = $this->xpath($this->render(['state' => $state]));

        $labels = [];
        foreach ($xpath->query('//dl[contains(@class, "settings-facts")]/div[contains(@class, "settings-fact")]/dt') ?: [] as $label) {
            self::assertInstanceOf(DOMElement::class, $label);
            $labels[] = trim($label->textContent);
        }

        self::assertSame(['Latest Release', 'Channel', 'Last Checked', 'Scheduled Check', 'What It Sends'], $labels);
        self::assertSame(1, $this->countNodes($xpath, '//div[contains(@class, "settings-facts-actions")]//button[@data-update-action="check"]'));
    }

    /**
     * The update worked, so the note says that before it names the hidden folder the update could
     * not delete, and its steps start where the folder is.
     */
    public function testLastUpdateSaysWhereTheOldMacAppIsAndHowToDeleteIt(): void
    {
        $xpath = $this->xpath($this->render(['oldMacApp' => new OldMacApp('/Applications', '.Tabularr.app.update-812', '0.2.0')]));
        $note = $this->fact($xpath, 'Last Update');

        self::assertStringStartsWith('Tabularr was updated, but the old version, 0.2.0, could not be deleted, because another account on this Mac installed it.', $note);
        self::assertStringContainsString('in the Applications folder as the hidden folder .Tabularr.app.update-812, which Tabularr does not use.', $note);
        self::assertSame(4, $this->countNodes($xpath, '//*[@data-old-mac-app]//li'));
        self::assertStringContainsString('choose ' . SettingsPath::of('Go', 'Applications') . ' in the menus at the top of the screen', $note);
        self::assertSame(0, $this->countNodes($xpath, '//*[contains(@class, "settings-row-desc--warn")]'), 'The update worked, so nothing warns.');
    }

    public function testAnOldMacAppInAnotherFolderIsReachedByItsPath(): void
    {
        $note = $this->fact($this->xpath($this->render([
            'oldMacApp' => new OldMacApp('/Volumes/Work & Play', '.Tabularr.app.old-9', '0.2.0'),
            'refusal'   => 'The new app could not be copied.',
        ])), 'Last Update');

        self::assertStringStartsWith('The new app could not be copied. Tabularr was updated, but the old version', $note);
        self::assertStringContainsString('choose ' . SettingsPath::of('Go', 'Go to Folder') . ' in the menus at the top of the screen, type /Volumes/Work & Play, and press Return.', $note);
    }

    /** A newer release puts the install button beside Check Now, under the rows. */
    public function testTheInstallButtonSitsBesideCheckNow(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'available', 'latestVersion' => '0.2.0-beta', 'canApply' => true]));

        self::assertSame(2, $this->countNodes($xpath, '//div[contains(@class, "settings-facts-buttons")]/button'));
        self::assertStringContainsString('Update available', $this->fact($xpath, 'Latest Release'));
    }

    /**
     * A newer release is news rather than a fault, so its badge takes the info tone and the info
     * icon, as the top bar's reminder of it does, and never the warning tone.
     */
    public function testANewerReleaseIsMarkedInTheInfoTone(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'available', 'latestVersion' => '0.2.0-beta', 'canApply' => true]));

        $badges = $xpath->query('//span[contains(@class, "badge") and contains(., "Update available")]');
        self::assertNotFalse($badges);
        $badge = $badges->item(0);
        self::assertInstanceOf(DOMElement::class, $badge);
        self::assertStringContainsString('badge--info', $badge->getAttribute('class'));
        self::assertStringNotContainsString('badge--warning', $badge->getAttribute('class'));
        self::assertSame(1, $this->countNodes($xpath, '//span[contains(@class, "badge--info")]/i[contains(@class, "fa-circle-info")]'));
        self::assertSame(0, $this->countNodes($xpath, '//i[contains(@class, "fa-triangle-exclamation")]'));
    }

    /** Scheduled Check says when the system schedule runs and links to the page that changes it. */
    public function testScheduledCheckSaysWhenItRunsAndWhereToChangeIt(): void
    {
        $schedule = new Schedule(7, 'Check for Updates', Schedule::KIND_SYSTEM, 'update-check', 'abcd1234', [], [], [], 1, 'days', '06:00', true, '2026-12-04 06:00:00', null, null, '2026-12-01', '2026-12-01');
        $xpath = $this->xpath($this->render(['dailyCheck' => $schedule]));

        $cadence = $schedule->cadence()->describe();
        self::assertSame($cadence, substr($this->fact($xpath, 'Scheduled Check'), 0, strlen($cadence)));
        self::assertSame(1, $this->countNodes($xpath, '//dd[contains(@class, "settings-fact-value")]//a[@href="/settings/system-schedules"]'));

        $off = new Schedule(7, 'Check for Updates', Schedule::KIND_SYSTEM, 'update-check', 'abcd1234', [], [], [], 1, 'days', '06:00', false, '2026-12-04 06:00:00', null, null, '2026-12-01', '2026-12-01');
        self::assertStringStartsWith('Turned off', $this->fact($this->xpath($this->render(['dailyCheck' => $off])), 'Scheduled Check'));
    }

    /**
     * System Schedules lets a person run the check every few hours or every few days, so the
     * row's label and its sentence name no cadence of their own, and only the value says when
     * the check runs.
     */
    public function testACheckThatIsNotDailyIsNeverCalledDaily(): void
    {
        $everySixHours = new Schedule(7, 'Check for Updates', Schedule::KIND_SYSTEM, 'update-check', 'abcd1234', [], [], [], 6, 'hours', null, true, '2026-12-04 06:00:00', null, null, '2026-12-01', '2026-12-01');
        $html = $this->render(['dailyCheck' => $everySixHours]);
        $xpath = $this->xpath($html);

        $cadence = $everySixHours->cadence()->describe();
        self::assertSame($cadence, substr($this->fact($xpath, 'Scheduled Check'), 0, strlen($cadence)));
        self::assertStringNotContainsStringIgnoringCase('daily', strip_tags($html));
    }

    /** A pin to a channel with no release says how to follow this build's own channel again. */
    public function testAReleaseOnAnotherChannelSaysToChooseAutomatic(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'no_release', 'channelPin' => 'stable', 'channel' => 'stable']));

        self::assertStringContainsString('No release listed', $this->fact($xpath, 'Latest Release'));
        self::assertStringContainsString('to Automatic to follow this build\'s own channel', $this->fact($xpath, 'Channel'));
    }

    /**
     * A build newer than every release, such as one made from a checkout, is no release, so the
     * card names the newest release and says that this installation runs a newer build.
     */
    public function testABuildNewerThanTheNewestReleaseIsNotCalledTheRelease(): void
    {
        $xpath = $this->xpath($this->render([
            'currentVersion' => '0.2.0.25459-beta',
            'latestVersion'  => '0.2.0.23410-beta',
            'runsNewer'      => true,
        ]));

        self::assertStringContainsString(
            '0.2.0.23410-beta Up to date This installation runs 0.2.0.25459-beta, which is newer than the newest release.',
            $this->fact($xpath, 'Latest Release'),
        );
        // The sentence stands on its own line under the version and its badge, so the badge ends
        // the version's line rather than standing between two pieces of sentence.
        $captions = $xpath->query('//dt[normalize-space()="Latest Release"]/following-sibling::dd/span[contains(@class, "settings-fact-caption")]');
        self::assertNotFalse($captions);
        $caption = $captions->item(0);
        self::assertInstanceOf(DOMElement::class, $caption);
        self::assertStringContainsString('settings-fact-caption--own-line', $caption->getAttribute('class'));
    }

    /** An update that is available keeps its sentence beside its badge, because only the newer build's sentence moves. */
    public function testAnAvailableUpdateKeepsItsSentenceBesideItsBadge(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'available', 'latestVersion' => '0.3.0-beta']));

        self::assertSame(0, $this->countNodes($xpath, '//*[contains(@class, "settings-fact-caption--own-line")]'));
    }

    /**
     * What a newer version asks a person to do before they update stands above the install
     * button, so it is read before the button acts, and the confirmation points back to it.
     */
    public function testBeforeYouUpdateStandsAboveTheInstallButton(): void
    {
        $html = $this->render([
            'state'            => 'available',
            'latestVersion'    => '0.2.0-beta',
            'canApply'         => true,
            'beforeYouUpdate'  => ['Change your scripts first.', 'Sign in again after the update.'],
        ]);
        $xpath = $this->xpath($html);

        $items = [];
        foreach ($xpath->query('//div[contains(@class, "update-before")]//li') ?: [] as $item) {
            self::assertInstanceOf(DOMElement::class, $item);
            $items[] = trim($item->textContent);
        }
        self::assertSame(['Change your scripts first.', 'Sign in again after the update.'], $items);
        self::assertLessThan(strpos($html, 'data-update-action="apply"'), strpos($html, 'update-before'));
        self::assertStringContainsString('Read Before You Update', self::evaluated($xpath, 'string(//button[@data-update-action="apply"]/@hx-confirm)'));
    }

    /**
     * Every installation that can update itself offers one Install Update button, and the sentence
     * under it says what the button does there before anyone chooses it.
     */
    public function testInstallUpdateSaysWhatItDoesBeforeItIsChosen(): void
    {
        $xpath = $this->xpath($this->render([
            'state'           => 'available',
            'latestVersion'   => '0.2.0-beta',
            'canApply'        => true,
            'installSentence' => NameMark::fromStars('*Install Update* downloads the installer, checks it against the signed update feed, and runs it.'),
        ]));

        self::assertSame('Install Update', trim(self::evaluated($xpath, 'string(//button[@data-update-action="apply"])')));
        self::assertSame('Install Update', self::evaluated($xpath, 'string(//button[@data-update-action="apply"]/@data-confirm-title)'));
        self::assertSame(
            'Install Update downloads the installer, checks it against the signed update feed, and runs it.',
            trim(self::evaluated($xpath, 'string(//div[contains(@class, "settings-facts-actions")]/p[@data-update-does])')),
        );
        // The sentence names the button with its mark, so the name stands out as on every page.
        self::assertSame('Install Update', self::evaluated($xpath, 'string(//p[@data-update-does]/span[@class="option-name"])'));
    }

    /**
     * A Windows service that is not an administrator installs with a person's Yes at the tray icon,
     * so its button is Install Update and its confirmation says who allows the installer.
     */
    public function testAnInstallThroughTheTrayHasInstallUpdateAndSaysWhoAllowsIt(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'available', 'latestVersion' => '0.2.0-beta', 'canApply' => true, 'throughTray' => true,
            'installSentence' => 'Install Update downloads the installer.']));

        self::assertSame('Install Update', trim(self::evaluated($xpath, 'string(//button[@data-update-action="apply"])')));
        self::assertSame(
            'Download and install 0.2.0-beta? A person signed in to Windows allows the installer at the Tabularr tray icon, and then Tabularr stops, updates, and restarts.',
            self::evaluated($xpath, 'string(//button[@data-update-action="apply"]/@hx-confirm)'),
        );
        self::assertSame(1, $this->countNodes($xpath, '//p[@data-update-does]'));
    }

    /** A release that asks nothing shows no such list. */
    public function testAReleaseThatAsksNothingShowsNoList(): void
    {
        self::assertStringNotContainsString('update-before', $this->render(['state' => 'available', 'latestVersion' => '0.2.0-beta', 'canApply' => true]));
    }

    /** The newest release that this installation runs gets no such sentence. */
    public function testTheNewestReleaseGetsNoNewerSentence(): void
    {
        self::assertStringNotContainsString('newer than', $this->fact($this->xpath($this->render()), 'Latest Release'));
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return $this->renderer->render('partials/settings/status/update-card.php', array_merge([
            'state'          => 'up_to_date',
            'currentVersion' => '0.1.0-beta',
            'latestVersion'  => '0.1.0-beta',
            'channel'        => 'beta',
            'checkedAt'      => '',
            'notesUrl'       => 'https://example.test/notes',
            'error'          => '',
            'canApply'       => false,
            'throughTray'      => false,
            'configured'     => true,
            'feedHost'       => 'example.test',
            'channelPin'     => '',
            'csrfToken'      => 'csrf-token',
        ], $overrides));
    }

    /** The string an XPath expression such as string(...) gives. */
    private static function evaluated(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate($expression);
        self::assertIsString($value);

        return $value;
    }

    private function fact(DOMXPath $xpath, string $label): string
    {
        $nodes = $xpath->query('//div[contains(@class, "settings-fact")][dt[normalize-space()="' . $label . '"]]/dd');
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, 'one ' . $label . ' row');

        $value = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $value);

        return trim((string) preg_replace('/\s+/', ' ', $value->textContent));
    }

    private function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }
}
