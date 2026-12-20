<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\FinishedAfterStop;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The side panel's card of a run that was stopped in the middle of a rename, which names the files that
 * Tabularr finished by itself afterward. Any other run has none.
 *
 * @param FinishedAfterStop|null $finishedAfter
 */
$finishedAfter = ($finishedAfter ?? null) instanceof FinishedAfterStop ? $finishedAfter : null;
?>
<?php if ($finishedAfter !== null && $finishedAfter->files !== []): ?>
    <section class="card card--sm tm-side-section" id="tm-side-finished-after">
        <h3 class="tm-side-heading">Finished After the Task Stopped</h3>
        <p class="tm-side-note">This task stopped in the middle of a rename. Tabularr finished it by itself:</p>
        <?php foreach ($finishedAfter->files as $file): ?>
            <div class="tm-side-path"<?= ValueTitle::attribute($file['title']) ?>><?= ViewEscape::escape($file['line']) ?></div>
        <?php endforeach; ?>
        <?php if ($finishedAfter->more > 0): ?>
            <p class="tm-side-note">And <?= ViewEscape::escape(CountFormatter::withNoun($finishedAfter->more, 'more file', 'more files')) ?>.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
