<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Auth\ApiToken;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\SettingsPath;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceipt;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Presenters\ServiceMark;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\FakeMediaManagerWebhookReader;
use Tests\Support\Connections\WebhookReadersFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the Triggers page: its list, its activity view and the trigger wizard it carries.
 *
 * `tests/js/trigger-wizard.test.js` drives `app/trigger-wizard` over a copy of the wizard's
 * markup, and jsdom answers a missing id with null, so the id list here is what fails when
 * the real view loses one.
 */
final class TriggersSettingsViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $_SESSION['_csrf_token'] = 'test-token';
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $this->renderer->setGlobal('developmentMode', false);
    }

    public function testTheEmptyListSaysHowToStart(): void
    {
        $html = $this->render();

        self::assertStringContainsString('No triggers yet. <span class="option-name">Add Trigger</span> sets one up', $html);
        self::assertStringContainsString('<h1 class="settings-action-bar-title">Triggers</h1>', $html);
        self::assertStringContainsString('id="webhook-setup-open"', $html);
    }

    public function testBazarrInstructionsNameTheMenusForEachVersion(): void
    {
        $xpath = $this->xpath($this->render());
        $instructions = trim($this->text($this->element($xpath, '//*[@id="wizard-bazarr-webhook-block"]/p[1]')));

        self::assertSame(
            'In Bazarr 1.6.1 and later, open ' . SettingsPath::of('Settings', 'Application', 'General', 'Incoming Webhooks') . '. '
            . 'In 1.5.4 to 1.6.0 it is ' . SettingsPath::of('Settings', 'General', 'External Integrations') . '. '
            . 'An older Bazarr has no external webhook, so update it first.',
            $instructions,
        );
    }

    /** A trigger runs its presets with nobody asked, so its row says when they can remove tracks. */
    public function testATriggerWhosePresetsRemoveTracksCarriesTheBadge(): void
    {
        $row = fn(bool $removes): string => $this->render(['rows' => [$this->row(new Trigger(7, 'Sonarr imports', 'sonarr', 'abc12345', 3, true, [4], '', ''), presetNames: ['English'], removesTracks: $removes)]]);

        self::assertStringContainsString('>Removes Tracks</span>', $row(true));
        self::assertStringNotContainsString('Removes Tracks', $row(false));
    }

    /** A row carries what the wizard reopens on, and names its source, task and presets. */
    public function testARowCarriesTheStoredFieldsAndNamesTheTaskAndPresets(): void
    {
        $xpath = $this->xpath($this->render(['rows' => [$this->row(new Trigger(7, 'Sonarr imports', 'sonarr', 'abc12345', 3, true, [4, 9], '', ''), presetNames: ['English', 'Japanese'])]]));

        $row = $this->element($xpath, '//tr[contains(@class, "triggers-row")]');
        self::assertSame('7', $row->getAttribute('data-trigger-id'));
        self::assertSame('Sonarr imports', $row->getAttribute('data-trigger-name'));
        self::assertSame('sonarr', $row->getAttribute('data-trigger-source'));
        self::assertSame('abc12345', $row->getAttribute('data-task-key'));
        self::assertSame('4,9', $row->getAttribute('data-preset-ids'));
        self::assertSame('3', $row->getAttribute('data-token-id'));
        $text = $this->text($row);
        self::assertStringContainsString('Sonarr', $text);
        self::assertStringContainsString('Clean Subtitle Files', $text);
        self::assertStringContainsString('Presets: English, Japanese', $text);
        self::assertStringContainsString('Never', $text);

        $switch = $this->element($xpath, '//tr//input[@role="switch"]');
        self::assertTrue($switch->hasAttribute('checked'));
        self::assertSame('triggers.toggle', $switch->getAttribute('data-action-change'));
    }

    public function testATriggerWithoutPresetsRunsTheTaskDefaults(): void
    {
        $xpath = $this->xpath($this->render(['rows' => [$this->row(new Trigger(1, 'Script', 'script', 'abc12345', 3, false, [], '', ''))]]));

        $row = $this->element($xpath, '//tr[contains(@class, "triggers-row")]');
        self::assertStringContainsString('Task Defaults', $this->text($row));
        self::assertStringContainsString('is-disabled', $row->getAttribute('class'));
        self::assertFalse($this->element($xpath, '//tr//input[@role="switch"]')->hasAttribute('checked'));
    }

    /** The list has the rows of every settings list, and its source a column of its own. */
    public function testTheListIsASettingsListWithTheSourceInAColumn(): void
    {
        $xpath = $this->xpath($this->render(['rows' => [$this->row(new Trigger(1, 'Imports', 'sonarr', 'abc12345', 3, true, [], '', ''))]]));

        $class = $this->element($xpath, '//table[.//tr[contains(@class, "triggers-row")]]')->getAttribute('class');
        self::assertStringContainsString('data-table--lg', $class);
        self::assertStringContainsString('data-table--inset', $class);
        self::assertSame('Source', trim($this->element($xpath, '(//thead//th)[2]')->textContent));
        self::assertSame('Sonarr', trim($this->element($xpath, '(//tr[contains(@class, "triggers-row")]/td)[2]')->textContent));
        self::assertSame('Imports', trim($this->element($xpath, '(//tr[contains(@class, "triggers-row")]/td)[1]')->textContent));
    }

    /**
     * The Source column draws the app's mark before its name, the small mark the Connections
     * table draws, so triggers of several apps tell apart at a glance. A source with no logo,
     * such as a script, gets the letter tile.
     */
    public function testTheSourceColumnDrawsTheAppsMarkBeforeItsName(): void
    {
        $html = $this->render(['rows' => [
            $this->row(new Trigger(1, 'Imports', 'sonarr', 'abc12345', 3, true, [], '', '')),
            $this->row(new Trigger(2, 'Script Scan', Trigger::SOURCE_SCRIPT, 'abc12345', 3, true, [], '', '')),
        ]]);
        $xpath = $this->xpath($html);

        self::assertStringContainsString('<span class="triggers-source">' . ServiceMark::html('sonarr', 'sm') . '<span class="triggers-source-name">Sonarr</span></span>', $html);
        self::assertStringContainsString('<span class="triggers-source">' . ServiceMark::html(Trigger::SOURCE_SCRIPT, 'sm') . '<span class="triggers-source-name">Script</span></span>', $html);
        self::assertSame(1, $this->countNodes($xpath, '(//tr[contains(@class, "triggers-row")]/td)[2]//img[contains(@class, "settings-mark__logo")] | (//tr[contains(@class, "triggers-row")]/td)[2]//*[contains(@class, "settings-mark__logo")]'));
        self::assertSame('S', trim($this->element($xpath, '(//tr[contains(@class, "triggers-row")])[2]/td[2]//span[contains(@class, "settings-mark--letter")]')->textContent));
    }

    /** No cell holds more than two lines, whatever is wrong with the trigger. */
    public function testNoCellHoldsMoreThanTwoLines(): void
    {
        $row = $this->row(
            new Trigger(1, 'Imports', 'sonarr', 'abc12345', 3, true, [4], '', ''),
            ['English'],
            'Needs a token. Edit it to choose one.',
            new TriggerReceipt(5, 1, '2026-10-26 12:00:00', 'Download', 1, TriggerOutcome::Rejected, 'The reason.', null),
        );
        $row['optionProblem'] = 'Cannot run. Its task no longer exists.';
        $xpath = $this->xpath($this->render(['rows' => [$row]]));

        foreach ($this->elements($xpath, '//tr[contains(@class, "triggers-row")]/td') as $cell) {
            self::assertLessThanOrEqual(2, $this->countNodes($xpath, $cell->getNodePath() . '//*[contains(@class, "data-table__line")]'));
        }
        $problem = 'Needs a token. Edit it to choose one. Cannot run. Its task no longer exists.';
        self::assertSame(1, $this->countNodes($xpath, '//span[contains(@class, "data-table__line") and @role="note" and @tabindex="0" and @data-tooltip="' . $problem . '"]'), 'The line clips, so a keyboard focus on it says all of it. A focus stop inside the clipping line would lose its outline.');
    }

    /** A trigger that cannot fire for want of a token says so under its name. */
    public function testATriggerThatNeedsATokenSaysSo(): void
    {
        $xpath = $this->xpath($this->render(['rows' => [$this->row(
            new Trigger(1, 'Imported', 'radarr', 'abc12345', null, false, [], '', ''),
            tokenProblem: 'Needs a token. Edit it to choose one.',
        )]]));

        $problem = $this->element($xpath, '//*[@class="triggers-problem"]');
        self::assertStringContainsString('Needs a token. Edit it to choose one.', $problem->textContent);
        self::assertSame(1, $this->countNodes($xpath, '//*[@class="triggers-problem"]/span[contains(@class, "state-dot--warning")]'));
    }

    /**
     * A trigger whose URL changed names the old path under its name until Copy URL copies the
     * new one, and its row carries the uid the URL is built from.
     */
    public function testATriggerWhoseUrlChangedNamesTheOldOne(): void
    {
        $uid = str_repeat('ab', 16);
        $xpath = $this->xpath($this->render(['rows' => [$this->row(
            new Trigger(12, 'Imports', 'sonarr', 'abc12345', 3, true, [], '', '', uid: $uid, retiredHookPath: '/hooks/triggers/12'),
            tokenProblem: 'Needs a token. Edit it to choose one.',
        )]]));

        $row = $this->element($xpath, '//tr[contains(@class, "triggers-row")]');
        self::assertSame([$uid, '/hooks/triggers/12'], [$row->getAttribute('data-trigger-uid'), $row->getAttribute('data-retired-hook-path')]);
        $problem = $this->element($xpath, '//*[@class="triggers-problem"]');
        self::assertSame('Its URL changed. Copy URL, then paste it into Sonarr in place of /hooks/triggers/12.', trim($problem->textContent));
        self::assertSame(1, $this->countNodes($xpath, '//*[@class="triggers-problem"]'), 'one note under the name');
        self::assertSame(
            1,
            $this->countNodes($xpath, '//span[@class="data-table__whole" and @role="note"]/span[@class="triggers-problem"]'),
            'The note wraps rather than cut, because its end names the old address a person has to find in the other app.',
        );

        $plain = $this->xpath($this->render(['rows' => [$this->row(new Trigger(12, 'Imports', 'sonarr', 'abc12345', 3, true, [], '', '', uid: $uid))]]));
        self::assertFalse($this->element($plain, '//tr[contains(@class, "triggers-row")]')->hasAttribute('data-retired-hook-path'));
        self::assertSame(0, $this->countNodes($plain, '//*[@class="triggers-problem"]'));
    }

    /** @return array<string, array{TriggerOutcome, string}> */
    public static function outcomeDots(): array
    {
        return [
            'queued is live'     => [TriggerOutcome::Queued, 'state-dot'],
            'test is live'       => [TriggerOutcome::Test, 'state-dot'],
            'ignored is muted'   => [TriggerOutcome::Ignored, 'state-dot state-dot--muted'],
            'skipped is muted'   => [TriggerOutcome::Skipped, 'state-dot state-dot--muted'],
            'rejected is a warning' => [TriggerOutcome::Rejected, 'state-dot state-dot--warning'],
        ];
    }

    /** The last request shows its outcome with a state dot. */
    #[DataProvider('outcomeDots')]
    public function testTheLastRequestShowsItsOutcomeDot(TriggerOutcome $outcome, string $class): void
    {
        $receipt = new TriggerReceipt(5, 1, '2026-10-26 12:00:00', 'Download', 1, $outcome, 'The reason.', null);
        $xpath = $this->xpath($this->render(['rows' => [$this->row(new Trigger(1, 'Sonarr', 'sonarr', 'abc12345', 3, true, [], '', ''), latest: $receipt)]]));

        $line = $this->element($xpath, '//tr//span[@data-tooltip="The reason."]');
        self::assertStringContainsString($outcome->label(), $line->textContent);
        self::assertSame($class, $this->element($xpath, '//tr//span[@data-tooltip="The reason."]/span[@class="triggers-outcome"]/span')->getAttribute('class'));
    }

    /** Every receipt is a row, and a queued one links to its run in the task monitor. */
    public function testTheActivityListsEachRequestAndLinksAQueuedOneToItsRun(): void
    {
        $html = $this->renderer->render('partials/settings/triggers/activity.php', [
            'trigger'  => new Trigger(1, 'Sonarr imports', 'sonarr', 'abc12345', 3, true, [], '', ''),
            'receipts' => [
                new TriggerReceipt(3, 1, '2026-10-26 12:02:00', 'Download', 1, TriggerOutcome::Queued, null, 4411),
                new TriggerReceipt(2, 1, '2026-10-26 12:01:00', 'Test', 0, TriggerOutcome::Test, 'The test request reached the trigger.', null),
                new TriggerReceipt(1, 1, '2026-10-26 12:00:00', null, 0, TriggerOutcome::Rejected, 'The request carried another token.', null),
            ],
            'error'    => '',
        ]);
        $xpath = $this->xpath($html);

        self::assertSame(3, $this->countNodes($xpath, '//tr[contains(@class, "triggers-receipt")]'));
        self::assertSame(['queued', 'test', 'rejected'], array_map(
            static fn(DOMElement $row): string => $row->getAttribute('data-outcome'),
            $this->elements($xpath, '//tr[contains(@class, "triggers-receipt")]'),
        ));
        self::assertSame('/tasks?job=4411', $this->element($xpath, '//a[contains(@class, "reference-link")]')->getAttribute('href'));
        self::assertSame(1, $this->countNodes($xpath, '//a[contains(@class, "reference-link")]'), 'Only a queued request has a run.');
        self::assertSame(
            ['Received', 'Outcome', 'Event', 'Paths', 'Detail', 'Task'],
            array_map(static fn(DOMElement $head): string => trim($head->textContent), $this->elements($xpath, '//thead//th')),
        );
        $cells = fn(int $row): array => array_map(
            static fn(DOMElement $cell): string => trim($cell->textContent),
            array_slice($this->elements($xpath, '(//tr[contains(@class, "triggers-receipt")])[' . $row . ']/td'), 2, 3),
        );
        self::assertSame(['Download', '1', '—'], $cells(1));
        self::assertSame(['Test', '—', 'The test request reached the trigger.'], $cells(2));
        self::assertSame(['—', '—', 'The request carried another token.'], $cells(3));
    }

    public function testTheActivityOfAMissingTriggerSaysSo(): void
    {
        $html = $this->renderer->render('partials/settings/triggers/activity.php', ['trigger' => null, 'receipts' => [], 'error' => 'This trigger no longer exists.']);

        self::assertStringContainsString('This trigger no longer exists.', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function testTheActivityOfAQuietTriggerSaysNothingArrivedYet(): void
    {
        $html = $this->renderer->render('partials/settings/triggers/activity.php', [
            'trigger'  => new Trigger(1, 'Bazarr', 'bazarr', 'abc12345', 3, true, [], '', ''),
            'receipts' => [],
            'error'    => '',
        ]);

        self::assertStringContainsString('No requests yet.', $html);
    }

    /**
     * Every element `app/trigger-wizard` addresses by id, asserted against the real view.
     */
    public function testTheWizardMarkupCarriesEveryElementTheModuleAddresses(): void
    {
        $xpath = $this->xpath($this->render([
            'presets' => [['id' => 4, 'preset_name' => 'Aggressive', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'menu' => ['value' => '4', 'label' => 'Aggressive']]],
            'tokens'  => [new ApiToken(1, 'Bazarr', 'tbr_abcdef0123456789', ['triggers:fire'], null, null, '', '')],
            'subtitleManagers' => [['id' => 'bazarr', 'name' => 'Bazarr']],
        ]));

        // The module reads the Bazarr URL as a textarea's value, as the fixture of
        // tests/js/trigger-wizard.test.js draws it.
        self::assertSame(1, $this->countNodes($xpath, '//textarea[@id="wizard-bazarr-url"]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="wizard-bazarr-set"]//button[@data-wizard-set-subtitle-webhook="bazarr"][@data-wizard-set-name="Bazarr"]'));

        foreach ([
            'wizard-bazarr-set', 'wizard-bazarr-set-status',
            'webhook-setup-modal', 'webhook-setup-open', 'webhook-setup-close', 'webhook-setup-title',
            'webhook-setup-mark', 'webhook-setup-subtitle', 'wizard-kind-picker', 'wizard-progress',
            'wizard-back', 'wizard-change-source', 'wizard-cancel',
            'wizard-next', 'wizard-save', 'wizard-save-status', 'wizard-done',
            'wizard-step1-status', 'wizard-name',
            'wizard-source', 'wizard-command-format', 'wizard-task', 'wizard-preset',
            'wizard-preset-new', 'wizard-preset-edit',
            'wizard-command-format-row', 'wizard-path-variable-row',
            'wizard-path-variable', 'wizard-preset-row',
            'wizard-token-select', 'wizard-token-status', 'wizard-create-token-toggle', 'wizard-create-token-row',
            'wizard-new-token-label', 'wizard-create-token-btn', 'wizard-create-status',
            'wizard-path-mappings', 'wizard-add-mapping',
            'wizard-token-error',
            'wizard-webhook-block', 'wizard-app-name', 'wizard-url', 'wizard-url-copy',
            'wizard-password', 'wizard-password-copy', 'wizard-webhook-events',
            'wizard-summary-task', 'wizard-summary-preset',
            'wizard-bazarr-webhook-block', 'wizard-bazarr-url', 'wizard-bazarr-url-copy',
            'wizard-bazarr-password', 'wizard-bazarr-password-copy',
            'wizard-bazarr-summary-task', 'wizard-bazarr-summary-preset',
            'wizard-custom-webhook-block', 'wizard-custom-url', 'wizard-custom-url-copy',
            'wizard-custom-header-value', 'wizard-custom-header-value-copy',
            'wizard-custom-summary-task', 'wizard-custom-summary-preset',
            'wizard-shell-block', 'wizard-shell-command',
            'wizard-shell-command-copy', 'wizard-shell-command-reveal',
            'wizard-shell-summary-task', 'wizard-shell-summary-preset',
            'wizard-shell-intro-source', 'wizard-shell-intro-prompt',
            'wizard-shell-paste-into-source', 'wizard-shell-paste-into-prompt',
            'wizard-shell-variable-hint', 'wizard-shell-save-step', 'wizard-shell-prompt-step',
            'wizard-shell-source-note',
            'triggers-list', 'trigger-activity-modal', 'trigger-activity-body',
        ] as $id) {
            self::assertSame(
                1,
                $this->countNodes($xpath, '//*[@id="' . $id . '"]'),
                sprintf('#%s is addressed by app/trigger-wizard or app/settings-triggers and must exist exactly once.', $id),
            );
        }

        self::assertSame(3, $this->countNodes($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " wizard-step ")]'));
        self::assertSame(3, $this->countNodes($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " step-progress-step ")]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " wizard-create-token-cta ")]'));
    }

    /** The wizard says trigger, and integration appears only in Bazarr's own menu name. */
    public function testTheWizardSaysTriggerExceptForBazarrsMenuName(): void
    {
        $xpath = $this->xpath($this->render());

        $modal = $this->element($xpath, '//*[@id="webhook-setup-modal"]');
        self::assertSame('Add Trigger', trim($this->element($xpath, '//*[@id="webhook-setup-title"]')->textContent));
        self::assertStringContainsString('Trigger', $this->element($xpath, '//li[@data-step="1"]')->textContent);
        self::assertSame(1, substr_count($modal->textContent, SettingsPath::held('External Integrations')));
        self::assertStringNotContainsStringIgnoringCase('integration', str_replace(SettingsPath::held('External Integrations'), '', $modal->textContent));
    }

    /** Source and Task start blank: the picker chooses the source, and step 1 the task. */
    public function testTheWizardDoesNotPreselectASourceOrATask(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame('', $this->element($xpath, '//*[@id="wizard-source"]')->getAttribute('value'));
        self::assertSame('hidden', $this->element($xpath, '//*[@id="wizard-source"]')->getAttribute('type'));
        $task = $this->combo($xpath, 'wizard-task');
        self::assertSame('', $task['value'] ?? null);
        self::assertCount(2, is_array($task['options'] ?? null) ? $task['options'] : []);
    }

    /** The picker asks the kind first: media managers, Bazarr's subtitles, then a custom source. */
    public function testThePickerGroupsTheSourcesByKind(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(
            ['mediamanager', 'subtitles', 'custom'],
            array_map(static fn(DOMElement $card): string => $card->getAttribute('data-kind'), $this->elements($xpath, '//*[@id="wizard-kind-picker"]//button[contains(@class, "kind-card")]')),
        );
        $tiles = fn(string $kind): array => array_map(
            static fn(DOMElement $tile): string => $tile->getAttribute('data-service'),
            $this->elements($xpath, '//*[@data-kind-picker-page="' . $kind . '"]//button[contains(@class, "service-tile")]'),
        );
        self::assertSame(['radarr', 'sonarr', 'lidarr'], $tiles('mediamanager'));
        self::assertSame(['bazarr'], $tiles('subtitles'));
        self::assertSame(['custom-webhook', 'custom-command'], $tiles('custom'));
        self::assertSame('Add Media Manager Trigger', $this->element($xpath, '//*[@data-kind-picker-page="mediamanager"]')->getAttribute('data-kind-title'));
        self::assertSame('Media manager', $this->element($xpath, '//*[@data-kind-picker-page="mediamanager"]')->getAttribute('data-kind-label'));
    }

    /** A custom source has no logo, so its tile shows its icon on the accent square. */
    public function testACustomSourceTileShowsItsIcon(): void
    {
        $xpath = $this->xpath($this->render());

        $tile = $this->element($xpath, '//button[@data-service="custom-command"]');
        self::assertSame('Custom Command', $tile->getAttribute('data-service-label'));
        $mark = $this->element($xpath, '//button[@data-service="custom-command"]//*[contains(@class, "kind-picker-logo--icon")]/i');
        self::assertStringContainsString('fa-terminal', $mark->getAttribute('class'));
        self::assertSame('sonarr', $this->element($xpath, '//button[@data-service="sonarr"]//span[@data-logo]')->getAttribute('data-logo'));
        self::assertStringContainsString('Series', $this->text($this->element($xpath, '//button[@data-service="sonarr"]')));
    }

    /** Every source shape has a choice and a setup panel. */
    public function testTheWizardOffersNamedAndCustomSources(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(['radarr', 'sonarr', 'lidarr', 'bazarr', 'custom-webhook', 'custom-command'], array_column($this->sources($xpath), 'value'));
        self::assertSame(['Linux or macOS', 'Windows', 'PowerShell Prompt'], array_column($this->options($xpath, 'wizard-command-format'), 'label'));
        self::assertTrue($this->element($xpath, '//*[@id="wizard-shell-block"]')->hasAttribute('hidden'));
        self::assertStringContainsString('api-token-code', $this->element($xpath, '//*[@id="wizard-shell-command"]')->getAttribute('class'));
    }

    /** A step-3 command reads one way for a source and another for a prompt. */
    public function testTheCommandPanelOpensOnTheSourceWording(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertFalse($this->element($xpath, '//*[@id="wizard-shell-intro-source"]')->hasAttribute('hidden'));
        self::assertTrue($this->element($xpath, '//*[@id="wizard-shell-intro-prompt"]')->hasAttribute('hidden'));
        self::assertTrue($this->element($xpath, '//*[@id="wizard-shell-prompt-step"]')->hasAttribute('hidden'));
    }

    /** The wizard's command field and its steps name a variable, and no text a source replaces. */
    public function testTheWizardNamesAPathVariableAndNoPlaceholder(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame('TABULARR_PATH', $this->element($xpath, '//*[@id="wizard-path-variable"]')->getAttribute('value'));
        self::assertStringNotContainsString('{{', $this->text($this->element($xpath, '//*[@id="webhook-setup-modal"]')));
        self::assertStringNotContainsString('post-processing', strtolower($this->text($this->element($xpath, '//*[@id="webhook-setup-modal"]'))));
    }

    /** Bazarr has one setup, and its card and its steps name the release that setup needs. */
    public function testBazarrOffersItsWebhookAloneAndNamesTheReleaseItNeeds(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(0, $this->countNodes($xpath, '//*[@id="wizard-method"]'));
        self::assertStringContainsString('Bazarr 1.5.4 or later', $this->text($this->element($xpath, '//button[@data-kind="subtitles"]')));
    }

    /** A script names its paths or sends runAll, and the step says a request with neither or both is refused. */
    public function testTheCustomWebhookStepSaysToSendPathsOrRunAll(): void
    {
        $xpath = $this->xpath($this->render());

        $text = $this->text($this->element($xpath, '//*[@id="wizard-custom-webhook-block"]'));
        self::assertStringContainsString('To run the task over every library instead, send runAll=true and no paths.', $text);
        self::assertStringContainsString('A task that works on files refuses a request that sends neither, and every task refuses one that sends both.', $text);
    }

    public function testTheBazarrWebhookStepsSayToSaveBeforeTestingAndNameTheWait(): void
    {
        $xpath = $this->xpath($this->render());

        $text = $this->text($this->element($xpath, '//*[@id="wizard-bazarr-webhook-block"]'));
        $minutes = max(1, (int) round(SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS / 60));
        self::assertStringContainsString("Save the settings, then use Test Connection. Bazarr's test reads the saved webhook", $text);
        self::assertStringContainsString('Bazarr 1.6.2 and later name the subtitle they wrote, so the task runs on that file right away', $text);
        self::assertStringContainsString('a deleted subtitle starts nothing', $text);
        self::assertStringContainsString('about ' . $minutes . ' minutes later', $text);
    }

    /**
     * A trigger's token must hold triggers:fire and be usable, so the wizard offers no other.
     */
    public function testTheWizardOffersOnlyTokensThatMayFireATrigger(): void
    {
        $xpath = $this->xpath($this->render(['tokens' => [
            new ApiToken(1, 'Fire', 'tbr_fire_0123456789', ['triggers:fire'], null, null, '', ''),
            new ApiToken(2, 'Launcher', 'tbr_launch_0123456789', ['tasks:run'], null, null, '', ''),
            new ApiToken(3, 'Revoked', 'tbr_revoked_0123456789', ['triggers:fire'], '2026-10-01 00:00:00', null, '', ''),
        ]]));

        self::assertSame(['Fire'], array_column($this->options($xpath, 'wizard-token-select'), 'label'));
    }

    /**
     * With no token to pick, the create panel starts open in place of the Token row. The row
     * still renders, empty and hidden, so a minted token has a field to show up in, and the
     * panel has no way back to a pick that does not exist.
     */
    public function testTheWizardExplainsWhyItAsksForANewTokenWhenNoneMayFire(): void
    {
        $xpath = $this->xpath($this->render(['tokens' => [
            new ApiToken(2, 'Launcher', 'tbr_launch_0123456789', ['tasks:run'], null, null, '', ''),
        ]]));

        self::assertSame([], $this->options($xpath, 'wizard-token-select'));
        self::assertSame('No token yet', $this->combo($xpath, 'wizard-token-select')['placeholder'] ?? null);
        self::assertFalse($this->element($xpath, '//*[@id="wizard-create-token-row"]')->hasAttribute('hidden'));
        self::assertTrue($this->element($xpath, '//*[@id="wizard-token-row"]')->hasAttribute('hidden'));
        self::assertTrue($this->element($xpath, '//*[@id="wizard-use-existing-token"]')->hasAttribute('hidden'));
        $step = $this->element($xpath, '//div[contains(concat(" ", normalize-space(@class), " "), " wizard-step ")][@data-step="2"]');
        self::assertStringContainsString('None of the existing tokens may fire a trigger', $this->element($xpath, '//*[@id="wizard-no-token-note"]')->textContent);
        self::assertSame(1, $this->countNodes($xpath, '//div[@data-step="2"]//*[@id="wizard-no-token-note"]'));
        self::assertStringContainsString('None of the existing tokens may fire a trigger', $step->textContent);
    }

    /** With a token to pick, step 2 reads as a pick and the create panel waits behind its toggle. */
    public function testTheWizardHidesTheCreatePanelWhenATokenMayFire(): void
    {
        $xpath = $this->xpath($this->render(['tokens' => [
            new ApiToken(1, 'Fire', 'tbr_fire_0123456789', ['triggers:fire'], null, null, '', ''),
        ]]));

        self::assertTrue($this->element($xpath, '//*[@id="wizard-create-token-row"]')->hasAttribute('hidden'));
        self::assertFalse($this->element($xpath, '//*[@id="wizard-token-row"]')->hasAttribute('hidden'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="wizard-token-row"]//*[@id="wizard-create-token-toggle"]'));
        self::assertFalse($this->element($xpath, '//*[@id="wizard-use-existing-token"]')->hasAttribute('hidden'));
    }

    /**
     * The system tasks follow the rest after a divider, each part by label, and the list is
     * searchable because it is long.
     */
    public function testTheTaskListPutsTheSystemTasksLastBehindADivider(): void
    {
        $xpath = $this->xpath($this->render(['tasks' => [
            ['key' => 'a1', 'handle' => 'add-release-group-tags', 'label' => 'Add Release Group Tags', 'system' => false],
            ['key' => 'c1', 'handle' => 'convert-embedded-vtt-to-srt', 'label' => 'Convert VTT Subtitles to SRT Tracks', 'system' => false],
            ['key' => 'l1', 'handle' => 'library-scan', 'label' => 'Library Scan', 'system' => true],
            ['key' => 's1', 'handle' => 'scan-and-update', 'label' => 'Scan & Update', 'system' => true],
        ]]));

        $options = $this->options($xpath, 'wizard-task');
        self::assertSame(['Add Release Group Tags', 'Convert VTT Subtitles to SRT Tracks', 'Library Scan', 'Scan & Update'], array_column($options, 'label'));
        self::assertSame([false, true, false, false], array_map(static fn(array $option): bool => ($option['separator'] ?? false) === true, $options));
        self::assertTrue($this->combo($xpath, 'wizard-task')['searchable'] ?? false);
        self::assertSame('Search tasks', $this->combo($xpath, 'wizard-task')['searchPlaceholder'] ?? null);
    }

    /**
     * The delete event repairs the media manager's own records, so it is offered apart from the
     * events the task needs, in a note hidden until a source names one.
     */
    public function testTheMissingFileEventIsANoteApartFromTheSetupSteps(): void
    {
        $xpath = $this->xpath($this->render());

        $note = $this->element($xpath, '//*[@id="wizard-missing-file-note"]');
        self::assertTrue($note->hasAttribute('hidden'));
        self::assertStringContainsString('Optional, and separate from the task', $note->textContent);
        self::assertSame(0, $this->countNodes($xpath, '//ol[contains(@class, "webhook-steps")]//*[@id="wizard-missing-file-note"]'));
        $events = array_column($this->sources($xpath), 'missingFileEvent', 'value');
        self::assertSame('On Episode File Delete', $events['sonarr'] ?? null);
        self::assertSame('On Movie File Delete', $events['radarr'] ?? null);
        self::assertSame('', $events['lidarr'] ?? null);
    }

    /** Step 1 asks for the task first and the name last, because the name follows the task. */
    public function testStepOneAsksForTheTaskFirstAndTheNameLast(): void
    {
        $xpath = $this->xpath($this->render());

        $labels = array_map(
            static fn(DOMElement $label): string => $label->getAttribute('for'),
            $this->elements($xpath, '//div[contains(concat(" ", normalize-space(@class), " "), " wizard-step ")][@data-step="1"]//label[contains(@class, "modal-form-label")]'),
        );
        self::assertSame(
            ['wizard-task-input', 'wizard-preset-input', 'wizard-command-format-input', 'wizard-path-variable', 'wizard-name'],
            $labels,
        );
    }

    public function testTheResultStepCarriesAHiddenTokenErrorLine(): void
    {
        $error = $this->element($this->xpath($this->render()), '//*[@id="wizard-token-error"]');

        self::assertTrue($error->hasAttribute('hidden'));
        self::assertStringContainsString('could not be read', $error->textContent);
    }

    /**
     * A token's path mappings can be set only while it is minted, so both shapes of the
     * create panel carry the editor.
     *
     * @param list<ApiToken> $tokens
     */
    #[DataProvider('wizardTokenListProvider')]
    public function testTheWizardCreatePanelOffersPathMappings(array $tokens): void
    {
        $xpath = $this->xpath($this->render(['tokens' => $tokens]));

        self::assertSame(1, $this->countNodes($xpath, '//*[@id="wizard-create-token-row"]//*[@id="wizard-path-mappings"]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="wizard-create-token-row"]//*[@id="wizard-add-mapping"]'));
    }

    /** @return array<string, array{list<ApiToken>}> */
    public static function wizardTokenListProvider(): array
    {
        return [
            'no tokens yet'   => [[]],
            'a token to pick' => [[new ApiToken(3, 'Sonarr', 'tbr_abcdef0123456789', ['triggers:fire'], null, null, '', '')]],
        ];
    }

    public function testTheWizardOffersOnlyServedManagersWithTheirCatalogLabelsAndIcons(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('melody', ConnectionRole::MediaManager, 'Melody Music', 1234, 'lidarr', ScanRequests::Off, MediaKind::Music),
            new ConnectionTypeDescriptor('silent', ConnectionRole::MediaManager, 'Silent Music', 1235, null, ScanRequests::Off, MediaKind::Music),
        ];
        FakeConnectionModule::$services = [FakeMediaManagerWebhookReader::class];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $xpath = $this->xpath($this->render(['webhookReaders' => WebhookReadersFactory::create()]));
            $options = $this->sources($xpath);
            self::assertSame(['melody', 'bazarr', 'custom-webhook', 'custom-command'], array_column($options, 'value'));
            self::assertSame([
                'value' => 'melody', 'label' => 'Melody Music', 'servarrWebhook' => true,
                'eventNames' => ['On Music Ready'], 'renameEvent' => '', 'missingFileEvent' => '',
            ], $options[0]);
            self::assertSame('lidarr', $this->element($xpath, '//button[@data-service="melody"]//span[@data-logo]')->getAttribute('data-logo'));
        } finally {
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    /**
     * @param list<string> $presetNames
     * @return array{trigger: Trigger, sourceLabel: string, taskLabel: string, presetNames: list<string>, removesTracks: bool, offReason: string, tokenProblem: string, optionProblem: string, latest: ?TriggerReceipt}
     */
    private function row(Trigger $trigger, array $presetNames = [], string $tokenProblem = '', ?TriggerReceipt $latest = null, bool $removesTracks = false): array
    {
        return [
            'trigger'      => $trigger,
            'sourceLabel'  => ucfirst($trigger->source),
            'taskLabel'    => 'Clean Subtitle Files',
            'presetNames'  => $presetNames,
            'removesTracks' => $removesTracks,
            'offReason'    => '',
            'tokenProblem' => $tokenProblem,
            'optionProblem' => '',
            'latest'       => $latest,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return $this->renderer->render('pages/settings/triggers.php', array_merge([
            'rows'           => [],
            'error'          => '',
            'tokens'         => [],
            'webhookReaders' => WebhookReadersFactory::create(),
            'tasks'          => [
                ['key' => TaskKeys::of(AddReleaseGroupTags::class), 'handle' => 'add-release-group-tags', 'label' => 'Add Release Group Tags'],
                ['key' => TaskKeys::of(CleanSubtitleFiles::class), 'handle' => 'clean-subtitle-files', 'label' => 'Clean Subtitle Files'],
            ],
            'presets'        => [],
            'hooksBasePath'  => '/hooks',
        ], $overrides));
    }

    /** @return array<string, mixed> */
    private function combo(DOMXPath $xpath, string $id): array
    {
        $config = json_decode($this->element($xpath, '//*[@id="' . $id . '"]')->getAttribute('data-combo'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);

        /** @var array<string, mixed> $config */
        return $config;
    }

    /** @return list<array<string, mixed>> the sources the hidden source input carries */
    private function sources(DOMXPath $xpath): array
    {
        $sources = json_decode($this->element($xpath, '//*[@id="wizard-source"]')->getAttribute('data-sources'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($sources);

        /** @var list<array<string, mixed>> $sources */
        return $sources;
    }

    /** @return list<array<string, mixed>> */
    private function options(DOMXPath $xpath, string $id): array
    {
        $options = $this->combo($xpath, $id)['options'] ?? [];
        self::assertIsArray($options);

        /** @var list<array<string, mixed>> $options */
        return $options;
    }

    private function text(DOMElement $element): string
    {
        return preg_replace('/\s+/', ' ', $element->textContent) ?? '';
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }

    /** @return list<DOMElement> */
    private function elements(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $elements = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $elements[] = $node;
        }

        return $elements;
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $elements = $this->elements($xpath, $expression);
        self::assertNotSame([], $elements, $expression . ' matched nothing.');

        return $elements[0];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    public function testAnUnlaunchableTriggerShowsAnEscapedReasonWithAWarningDot(): void
    {
        $row = $this->row(new Trigger(1, 'Imports', 'sonarr', 'abc12345', 3, true, [], '', ''));
        $row['optionProblem'] = 'Cannot run. Select <platform> & group.';
        $html = $this->render(['rows' => [$row]]);
        $xpath = $this->xpath($html);
        self::assertStringContainsString('Cannot run. Select &lt;platform&gt; &amp; group.', $html);
        self::assertSame('Cannot run. Select <platform> & group.', $this->element($xpath, '//tr//span[@role="note"][./*[@class="triggers-problem"]]')->getAttribute('data-tooltip'));
        self::assertSame(1, $this->countNodes($xpath, '//tr//span[contains(@class, "state-dot--warning")]'));
        self::assertSame(1, $this->countNodes($xpath, '//tr[@data-trigger-id="1"]//input[@role="switch"]'));
    }

}
