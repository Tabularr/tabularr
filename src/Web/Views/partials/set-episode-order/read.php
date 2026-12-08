<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ViewEscape;

/**
 * When Tabularr read a series of the Set Episode Order in Media Servers dialog from Plex, a marker when that
 * was more than a week ago, and the button that reads it again.
 *
 * In a row of the list, `$compact`, the marker and the button show in a column of their own, the
 * button as an icon, and the button's tooltip says when the series was read.
 *
 * @var OrderPreview $preview
 * @var DateFormatter|null $dateFormatter
 * @var int $now
 * @var bool $compact Whether the button shows its icon alone, as it does in a row of the list.
 */
$readAt = $preview->readAt;
$compact = $compact ?? false;
if ($readAt === null || !($dateFormatter instanceof DateFormatter)) {
    return;
}
$server = $preview->server;
$when = $now - $readAt < 60 ? 'Read from ' . $server . ' just now' : 'Read from ' . $server . ' ' . $dateFormatter->event($readAt);
$stale = $preview->isStale($now);
$staleNote = 'Tabularr read this series from ' . $server . ' more than a week ago, so ' . $server . ' may show something else now.';
$label = 'Read ' . $preview->name . ' Again from ' . $server;
?>
<?php if ($compact): ?>
    <span class="so-read" data-set-order-read-at="<?= (int) $readAt ?>">
        <?php if ($stale): ?><?= Badge::html('Out of Date', BadgeTone::Warning, small: true, attributes: ['data-tooltip' => $staleNote]) ?><?php endif; ?>
        <button type="button" class="btn btn--ghost btn--sm btn--icon" data-action="set-episode-order.read-one" aria-label="<?= ViewEscape::escape($label) ?>" data-tooltip="<?= ViewEscape::escape($label . '. ' . ($stale ? $staleNote : ($now - $readAt < 60 ? 'Tabularr read this series from ' . $server . ' less than a minute ago.' : 'Tabularr read this series from ' . $server . ' ' . $dateFormatter->event($readAt) . '.'))) ?>"><?= Icon::Rescan->html() ?></button>
    </span>
<?php else: ?>
    <span class="so-read" data-set-order-read-at="<?= (int) $readAt ?>">
        <?php if ($stale): ?><?= Badge::html('Out of Date', BadgeTone::Warning, small: true, attributes: ['data-tooltip' => $staleNote]) ?><?php endif; ?>
        <span class="data-table__muted"><?= ViewEscape::escape($when) ?></span>
        <button type="button" class="btn btn--sm" data-action="set-episode-order.read-one"><?= Icon::Rescan->html() ?> Read Again from <?= ViewEscape::escape($server) ?></button>
    </span>
<?php endif;
