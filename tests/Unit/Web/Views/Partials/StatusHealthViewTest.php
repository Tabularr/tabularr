<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Health\HealthAction;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\HealthDismissReview;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Guards the Health island of Settings → Status: the whole section swaps, its header
 * counts the items, the all-clear state is one green line, a warning and an error are
 * rows with the severity's gutter, and only a dismissable issue carries the dismiss
 * button.
 */
final class StatusHealthViewTest extends TestCase
{
    public function testTheIslandIsTheWholeSectionWithItsHeader(): void
    {
        $xpath = $this->xpath($this->render([]));

        self::assertSame(1, $this->queryCount($xpath, '/html/body/section[@id="health"][contains(@class, "settings-section")]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="health"]/header[contains(@class, "settings-section-head")]//h2[normalize-space()="Health"]'));
    }

    public function testTheHeaderCountsTheItemsThatNeedAttention(): void
    {
        $description = '//section[@id="health"]/header//p';

        self::assertStringStartsWith('Nothing needs attention.', $this->text($this->xpath($this->render([])), $description));
        self::assertStringStartsWith('1 item needs attention.', $this->text($this->xpath($this->render([$this->warning()])), $description));
        self::assertStringStartsWith('2 items need attention.', $this->text($this->xpath($this->render([$this->warning(), $this->error()])), $description));
    }

    /** A reminder is listed in a calm row of its own tone, and the header counts it apart from what needs attention. */
    public function testAReminderIsACalmRowThatTheHeaderCountsApart(): void
    {
        $reminder = new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', 'Set a password.', dismissable: true);
        $description = '//section[@id="health"]/header//p';

        $alone = $this->xpath($this->render([$reminder]));
        $row = '//li[contains(@class, "status-health-row--reminder")][@data-health-key="security.authentication_off"]';
        self::assertSame(1, $this->queryCount($alone, $row . '/span[contains(@class, "status-health-icon")][@data-tooltip="Reminder"]/i[contains(@class, "fa-circle-info")]'));
        self::assertSame(0, $this->queryCount($alone, '//li[contains(@class, "status-health-row--warning")]'));
        self::assertSame(1, $this->queryCount($alone, $row . '//button[contains(@class, "status-health-dismiss")][@aria-label="Dismiss this reminder"]'));
        self::assertSame('Nothing needs attention. 1 reminder is listed below.', trim($this->text($alone, $description)));
        self::assertStringStartsWith('1 item needs attention, and 1 reminder is listed below.', $this->text($this->xpath($this->render([$this->warning(), $reminder])), $description));
    }

    /** A name the message marks is drawn as a name, and the rest of the message is escaped. */
    public function testANameTheMessageMarksIsDrawnAsAName(): void
    {
        $reminder = new HealthIssue('security.authentication_off', HealthSeverity::Reminder, 'No password is set', NameMark::fromStars('Set a <b>password</b> on the *Security* page.'), dismissable: true);

        self::assertStringContainsString(
            '<span class="status-health-message">Set a &lt;b&gt;password&lt;/b&gt; on the <span class="option-name">Security</span> page.</span>',
            $this->render([$reminder]),
        );
    }

    /**
     * An issue's help, such as what fails until the connections answer, opens from a help icon
     * after the message, so the message holds only the fault, and a row without help has no icon.
     */
    public function testAnIssuesHelpOpensFromAnIconAfterItsMessage(): void
    {
        $issue = new HealthIssue('connections.unavailable', HealthSeverity::Warning, 'Lidarr is unavailable', 'Lidarr has been unavailable since 2026-12-19 14:55:00.', helpTitle: 'What Fails Until It Is Available', help: ['Syncs fail.', 'This item clears.']);

        $html = $this->render([$issue]);

        self::assertStringContainsString(
            '<span class="status-health-message">Lidarr has been unavailable since 2026-12-19 14:55:00. <button type="button" class="help-icon" data-help data-help-title="What Fails Until It Is Available"',
            $html,
        );
        self::assertStringContainsString('<span class="help-popover-line">Syncs fail.</span><span class="help-popover-line">This item clears.</span>', $html);
        self::assertStringNotContainsString('help-icon', $this->render([$this->warning()]));
    }

