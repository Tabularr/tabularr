<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

/** Shows each task's newest result run and a disclosure for its earlier runs. */
$jobs = $jobs ?? [];
/** @var list<array<string, mixed>> $jobs */
$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
?>
<div class="jump-list-header">
    <span><?= Icon::Tasks->html(); ?>Task Results</span>
</div>
<div class="jump-list-body">
    <?php if ($jobs === []): ?>
        <?= EmptyState::line('No task results yet.') ?>
    <?php else: ?>
        <?php foreach ($jobs as $latest): ?>
            <?php
            $job = $latest;
            require __DIR__ . '/task-results-item.php';
            ?>
            <?php $olderRuns = $latest['older_runs'] ?? []; ?>
            <?php if (is_array($olderRuns) && $olderRuns !== []): ?>
                <details class="task-results-history">
                    <summary class="task-results-history-summary"><?= ViewEscape::escape(CountFormatter::withNoun(count($olderRuns), 'earlier run', 'earlier runs')) ?></summary>
                    <div class="task-results-history-runs">
                        <?php foreach ($olderRuns as $job): ?>
                            <?php require __DIR__ . '/task-results-item.php'; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
