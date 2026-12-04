<?php

declare(strict_types=1);

use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The search hits of the sample file picker, each naming the file it stands for.
 *
 * Picking one posts the settings form with `_pick_sample`, so the result panel compiles that
 * file and the builder remembers it.
 *
 * @var list<array{id: int, name: string, title: string}> $hits
 * @var string $query
 */

?>
<?php if (($query ?? '') === ''): ?>
<?php elseif ($hits === []): ?>
    <?= EmptyState::line('No title or episode with track information matches.') ?>
<?php else: ?>
    <ul class="tpb-sample-hit-list" aria-label="Sample files">
        <?php foreach ($hits as $hit): ?>
            <li>
                <button type="button" class="tpb-sample-hit"<?= ValueTitle::attribute($hit['name']) ?>
                        hx-post="/partials/ctx-dialog/edit-tracks/preset-builder/form" hx-include="#track-preset-form"
                        hx-vals="<?= ViewEscape::jsonAttribute(['_pick_sample' => $hit['id']]) ?>"
                        hx-swap="none" hx-sync="#track-preset-form:queue all">
                    <span class="tpb-sample-hit-title"><?= ViewEscape::escape($hit['title']) ?></span>
                    <span class="tpb-sample-hit-file"><?= ViewEscape::escape($hit['name']) ?></span>
                </button>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
