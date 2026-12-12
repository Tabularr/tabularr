<?php
declare(strict_types=1);

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Health\BulkDeletionGuardHealthCheck;
use App\Tasks\Execution\HealthDismissReview;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\HeldLibrariesAnswers;

/**
 * The Health section of Settings → Status, the island `#health`, which `data-live-morph` patches
 * in place, together with the top bar's health badge its refresh carries out of band.
 *
 * Every startup fault the app knows about, as a row with a colored gutter, its severity
 * icon, a title and a sentence, the action it offers and a dismiss button when it can
 * be dismissed. An action's button is disabled while its request runs, and htmx marks the row
 * meanwhile, which shows the button's working label and the row's working note, as the row's
 * is-working does on a page drawn while another request's action still runs. A check that could
 * not read what it looks at is a muted row, counted apart from the items that need attention.
 * The card is one green line only when every check answered, found nothing, and no item is
 * hidden by a dismissal, and otherwise an empty list says how many dismissed items it hides,
 * because a dismissed item is still there. The whole section
 * swaps, header included, because the header's sentence counts the items and a dismiss
 * changes the count. The controller renders it for the page and again for the two
 * actions, so a Clear or a Dismiss swaps the same markup back in without a reload.
 *
 * Variables injected by SettingsStatusController:
 * @param list<HealthIssue> $healthIssues Current issues, worst first, without the dismissed ones.
 * @param int $healthDismissed How many current issues a person dismissed, which the list leaves out.
 * @param string $bootErrorPath Path of the last-resort boot log.
 * @param list<string> $bootErrorTail Its trailing lines ([] = none recorded).
 * @param int $bootErrorAt Unix mtime of the last write (0 = never).
 * @param string $csrfToken For the two actions.
 * @param array<string, int> $alertRunCounts The run count of each task failure item whose
 *        dismiss button opens the dialog that offers to mark those runs reviewed.
 * @param array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}|null $dismissOutcome
 *        What the dismissal that rendered this section did to the runs of a task failure item.
 * @param HeldLibrariesPanel|null $heldPanel What the row of a held removal of libraries answers.
 * @param string $actionNote What another action that rendered this section did ('' = none).
 * @param bool $actionFailed Whether that action did nothing.
 *
 * @internal \App\Core\Utils\DateFormatter|null $dateFormatter is a template global.
 */


/** @var list<HealthIssue> $issues */
$issues = array_values(array_filter(
        is_array($healthIssues ?? null) ? $healthIssues : [],
        static fn(mixed $i): bool => $i instanceof HealthIssue,
));
$dismissedCount = max(0, Cast::toInt($healthDismissed ?? 0));
$bootErrorPath = Cast::toString($bootErrorPath ?? '');
// $showHostPath, because the boot log lives on the machine running the app.
require __DIR__ . '/../../_path-display.php';
/** @var callable(string): string $showHostPath */
/** @var list<string> $bootErrorTail */
$bootErrorTail = array_values(array_map(
        static fn(mixed $line): string => Cast::toString($line),
        is_array($bootErrorTail ?? null) ? $bootErrorTail : [],
));
$bootErrorAt = Cast::toInt($bootErrorAt ?? 0);
$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$heldPanel = ($heldPanel ?? null) instanceof HeldLibrariesPanel ? $heldPanel : null;
$csrfToken = Cast::toString($csrfToken ?? '');
$csrfHeaders = ViewEscape::jsonAttribute(['X-CSRF-Token' => $csrfToken]);
/** @var array<string, int> $alertRunCounts */
$alertRunCounts = array_filter(
        is_array($alertRunCounts ?? null) ? $alertRunCounts : [],
        static fn(mixed $count): bool => is_int($count) && $count > 0,
);
/** @var array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}|null $dismissOutcome */
$dismissOutcome = is_array($dismissOutcome ?? null) ? $dismissOutcome : null;
$dialogId = static fn(string $key): string => 'health-dismiss-' . preg_replace('/[^a-z0-9]+/i', '-', $key);