    /**
     * Each row pairs with its own issue when a live update patches the section, so an issue that
     * comes or goes above it leaves the row, an open help, and the focus in it in place.
     */
    public function testEachRowHasTheKeyALiveUpdatePairsItBy(): void
    {
        $rows = $this->xpath($this->render([$this->error(), $this->warning()]))->query('//li[contains(@class, "status-health-row")]/@data-morph-key');
        self::assertNotFalse($rows);

        self::assertSame(
            [$this->error()->key, $this->warning()->key],
            array_map(static fn(\DOMNode|\DOMNameSpaceNode $key): ?string => $key->nodeValue, iterator_to_array($rows, false)),
        );
    }

    public function testHealthyStateRendersAsOneGreenLine(): void
    {
        $xpath = $this->xpath($this->render([]));

        self::assertSame(1, $this->queryCount($xpath, '//p[contains(@class, "status-health-ok")]/span[normalize-space()="No problems detected."]'));
        self::assertSame(1, $this->queryCount($xpath, '//p[contains(@class, "status-health-ok")]/i[contains(@class, "fa-circle-check")]'));
        self::assertSame(0, $this->queryCount($xpath, '//ul[contains(@class, "status-health-list")]'));
    }

    /**
     * Claims audit 2026-12-12, finding 6: a check that could not read what it looks at is a muted
     * row, counted apart from the items that need attention, so the card never says No problems
     * detected while a check did not answer.
     */
    public function testACheckThatCouldNotRunIsAMutedRowAndNoGreenLine(): void
    {
        $notChecked = HealthIssue::notChecked('connections.unavailable', 'Could not check the connections', 'the record of which connections stopped answering', 'a connection stopped answering');
        $description = '//section[@id="health"]/header//p';

        $alone = $this->xpath($this->render([$notChecked]));
        $row = '//li[contains(@class, "status-health-row--not-checked")][@data-health-key="connections.unavailable.not_checked"]';
        self::assertSame(1, $this->queryCount($alone, $row . '/span[contains(@class, "status-health-icon")][@data-tooltip="Not checked"]/i[contains(@class, "fa-circle-question")]'));
        self::assertSame(1, $this->queryCount($alone, $row . '//a[contains(@class, "status-health-action")][@href="/settings/events"]'));
        self::assertSame(0, $this->queryCount($alone, $row . '//button[contains(@class, "status-health-dismiss")]'));
        self::assertSame(0, $this->queryCount($alone, '//p[contains(@class, "status-health-ok")]'));
        self::assertStringContainsString('Tabularr could not read the record of which connections stopped answering, so it does not know whether a connection stopped answering.', $this->text($alone, $row));
        self::assertSame('1 thing could not be checked.', trim($this->text($alone, $description)));
        self::assertStringStartsWith('1 item needs attention. 1 thing could not be checked.', $this->text($this->xpath($this->render([$this->warning(), $notChecked])), $description));
    }

    /**
     * Claims audit 2026-12-12, finding 6: a dismissed item is still there, so an empty list says how
     * many it hides rather than that no problem was detected, and the header counts them too.
     */
    public function testDismissedItemsAreNoAllClear(): void
    {
        $description = '//section[@id="health"]/header//p';

        $hidden = $this->xpath($this->render([], ['healthDismissed' => 2]));
        self::assertSame(0, $this->queryCount($hidden, '//p[contains(@class, "status-health-ok")]/span[normalize-space()="No problems detected."]'));
        self::assertSame(0, $this->queryCount($hidden, '//p[contains(@class, "status-health-ok")]/i[contains(@class, "fa-circle-check")]'));
        self::assertSame('No problems are listed.', $this->text($hidden, '//p[contains(@class, "status-health-ok--dismissed")]/span'));
        self::assertStringStartsWith('Nothing needs attention. 2 items you dismissed are hidden.', $this->text($hidden, $description));

        $beside = $this->xpath($this->render([$this->warning()], ['healthDismissed' => 1]));
        self::assertStringStartsWith('1 item needs attention. 1 item you dismissed is hidden.', $this->text($beside, $description));
    }

