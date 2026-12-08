<?php
declare(strict_types=1);

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The files of the newest support export of one kind, each with a Download button, in the
 * Support section of Settings, Logs (GET /partials/settings/support-exports/{kind}).
 *
 * A button opens the Download Support Export dialog, which `app/settings-database` wires. The
 * Logs page asks for the list again when an export of this kind finishes, by the `refresh`
 * event, so the new files show without a reload. It names itself as its target, because the
 * settings form around it targets the Save status in the page header. The list is empty, and
 * hidden so that it takes no room between the groups of its row, before the first export and
 * after a failed one.
 *
 * @var string $supportKind `database` or `logs`.
 * @var list<array{name: string, button: string, size_bytes: int}> $supportFiles
 */
$supportKind = Cast::toString($supportKind ?? '') === 'logs' ? 'logs' : 'database';
/** @var list<array{name: string, button: string, size_bytes: int}> $supportFiles */
$supportFiles = $supportFiles ?? [];
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
?>
<div id="support-<?= $supportKind ?>-files" class="settings-item-row" data-live-morph<?= $supportFiles === [] ? ' hidden' : '' ?>
     hx-get="/partials/settings/support-exports/<?= $supportKind ?>" hx-trigger="refresh" hx-target="this" hx-swap="outerHTML">
    <?php foreach ($supportFiles as $file): ?>
        <?php $size = $byteFormatter !== null ? $byteFormatter->format($file['size_bytes']) : ''; ?>
        <button type="button" class="btn btn--sm btn--ghost"
                data-support-download="<?= ViewEscape::escape($file['name']) ?>"
                <?= ValueTitle::attribute($file['name'] . ($size !== '' ? ', ' . $size : '')) ?>>
            <?= Icon::Download->html() ?>
            <?= ViewEscape::escape($file['button']) ?>
        </button>
    <?php endforeach; ?>
</div>
