<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * One file's or one selection's findings. Errors are always open. One warning shows as its
 * line, and several fold under a summary naming the count and the tracks. paintRegion() in
 * track-editor-issues.js builds the same structure from these lines.
 *
 * @var list<array<string,mixed>> $issues
 */
$issues = $issues ?? [];
$issueRegionEsc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$errors = array_values(array_filter($issues, static fn(array $issue): bool => ($issue['severity'] ?? '') === 'error'));
$warnings = array_values(array_filter($issues, static fn(array $issue): bool => ($issue['severity'] ?? '') === 'warning'));
$warningLabels = [];
foreach ($warnings as $warning) {
    foreach ((array) ($warning['track_labels'] ?? []) as $label) {
        $warningLabels[Cast::toString($label)] = true;
    }
}
?>
<div class="issue-region" tabindex="-1"<?= $issues === [] ? ' hidden' : '' ?>>
    <?php if ($errors !== []): ?>
    <div class="issue-region-panel issue-region-panel--error" data-issue-errors>
        <?= Icon::StatusError->html() ?>
        <ul class="issue-region-list">
            <?php foreach ($errors as $issue): require __DIR__ . '/_track-issue.php'; endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
    <?php if (count($warnings) === 1): ?>
    <div class="issue-region-panel issue-region-panel--warning" data-issue-warnings>
        <?= Icon::StatusWarning->html() ?>
        <ul class="issue-region-list">
            <?php $issue = $warnings[0]; require __DIR__ . '/_track-issue.php'; ?>
        </ul>
    </div>
    <?php elseif ($warnings !== []): ?>
    <details class="issue-region-panel issue-region-panel--warning" data-issue-warnings>
        <summary class="issue-region-summary">
            <?= Icon::StatusWarning->html() ?>
            <span data-issue-summary><?= ViewEscape::escape(CountFormatter::format(count($warnings))) ?> warnings</span>
            <?php if ($warningLabels !== []): ?>
            <span class="issue-region-tracks"><?= $issueRegionEsc(implode(' · ', array_keys($warningLabels))) ?></span>
            <?php endif; ?>
        </summary>
        <ul class="issue-region-list">
            <?php foreach ($warnings as $issue): require __DIR__ . '/_track-issue.php'; endforeach; ?>
        </ul>
    </details>
    <?php endif; ?>
    <details class="issue-region-ignored" data-issue-ignored hidden>
        <summary>Ignored Warnings</summary>
        <ul class="issue-region-list" data-issue-ignored-list></ul>
    </details>
</div>