    public function testWarningIssuesRenderAsWarningRows(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue(
                'tool.mediainfo',
                HealthSeverity::Warning,
                'MediaInfo was not found',
                'Tasks that inspect media will fail until it is installed.',
                '/settings/tools',
                'Install MediaInfo',
            ),
        ]));

        $row = '//li[contains(@class, "status-health-row--warning")][@data-health-key="tool.mediainfo"]';
        self::assertSame(1, $this->queryCount($xpath, $row));
        self::assertSame(1, $this->queryCount($xpath, $row . '/span[contains(@class, "status-health-icon")]/i[contains(@class, "fa-triangle-exclamation")]'));
        self::assertSame(1, $this->queryCount($xpath, $row . '//strong[contains(@class, "status-health-title")][normalize-space()="MediaInfo was not found"]'));
        self::assertSame('/settings/tools', $xpath->evaluate('string(' . $row . '/a[contains(@class, "status-health-action")]/@href)'));
        self::assertStringStartsWith('Install MediaInfo', $this->text($xpath, $row . '/a[contains(@class, "status-health-action")]'));
    }

    public function testErrorIssuesRenderAsErrorRowsWithoutADismissButton(): void
    {
        $xpath = $this->xpath($this->render([$this->error()]));

        self::assertSame(1, $this->queryCount($xpath, '//li[contains(@class, "status-health-row--error")]'));
        self::assertSame(1, $this->queryCount($xpath, '//li[contains(@class, "status-health-row--error")]/span[contains(@class, "status-health-icon")]/i[contains(@class, "fa-circle-exclamation")]'));
        self::assertSame(0, $this->queryCount($xpath, '//li[contains(@class, "status-health-row--warning")]'));
        self::assertSame(0, $this->queryCount($xpath, '//button[contains(@class, "status-health-dismiss")]'));
    }

    public function testDismissButtonIsPresentOnlyOnDismissableIssues(): void
    {
        $xpath = $this->xpath($this->render([
            $this->warning(),
            new HealthIssue(
                'tool.ffmpeg',
                HealthSeverity::Warning,
                'FFmpeg was not found',
                'Conversions will fail.',
            ),
        ]));

        $dismiss = '//li[@data-health-key="task.failures"]//button[contains(@class, "status-health-dismiss")]';
        self::assertSame(1, $this->queryCount($xpath, $dismiss));
        self::assertSame(0, $this->queryCount($xpath, '//li[@data-health-key="tool.ffmpeg"]//button[contains(@class, "status-health-dismiss")]'));
        self::assertSame('Dismiss this alert', $xpath->evaluate('string(' . $dismiss . '/@aria-label)'));
        self::assertSame('/settings/status/dismiss-health', $xpath->evaluate('string(' . $dismiss . '/@hx-post)'));
        self::assertSame('#health', $xpath->evaluate('string(' . $dismiss . '/@hx-target)'));
        self::assertSame('outerHTML', $xpath->evaluate('string(' . $dismiss . '/@hx-swap)'));
    }

    /** With Ask stored the task item's button opens a three-button dialog that posts the rendered fingerprint. */
    public function testATaskItemWithRunsToChooseForOpensTheDismissDialog(): void
    {
        $xpath = $this->xpath($this->render([$this->warning()], ['alertRunCounts' => ['task.failures' => 4]]));

        $button = '//li[@data-health-key="task.failures"]//button[contains(@class, "status-health-dismiss")]';
        self::assertSame('status.open-health-dismiss', $xpath->evaluate('string(' . $button . '/@data-action)'));
        self::assertSame('health-dismiss-task-failures', $xpath->evaluate('string(' . $button . '/@data-dialog-id)'));
        self::assertSame('', $xpath->evaluate('string(' . $button . '/@hx-post)'));

        $dialog = '//section[@id="health"]//div[@id="health-dismiss-task-failures"][contains(@class, "modal-backdrop")][@hidden]';
        self::assertSame('Dismiss Task Alert', $this->text($xpath, $dialog . '//h2[contains(@class, "modal-title")]'));
        self::assertSame(
            'The 4 runs this alert counts can also be marked reviewed, which hides them from the error filters on the Task Dashboard page.',
            $this->text($xpath, $dialog . '//div[contains(@class, "modal-body")]/p[1]'),
        );
        self::assertSame(
            '/tasks?status=errors',
            $xpath->evaluate('string(' . $dialog . '//div[contains(@class, "modal-body")]/p[1]//a[contains(@class, "reference-link")]/@href)'),
        );
        $form = $dialog . '//form[@hx-post="/settings/status/dismiss-health"][@hx-target="#health"][@hx-swap="outerHTML"]';
        self::assertSame(1, $this->queryCount($xpath, $form . '[@data-hx-before-request="status.health-dismiss-sent"]'));
        self::assertSame('task.failures', $xpath->evaluate('string(' . $form . '//input[@name="key"]/@value)'));
        self::assertSame('101', $xpath->evaluate('string(' . $form . '//input[@name="fingerprint"]/@value)'));
        self::assertSame('Remember This Choice', $this->text($xpath, $form . '//label[input[@name="remember"][@value="1"]]'));
        self::assertSame(
            '/settings/tasks?setting=tasks.health_dismiss_review#health-alerts',
            $xpath->evaluate('string(' . $form . '//p[contains(@class, "field-help")]//a/@href)'),
        );

        $buttons = $xpath->query($form . '//div[contains(@class, "modal-footer")]/button');
        self::assertNotFalse($buttons);
        $rows = [];
        foreach ($buttons as $node) {
            self::assertInstanceOf(\DOMElement::class, $node);
            $rows[] = [trim($node->textContent), $node->getAttribute('class'), $node->getAttribute('value')];
        }
        self::assertSame([
            ['Cancel', 'btn btn--ghost', ''],
            ['Dismiss Only', 'btn btn--secondary', 'keep'],
            ['Mark Reviewed', 'btn btn--primary', 'review'],
        ], $rows);
    }

    /** An action on another site opens in a new tab, which its tooltip and icon say, and one in Tabularr does not. */
    public function testAnActionOnAnotherSiteOpensInANewTab(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('updates.available', HealthSeverity::Reminder, 'Tabularr 0.2.0 is available', 'Read about it.', 'https://www.tabularr.com/changelog', 'Read the Changelog on tabularr.com', dismissable: true, fingerprint: '0.2.0'),
            new HealthIssue('tool.mediainfo', HealthSeverity::Warning, 'MediaInfo was not found', 'Install it.', '/settings/tools', 'Install MediaInfo'),
        ]));

        $external = '//li[@data-health-key="updates.available"]//a[contains(@class, "status-health-action")]';
        self::assertSame('https://www.tabularr.com/changelog', $xpath->evaluate('string(' . $external . '/@href)'));
        self::assertSame(['_blank', 'noopener noreferrer', 'Opens tabularr.com in a new tab'], [
            $xpath->evaluate('string(' . $external . '/@target)'),
            $xpath->evaluate('string(' . $external . '/@rel)'),
            $xpath->evaluate('string(' . $external . '/@data-tooltip)'),
        ]);
        self::assertSame(1, $this->queryCount($xpath, $external . '/i[contains(@class, "fa-up-right-from-square")]'));
        self::assertSame('Read the Changelog on tabularr.com', $this->text($xpath, $external));

        $internal = '//li[@data-health-key="tool.mediainfo"]//a[contains(@class, "status-health-action")]';
        self::assertSame(['', ''], [$xpath->evaluate('string(' . $internal . '/@target)'), $xpath->evaluate('string(' . $internal . '/@data-tooltip)')]);
        self::assertSame(1, $this->queryCount($xpath, $internal . '/i[contains(@class, "fa-arrow-right")]'));
    }

    /** A remembered choice dismisses at once, so the button posts and no dialog renders. */
    public function testATaskItemWithARememberedChoicePostsWithItsFingerprint(): void
    {
        $xpath = $this->xpath($this->render([$this->warning()]));

        $button = '//li[@data-health-key="task.failures"]//button[contains(@class, "status-health-dismiss")]';
        self::assertSame('/settings/status/dismiss-health', $xpath->evaluate('string(' . $button . '/@hx-post)'));
        self::assertSame('{"key":"task.failures","fingerprint":"101"}', $xpath->evaluate('string(' . $button . '/@hx-vals)'));
        self::assertSame(0, $this->queryCount($xpath, '//div[contains(@class, "modal-backdrop")]'));
    }

    /**
     * @return iterable<string, array{array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}, string, bool}>
     */
    public static function dismissOutcomes(): iterable
    {
        yield 'reviewed by a remembered choice' => [['choice' => HealthDismissReview::Review, 'count' => 4, 'remembered' => true, 'failed' => false], '4 runs marked reviewed.', true];
        yield 'reviewed from the dialog' => [['choice' => HealthDismissReview::Review, 'count' => 1, 'remembered' => false, 'failed' => false], '1 run marked reviewed.', false];
        yield 'nothing left to review' => [['choice' => HealthDismissReview::Review, 'count' => 0, 'remembered' => true, 'failed' => false], 'Alert dismissed, and its runs were already reviewed.', true];
        yield 'kept' => [['choice' => HealthDismissReview::Keep, 'count' => 3, 'remembered' => true, 'failed' => false], 'Alert dismissed, and its 3 runs stay unreviewed.', true];
        yield 'kept one' => [['choice' => HealthDismissReview::Keep, 'count' => 1, 'remembered' => false, 'failed' => false], 'Alert dismissed, and its run stays unreviewed.', false];
        yield 'review failed' => [['choice' => HealthDismissReview::Review, 'count' => 0, 'remembered' => true, 'failed' => true], 'The runs could not be marked reviewed, so the alert stays.', false];
    }

    /**
     * @param array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool} $outcome
     */
    #[DataProvider('dismissOutcomes')]
    public function testADismissalLeavesOneLineSayingWhatHappenedToTheRuns(array $outcome, string $line, bool $hint): void
    {
        $xpath = $this->xpath($this->render([], ['dismissOutcome' => $outcome]));

        $result = '//section[@id="health"]//p[contains(@class, "status-health-result")][@role="status"]';
        self::assertSame($line, $this->text($xpath, $result . '//span[contains(@class, "inline-status__text")]'));
        self::assertSame($hint ? 1 : 0, $this->queryCount($xpath, $result . '//span[contains(@class, "status-health-result-hint")]//a[@href="/settings/tasks?setting=tasks.health_dismiss_review#health-alerts"]'));
    }

    public function testNoDismissalMeansNoResultLine(): void
    {
        self::assertSame(0, $this->queryCount($this->xpath($this->render([$this->warning()])), '//p[contains(@class, "status-health-result")]'));
    }

    public function testDismissButtonRendersOnAnErrorRowWhenTheIssueIsDismissable(): void
    {
        $xpath = $this->xpath($this->render([
            new HealthIssue('future.error', HealthSeverity::Error, 'Something broke', 'Details.', '', '', true, '1'),
        ]));

        self::assertSame(
            1,
            $this->queryCount($xpath, '//li[contains(@class, "status-health-row--error")]//button[contains(@class, "status-health-dismiss")]'),
        );
    }

    /**
     * A button's request disables it and marks its row as at work, which shows the working label in
     * the button and the working note in the row until the answer swaps the section, so nobody clicks
     * it again or leaves while the apps are asked.
     */
    public function testAnActionButtonShowsThatItWorksWhileItsRequestRuns(): void
    {
        $xpath = $this->xpath($this->render([$this->withButton(running: false)], ['csrfToken' => 'tok']));

        $button = '//li[@data-health-key="setup.webhooks_old_port"]//button[@hx-post="/settings/status/update-setup-webhooks"]';
        self::assertSame(1, $this->queryCount($xpath, $button . '[@hx-disabled-elt="this"][@hx-indicator="closest .status-health-row"][not(@disabled)]'));
        // htmx wraps a value that does not start with a brace in braces, so `[]` fails to parse at every click.
        self::assertSame(1, $this->queryCount($xpath, $button . '[@hx-vals="{}"]'), 'an action with no fields posts an empty object');
        self::assertSame('Update Webhooks', $this->text($xpath, $button . '/span[contains(@class, "status-health-button-label")]'));
        self::assertSame('Updating Webhooks…', $this->text($xpath, $button . '/span[contains(@class, "status-health-button-working")]'));
        self::assertSame(1, $this->queryCount($xpath, $button . '/span[contains(@class, "status-health-button-working")]//*[contains(@class, "spinner")]'));
        self::assertSame(
            'Tabularr is asking Sonarr to move its webhook now.',
            $this->text($xpath, '//li[@data-health-key="setup.webhooks_old_port"][not(contains(@class, "is-working"))]//span[contains(@class, "status-health-working")][@role="status"]'),
        );
    }

    /** A move another click started, which the page drawn after a reload finds at work, keeps the button disabled. */
    public function testAnActionAtWorkWhenThePageIsDrawnKeepsItsButtonDisabled(): void
    {
        $xpath = $this->xpath($this->render([$this->withButton(running: true)], ['csrfToken' => 'tok']));

        $row = '//li[@data-health-key="setup.webhooks_old_port"][contains(@class, "is-working")]';
        self::assertSame(1, $this->queryCount($xpath, $row . '//button[@disabled][@aria-busy="true"][@hx-post="/settings/status/update-setup-webhooks"]'));
        self::assertSame('Tabularr is asking Sonarr to move its webhook now.', $this->text($xpath, $row . '//span[contains(@class, "status-health-working")]'));
    }

    public function testTheStartupLogRendersUnderTheRowsWithItsClearAction(): void
    {
        $xpath = $this->xpath($this->render([], [
            'bootErrorPath' => 'C:/data/boot-errors.log',
            'bootErrorTail' => ['first line', 'second line'],
            'csrfToken'     => 'tok',
        ]));

        $boot = '//section[@id="health"]//div[contains(@class, "status-health-boot")]';
        self::assertSame(1, $this->queryCount($xpath, $boot . '/h3[normalize-space()="Startup Errors"]'));
        self::assertSame("first line\nsecond line\n", $xpath->evaluate('string(' . $boot . '/pre)'));
        self::assertSame(1, $this->queryCount($xpath, $boot . '/button[@hx-post="/settings/status/clear-boot-errors"][@hx-target="#health"][@hx-swap="outerHTML"]'));
    }

    private function warning(): HealthIssue
    {
        return new HealthIssue(
            'task.failures',
            HealthSeverity::Warning,
            'A task failed',
            'Subtitle Cleaner: ffmpeg missing',
            FailedTaskHealthCheck::DASHBOARD_PATH,
            'Show Errors',
            true,
            '101',
        );
    }

    private function withButton(bool $running): HealthIssue
    {
        return new HealthIssue(
            'setup.webhooks_old_port',
            HealthSeverity::Warning,
            'Webhooks may still call the old port',
            'The webhooks may still call port 7676.',
            dismissable: true,
            fingerprint: '2026-12-01T12:00:00+00:00',
            button: new HealthAction(
                '/settings/status/update-setup-webhooks',
                'Update Webhooks',
                [],
                'Move the webhooks Setup added to port 7677?',
                'Tabularr asks Sonarr for the webhook.',
                'Not Now',
                workingLabel: 'Updating Webhooks…',
                workingNote: 'Tabularr is asking Sonarr to move its webhook now.',
                running: $running,
            ),
        );
    }

    private function error(): HealthIssue
    {
        return new HealthIssue('boot.errors', HealthSeverity::Error, 'Boot failed', 'The app could not write its log directory.');
    }

    /**
     * @param list<HealthIssue> $issues
     * @param array<string, mixed> $extra
     */
    private function render(array $issues, array $extra = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))
            ->render('partials/settings/status/health.php', $extra + ['healthIssues' => $issues]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate('string(' . $expression . ')');
        self::assertIsString($value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}