// The header's sentence counts the rows, which is why this island swaps its whole section. A
// reminder needs no attention, so it is counted apart from the items that do, and so is a check
// that could not read what it looks at, which says only that something could not be checked.
$reminderCount = count(array_filter($issues, static fn(HealthIssue $issue): bool => $issue->severity === HealthSeverity::Reminder));
$notCheckedCount = count(array_filter($issues, static fn(HealthIssue $issue): bool => $issue->severity === HealthSeverity::NotChecked));
$issueCount = count($issues) - $reminderCount - $notCheckedCount;
$healthDescription = match (true) {
    $issueCount === 0 && $notCheckedCount > 0 => ($notCheckedCount === 1 ? '1 thing could not be checked.' : CountFormatter::format($notCheckedCount) . ' things could not be checked.'),
    $issueCount === 0 => 'Nothing needs attention.',
    $issueCount === 1 => '1 item needs attention' . ($reminderCount === 0 ? '.' : ','),
    default => $issueCount . ' items need attention' . ($reminderCount === 0 ? '.' : ','),
} . match (true) {
    $reminderCount === 0 => '',
    $issueCount === 0 => ' ' . ($reminderCount === 1 ? '1 reminder is' : $reminderCount . ' reminders are') . ' listed below.',
    default => ' and ' . ($reminderCount === 1 ? '1 reminder is' : $reminderCount . ' reminders are') . ' listed below.',
} . ($issueCount > 0 && $notCheckedCount > 0
    ? ' ' . ($notCheckedCount === 1 ? '1 thing could not be checked.' : CountFormatter::format($notCheckedCount) . ' things could not be checked.')
    : ''
) . ($dismissedCount === 0 ? '' : ' ' . ($dismissedCount === 1 ? '1 item you dismissed is hidden.' : CountFormatter::format($dismissedCount) . ' items you dismissed are hidden.'))
  . ' A dismissed item comes back if it happens again.';
require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */

/**
 * The dismiss button of a dismissable issue, an empty string for a sticky one. A task failure
 * item with no remembered choice opens its dialog instead of posting.
 */
$dismissButton = static function (HealthIssue $issue) use ($csrfHeaders, $alertRunCounts, $dialogId): string {
    if (!$issue->dismissable) {
        return '';
    }
    if (isset($alertRunCounts[$issue->key])) {
        return '<button type="button"'
                . ' class="btn btn--sm btn--ghost btn--icon status-health-dismiss"'
                . ' aria-label="Dismiss this alert"'
                . ' data-tooltip="Dismiss"'
                . ' aria-haspopup="dialog"'
                . ' data-action="status.open-health-dismiss"'
                . ' data-dialog-id="' . ViewEscape::escape($dialogId($issue->key)) . '">'
                . Icon::Close->html()
                . '</button>';
    }
    $vals = ViewEscape::jsonAttribute(['key' => $issue->key, 'fingerprint' => $issue->fingerprint]);

    return '<button type="button"'
            . ' class="btn btn--sm btn--ghost btn--icon status-health-dismiss"'
            . ' aria-label="' . ($issue->severity->isProblem() ? 'Dismiss this alert' : 'Dismiss this reminder') . '"'
            . ' data-tooltip="Dismiss"'
            . ' hx-post="/settings/status/dismiss-health"'
            . ' hx-vals="' . $vals . '"'
            . ' hx-target="#health"'
            . ' hx-swap="outerHTML"'
            . ' hx-headers="' . $csrfHeaders . '">'
            . Icon::Close->html()
            . '</button>';
};

