<?php
declare(strict_types=1);

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * The topbar health badge. Always renders a node with id="topbar-health" so an
 * HTMX OOB swap from Settings → Status, for dismiss or clear boot errors, has
 * something to replace, because HTMX cannot OOB-swap a missing id.
 *
 * Takes the visible issues list as an injected variable and derives the count, the
 * worst severity and the tooltip itself. It does not read the $systemHealth
 * template global, because SettingsStatusController renders this same partial for
 * the OOB copy from its own injected service.
 *
 * @param list<HealthIssue> $healthIssues Visible issues, worst first ([] = healthy).
 * @param bool $oob When true, add hx-swap-oob so this fragment replaces the layout node.
 *
 * Either node fetches itself again on `health-may-have-changed`, which mercure.js raises when
 * a run ends failed or the runs change, and on `health-changed`, which it raises when the
 * connection monitor's check changed what Status shows, so both show while the page stays open. The
 * explicit trigger keeps a click on the badge a plain link.
 */

/** @var list<HealthIssue> $issues */
$issues = array_values(array_filter(
        is_array($healthIssues ?? null) ? $healthIssues : [],
        static fn(mixed $i): bool => $i instanceof HealthIssue,
));
$oobAttr = !empty($oob) ? ' hx-swap-oob="true"' : '';
$refreshAttr = ' hx-get="/partials/topbar-health" hx-trigger="health-may-have-changed from:body delay:500ms, health-changed from:body delay:500ms, live-updates-opened from:body"'
        . ' hx-target="this" hx-swap="outerHTML" hx-sync="this:replace"';
// A reminder, such as no password set, is no problem, and neither is a check that could not read
// what it looks at, so the badge counts the problems and names the others beside them. With no
// problem, it counts the others in a calm tone, blue while a reminder waits and gray otherwise,
// because a check that did not run has not found that all is well.
$problems = array_values(array_filter($issues, static fn(HealthIssue $issue): bool => $issue->severity->isProblem()));
$reminders = count(array_filter($issues, static fn(HealthIssue $issue): bool => $issue->severity === HealthSeverity::Reminder));
$notChecked = count($issues) - count($problems) - $reminders;
$count = $problems === [] ? $reminders + $notChecked : count($problems);
/** @var list<string> $others */
$others = array_values(array_filter([
    $reminders === 0 ? '' : CountFormatter::withNoun($reminders, 'reminder', 'reminders'),
    $notChecked === 0 ? '' : CountFormatter::withNoun($notChecked, 'thing', 'things') . ' not checked',
]));
?>
<?php if ($count === 0): ?>
    <span id="topbar-health"<?= $oobAttr ?> hidden<?= $refreshAttr ?>></span>
<?php else: ?>
    <?php
    $seeStatus = ' See ' . SettingsPath::Status->value;
    if ($problems === []) {
        $tone = $reminders > 0 ? 'topbar-health--reminder' : 'topbar-health--not-checked';
        $title = match (true) {
            $count === 1 && $reminders === 1 => 'Reminder: ' . $issues[0]->title,
            $count === 1 => $issues[0]->title,
            default => ucfirst(implode(' and ', $others)) . '.' . $seeStatus,
        };
        $spoken = ucfirst(implode(' and ', array_values(array_filter([
            $reminders === 0 ? '' : CountFormatter::noun($reminders, 'reminder', 'reminders'),
            $notChecked === 0 ? '' : CountFormatter::noun($notChecked, 'something', 'things') . ' not checked',
        ]))));
    } else {
        $isError = $problems[0]->severity === HealthSeverity::Error;
        $tone = $isError ? 'topbar-health--error' : 'topbar-health--warning';
        $title = match (true) {
            $count === 1 && $others === [] => $problems[0]->title,
            $others === [] => sprintf('%s problems found.', CountFormatter::format($count)) . $seeStatus,
            default => CountFormatter::withNoun($count, 'problem', 'problems') . ' found and ' . implode(' and ', $others) . '.' . $seeStatus,
        };
        $spoken = ($isError ? 'Error' : 'Warning') . ': ' . CountFormatter::noun($count, 'system problem', 'system problems');
    }
    ?>
    <a id="topbar-health"<?= $oobAttr ?><?= $refreshAttr ?>
       href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Status, section: 'health')) ?>"
       class="topbar-health <?= $tone ?>"
       data-tooltip="<?= ViewEscape::escape($title) ?>">
        <span class="btn-count-badge topbar-health-count" aria-hidden="true"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span>
        <span class="sr-only"><?= ViewEscape::escape($spoken) ?>. Open <?= ViewEscape::escape(SettingsPath::Status->value) ?></span>
    </a>
<?php endif; ?>
