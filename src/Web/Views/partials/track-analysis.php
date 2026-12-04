<?php

declare(strict_types=1);

use App\Core\Utils\Cast;

/**
 * One muted line saying how far subtitle content checks reach in a file, with the action
 * that starts them. Per-track reasons sit in a disclosure only when a track failed or is
 * being read, so a file nobody analyzed costs one line.
 *
 * @var list<array<string,mixed>> $analysis
 */
$analysisEsc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$analysis = $analysis ?? [];
$analysisCounts = [];
$analysisNotes = [];
foreach ($analysis as $trackAnalysis) {
    $state = Cast::toString($trackAnalysis['state'] ?? '');
    $analysisCounts[$state] = ($analysisCounts[$state] ?? 0) + 1;
    if (in_array($state, ['Failed', 'Pending'], true) && Cast::toString($trackAnalysis['detail'] ?? '') !== '') {
        $label = Cast::toString($trackAnalysis['label'] ?? '');
        $analysisNotes[] = ($label === '' ? 'Removed subtitle' : $label) . ': ' . Cast::toString($trackAnalysis['detail']);
    }
}
$analysisWords = ['Ready' => 'ready', 'Pending' => 'being read', 'Not analyzed' => 'not analyzed', 'Failed' => 'failed', 'Unavailable' => 'unavailable'];
$analysisParts = [];
foreach ($analysisWords as $state => $word) {
    if (isset($analysisCounts[$state])) {
        $analysisParts[] = $analysisCounts[$state] . ' ' . $word;
    }
}
$analysisStartable = isset($analysisCounts['Not analyzed']) || isset($analysisCounts['Failed']);
?>
<?php if ($analysis !== []): ?>
<div class="issue-region-analysis" data-track-analysis>
    <?php foreach ($analysis as $trackAnalysis): ?>
    <span hidden data-analysis-track="<?= $analysisEsc(Cast::toString($trackAnalysis['track_key'])) ?>"
          data-analysis-state="<?= $analysisEsc(Cast::toString($trackAnalysis['state'])) ?>"
          data-analysis-key="<?= $analysisEsc(Cast::toString($trackAnalysis['cache_key'])) ?>"
          data-analysis-mercure="<?= $analysisEsc(Cast::toString($trackAnalysis['mercure_url'])) ?>"></span>
    <?php endforeach; ?>
    <span>Subtitle content checks: <?= $analysisEsc(implode(', ', $analysisParts)) ?>.</span>
    <?php if ($analysisStartable): ?>
    <button type="button" class="btn btn--ghost btn--xs" data-analyze-subtitles
            data-tooltip="Read subtitle text in the background so cue count and language checks can run.">Check Subtitle Content</button>
    <?php endif; ?>
    <?php if ($analysisNotes !== []): ?>
    <details class="reference-disclosure">
        <summary>Details</summary>
        <ul class="issue-region-list">
            <?php foreach ($analysisNotes as $note): ?><li><?= $analysisEsc($note) ?></li><?php endforeach; ?>
        </ul>
    </details>
    <?php endif; ?>
</div>
<?php endif; ?>