// The line a task failure dismissal leaves, so a remembered choice is never silent.
$outcomeHtml = '';
if ($dismissOutcome !== null) {
    $count = $dismissOutcome['count'];
    $reviewed = $dismissOutcome['choice'] === HealthDismissReview::Review;
    $outcome = match (true) {
        $dismissOutcome['failed'] => ['The runs could not be marked reviewed, so the alert stays.', StatusTone::Error],
        $reviewed && $count > 0 => [CountFormatter::withNoun($count, 'run', 'runs') . ' marked reviewed.', StatusTone::Success],
        $reviewed => ['Alert dismissed, and its runs were already reviewed.', StatusTone::Success],
        $count === 1 => ['Alert dismissed, and its run stays unreviewed.', StatusTone::Neutral],
        $count > 1 => ['Alert dismissed, and its ' . CountFormatter::format($count) . ' runs stay unreviewed.', StatusTone::Neutral],
        default => ['Alert dismissed.', StatusTone::Neutral],
    };
    $outcomeHtml = InlineStatus::html($outcome[0], $outcome[1], small: true, tag: 'span');
    if ($dismissOutcome['remembered'] && !$dismissOutcome['failed']) {
        $outcomeHtml .= ' <span class="status-health-result-hint">'
                . AppLink::html(SettingsDestination::Tasks, setting: 'tasks.health_dismiss_review', section: 'health-alerts')
                . ' sets what ' . OptionName::html('Dismiss') . ' does.</span>';
    }
}
// What an action other than a dismissal did.
$actionNote = Cast::toString($actionNote ?? '');
if ($actionNote !== '') {
    $outcomeHtml = InlineStatus::html($actionNote, (bool) ($actionFailed ?? false) ? StatusTone::Error : StatusTone::Success, small: true, tag: 'span');
}
?>
<section class="settings-section" id="health" data-setting-key="status.health" data-live-morph hx-get="/partials/settings/status-health" hx-target="this" hx-disinherit="hx-target" hx-trigger="setup-webhooks-updated from:body, live-updates-opened from:body" hx-swap="outerHTML">
    <?= $sectionHead('health') ?>
    <div class="card card--flush">
        <?php if ($outcomeHtml !== ''): ?>
            <p class="status-health-result" role="status"><?= $outcomeHtml ?></p>
        <?php endif; ?>
        <?php if ($issues === [] && $dismissedCount === 0): ?>
            <p class="status-health-ok">
                <?= Icon::StatusSuccess->html(); ?>
                <span>No problems detected.</span>
            </p>
        <?php elseif ($issues === []): ?>
            <p class="status-health-ok status-health-ok--dismissed">
                <?= Icon::StatusInfo->html(); ?>
                <span><?= ViewEscape::escape($dismissedCount === 1
                        ? 'No problems are listed, because the 1 item you dismissed is hidden.'
                        : 'No problems are listed, because the ' . CountFormatter::format($dismissedCount) . ' items you dismissed are hidden.') ?></span>
            </p>
        <?php else: ?>
            <ul class="status-health-list">
                <?php foreach ($issues as $issue): ?>
                    <?php
                    $held = $issue->key === BulkDeletionGuardHealthCheck::KEY ? $heldPanel : null;
                    ?>
                    <li class="status-health-row <?= match ($issue->severity) { HealthSeverity::Reminder => 'status-health-row--reminder', HealthSeverity::NotChecked => 'status-health-row--not-checked', HealthSeverity::Warning => 'status-health-row--warning', HealthSeverity::Error => 'status-health-row--error' } ?><?= $issue->button?->running === true ? ' is-working' : '' ?>"
                        data-health-key="<?= ViewEscape::escape($issue->key) ?>">
                        <span class="status-health-icon" data-tooltip="<?= ViewEscape::escape($issue->severity->label()) ?>">
                            <?= match ($issue->severity) { HealthSeverity::Reminder => Icon::StatusInfo->html(), HealthSeverity::NotChecked => Icon::StatusNotChecked->html(), HealthSeverity::Warning => Icon::StatusWarning->html(), HealthSeverity::Error => Icon::StatusError->html() } ?>
                        </span>
                        <div class="status-health-text">
                            <strong class="status-health-title"><?= ViewEscape::name($issue->title) ?></strong>
                            <span class="status-health-message"><?= ViewEscape::escape($issue->message) ?></span>
                            <?php if ($held !== null): ?>
                                <span class="status-health-message"><?= ViewEscape::escape($held->removal !== null ? HeldLibrariesPanel::state($held->removal) : $held->problem) ?></span>
                            <?php endif; ?>
                            <?php if ($issue->button !== null && $issue->button->workingNote !== ''): ?>
                                <span class="status-health-message status-health-working" role="status"><?= ViewEscape::escape($issue->button->workingNote) ?></span>
                            <?php endif; ?>
                            <?php if ($issue->commands !== []): ?>
                                <pre class="status-health-commands"><code><?= ViewEscape::escape(implode("\n", $issue->commands)) ?></code></pre>
                            <?php endif; ?>
                        </div>
                        <?php if ($issue->hasAction() && $held === null): ?>
                            <?php
                            // An action on another site, such as a release's notes, opens in a new
                            // tab with the icon and the title that say so, because it leaves Tabularr.
                            $actionHost = $issue->externalHost();
                            ?>
                            <?php if ($actionHost !== ''): ?>
                                <a class="status-health-action" href="<?= ViewEscape::escape($issue->actionUrl) ?>"
                                   target="_blank" rel="noopener noreferrer"
                                   data-tooltip="<?= ViewEscape::escape('Opens ' . $actionHost . ' in a new tab') ?>">
                                    <?= ViewEscape::escape($issue->actionLabel) ?> <i
                                            class="<?= Icon::OpenOnSite->classes() ?>" aria-hidden="true"></i>
                                </a>
                            <?php else: ?>
                                <a class="status-health-action" href="<?= ViewEscape::escape($issue->actionUrl) ?>">
                                    <?= ViewEscape::escape($issue->actionLabel) ?> <i
                                            class="<?= Icon::Forward->classes() ?>" aria-hidden="true"></i>
                                </a>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($held?->removal !== null): ?>
                            <span class="status-health-action held-libraries-answers">
                                <?php
                                $heldRemoval = $held->removal;
                                $heldUrl = HeldLibrariesAnswers::STATUS_URL;
                                $heldTarget = '#health';
                                include __DIR__ . '/../../held-libraries-answers.php';
                                ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($issue->button !== null): ?>
                            <span class="status-health-action">
                                <button type="button"
                                        class="btn btn--sm status-health-button"
                                        hx-post="<?= ViewEscape::escape($issue->button->url) ?>"
                                        hx-vals="<?= ViewEscape::jsonAttribute((object) $issue->button->fields) ?>"
                                        hx-target="#health"
                                        hx-swap="outerHTML"
                                        hx-headers="<?= $csrfHeaders ?>"
                                        hx-disabled-elt="this"
                                        hx-indicator="closest .status-health-row"
                                        hx-confirm="<?= ViewEscape::escape($issue->button->confirm) ?>"
                                        data-confirm-title="<?= ViewEscape::escape($issue->button->label) ?>"
                                        data-confirm-variant="warning"
                                        data-confirm-ok="<?= ViewEscape::escape($issue->button->label) ?>"
                                        data-confirm-cancel="<?= ViewEscape::escape($issue->button->keepLabel) ?>"
                                        data-confirm-detail="<?= ViewEscape::escape($issue->button->detail) ?>"<?= $issue->button->running ? ' disabled aria-busy="true"' : '' ?>>
                                    <span class="status-health-button-label"><?= ViewEscape::escape($issue->button->label) ?></span>
                                    <span class="status-health-button-working"><?= Spinner::html() ?> <?= ViewEscape::escape($issue->button->workingLabel !== '' ? $issue->button->workingLabel : $issue->button->label) ?></span>
                                </button>
                            </span>
                        <?php endif; ?>
                        <?= $dismissButton($issue) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php foreach ($issues as $issue): ?>
                <?php
                if (!$issue->dismissable || !isset($alertRunCounts[$issue->key])) {
                    continue;
                }
                $runCount = $alertRunCounts[$issue->key];
                $id = $dialogId($issue->key);
                ?>
                <div class="modal-backdrop" id="<?= ViewEscape::escape($id) ?>" hidden>
                    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="<?= ViewEscape::escape($id) ?>-title">
                        <div class="modal-header">
                            <?= ModalChrome::title('Dismiss Task Alert', id: $id . '-title') ?>
                            <?= ModalChrome::help(HelpDialog::DismissTaskAlert, $helpTopics ?? null) ?>
                            <?= ModalChrome::close(attributes: ['data-action' => 'status.close-health-dismiss']) ?>
                        </div>
                        <form class="modal-form"
                              hx-post="/settings/status/dismiss-health"
                              hx-target="#health"
                              hx-swap="outerHTML"
                              hx-headers="<?= $csrfHeaders ?>"
                              data-hx-before-request="status.health-dismiss-sent">
                            <input type="hidden" name="key" value="<?= ViewEscape::escape($issue->key) ?>">
                            <input type="hidden" name="fingerprint" value="<?= ViewEscape::escape($issue->fingerprint) ?>">
                            <div class="modal-body">
                                <p><?= ViewEscape::escape($runCount === 1
                                        ? 'The run this alert counts can also be marked reviewed, which hides it from the error filters on the '
                                        : 'The ' . CountFormatter::format($runCount) . ' runs this alert counts can also be marked reviewed, which hides them from the error filters on the ') ?><?= AppLink::html(AppDestination::Tasks, query: ['status' => 'errors']) ?> page.</p>
                                <label class="field-check">
                                    <input type="checkbox" name="remember" value="1">
                                    Remember This Choice
                                </label>
                                <p class="field-help">It is stored as <?= OptionName::html('Dismiss Action') ?> on the <?= AppLink::html(SettingsDestination::Tasks, setting: 'tasks.health_dismiss_review', section: 'health-alerts') ?> page.</p>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn--ghost" data-action="status.close-health-dismiss">Cancel</button>
                                <button type="submit" class="btn btn--secondary" name="choice" value="keep">Dismiss Only</button>
                                <button type="submit" class="btn btn--primary" name="choice" value="review"><?= Icon::Reviewed->html() ?> Mark Reviewed</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($bootErrorTail !== []): ?>
            <?php
            // The startup log the Logs viewer structurally cannot show. It is written only
            // when the configured log directory could not be resolved, so the one situation
            // that produces it is the one where the operator has nowhere else to look.
            ?>
            <div class="status-health-boot">
                <h3 class="status-health-boot-heading">Startup Errors</h3>
                <p class="status-health-boot-note">
                    Recorded in
                    <code><?= ViewEscape::shownPath($showHostPath($bootErrorPath)) ?></code><?php if ($bootErrorAt > 0 && $dateFormatter !== null): ?>,
                        last written <?= $dateFormatter->eventHtml($bootErrorAt) ?><?php endif; ?>.
                    This file is outside the log folder, so it does not appear on the <?= AppLink::html(SettingsDestination::Logs, setting: 'logs.files', section: 'log-files') ?> page.
                </p>
                <pre class="status-health-boot-log"><?php foreach ($bootErrorTail as $line): ?><?= ViewEscape::escape($line) . "\n" ?><?php endforeach; ?></pre>
                <button type="button"
                        class="btn btn--sm"
                        hx-post="/settings/status/clear-boot-errors"
                        hx-target="#health"
                        hx-swap="outerHTML"
                        hx-headers="<?= $csrfHeaders ?>"
                        hx-confirm="This empties the startup error file, including earlier lines not shown here."
                        data-confirm-title="Clear Startup Errors"
                        data-confirm-variant="warning"
                        data-confirm-ok="Clear"
                        data-confirm-detail="Read the lines first, because Tabularr's logs do not hold them.">
                    <?= Icon::RemoveItem->html(); ?>
                    Clear Startup Errors
                </button>
            </div>
        <?php endif; ?>
    </div>
</section>
