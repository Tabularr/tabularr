<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\Badge;
use App\Web\Presenters\ViewEscape;

/**
 * One finding as a line of the issue list: the tracks it names, its title and message, and
 * its actions. track-editor-issues.js clones this node, so it carries every attribute the
 * client reads.
 *
 * @var array<string,mixed> $issue
 */
$issueEsc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$issueError = ($issue['severity'] ?? '') === 'error';
$issueRefs = array_values(array_filter(is_array($issue['track_refs'] ?? null) ? $issue['track_refs'] : [], 'is_array'));
$issueLabels = is_array($issue['track_labels'] ?? null) ? $issue['track_labels'] : [];
$issueShown = [];
foreach ($issueRefs as $ref) {
    $key = Cast::toString($ref['stream_kind'] ?? '') . ':' . (($ref['uid'] ?? null) !== null && $ref['uid'] !== ''
        ? 'uid:' . Cast::toString($ref['uid']) : 'order:' . Cast::toInt($ref['source_stream_order'] ?? 0));
    if (isset($issueLabels[$key])) {
        $issueShown[Cast::toString($issueLabels[$key])] = $ref;
    }
}
$issuePresets = [];
foreach ((array) ($issue['sources'] ?? []) as $source) {
    if (is_array($source) && ($source['producer'] ?? '') === 'preset' && Cast::toString($source['context'] ?? '') !== '') {
        $issuePresets[] = Cast::toString($source['context']);
    }
}
$issuePreview = '';
if (in_array('preview_subtitle', (array) ($issue['actions'] ?? []), true)) {
    foreach ($issueRefs as $ref) {
        if (($ref['stream_kind'] ?? '') === 'text') {
            $issuePreview = 'embedded:' . Cast::toInt($issue['media_file_id'] ?? 0) . ':' . (($ref['uid'] ?? null) !== null && $ref['uid'] !== ''
                ? 'uid:' . Cast::toString($ref['uid']) : 'order:' . Cast::toInt($ref['source_stream_order'] ?? 0));
            break;
        }
    }
}
?>
<li class="issue-region-item" data-issue-id="<?= $issueEsc(Cast::toString($issue['identity'])) ?>" data-issue-fingerprint="<?= $issueEsc(Cast::toString($issue['evidence_fingerprint'] ?? '')) ?>" data-issue-severity="<?= $issueError ? 'error' : 'warning' ?>">
    <?php if ($issueShown !== []): ?>
    <button type="button" class="issue-region-show" data-issue-show="<?= ViewEscape::jsonAttribute(array_values($issueShown)) ?>" aria-label="Show <?= $issueEsc(implode(', ', array_keys($issueShown))) ?>">
        <?php foreach (array_keys($issueShown) as $label): ?><?= Badge::html((string) $label, small: true, mono: true) ?><?php endforeach; ?>
    </button>
    <?php endif; ?>
    <span class="issue-region-text">
        <span class="issue-region-title"><?= $issueEsc(Cast::toString($issue['title'] ?? ($issueError ? 'Error' : 'Warning'))) ?></span>
        <span class="issue-region-message"><?= $issueEsc(Cast::toString($issue['message'])) ?></span>
        <?php if ($issuePresets !== []): ?>
        <span class="issue-region-source">From <?= $issueEsc(implode(', ', array_unique($issuePresets))) ?></span>
        <?php endif; ?>
    </span>
    <span class="issue-region-actions">
        <?php if ($issuePreview !== ''): ?>
        <button type="button" class="btn btn--ghost btn--xs" data-issue-preview="<?= $issueEsc($issuePreview) ?>">Preview</button>
        <?php endif; ?>
        <?php if (!$issueError): ?>
        <button type="button" class="btn btn--ghost btn--xs" data-issue-ignore>Ignore</button>
        <?php endif; ?>
    </span>
    <?php if ($issuePreview !== ''): ?>
    <div class="issue-region-preview" data-issue-preview-host hidden><div data-issue-preview-content></div></div>
    <?php endif; ?>
</li>
