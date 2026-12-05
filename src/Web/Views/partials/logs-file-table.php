<?php
declare(strict_types=1);

use App\Core\Logging\LogOrigin;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The log file table rows, with a group row wherever the origin changes.
 *
 * Included by `partials/logs-file-inventory.php`, which owns the table around it. It
 * emits `<tr>`s only, never the surrounding table. A live log's row carries View and
 * Download, an archive's row Download alone, because the viewer tails live logs and an
 * archive is download only.
 *
 * Variables injected by SettingsLogsController:
 * @param list<array{name: string, isArchive: bool, isCompressed: bool,
 *                   sizeLabel: string, mtime: int, origin?: string}> $fileRows
 *     Grouped by origin, and inside a group live logs first, then archives, newest first.
 *
 * @internal \App\Core\Utils\DateFormatter|null $dateFormatter is a template global.
 */

/** @var list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}> $fileRows */
$fileRows = $fileRows ?? [];


$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$currentOrigin = null;
?>
<?php foreach ($fileRows as $row): ?>
    <?php
    $origin = LogOrigin::tryFrom(Cast::toString($row['origin'] ?? '')) ?? LogOrigin::fromName($row['name']);
    ?>
    <?php if ($origin !== $currentOrigin): ?>
        <?php $currentOrigin = $origin; ?>
        <?php // The group row spans the table, because it names the rows under it rather
              // than filling their columns.?>
        <tr class="data-table__group">
            <th scope="colgroup" colspan="4"><?= ViewEscape::escape($origin->label()) ?></th>
        </tr>
    <?php endif; ?>
    <tr>
        <td class="data-table__fill">
            <span<?= ValueTitle::attribute($row['name']) ?>><?= ViewEscape::escape($row['name']) ?></span>
            <?php if ($row['isCompressed']): ?>
                <?= Badge::html('gz', BadgeTone::Muted, attributes: ['data-tooltip' => 'Compressed archive']) ?>
            <?php elseif ($row['isArchive']): ?>
                <?= Badge::html('Archive', BadgeTone::Muted) ?>
            <?php endif; ?>
        </td>
        <?php // A live log grows while the page that lists it is being served, so both of
              // these move between two loads of the same page, and the visual suite hides
              // them rather than photographing a size that was already stale.?>
        <td class="data-table__num" data-visual-nondeterministic><?= ViewEscape::escape($row['sizeLabel']) ?></td>
        <td class="data-table__num data-table__muted settings-col-wide" data-visual-nondeterministic><?= $dateFormatter !== null ? $dateFormatter->eventHtml($row['mtime']) : ViewEscape::escape($row['mtime']) ?></td>
        <td class="data-table__actions">
            <?php if (!$row['isArchive']): ?>
                <button type="button" class="btn btn--sm btn--ghost btn--icon" data-logs-view="<?= ViewEscape::escape($row['name']) ?>"
                        data-tooltip="View" aria-label="View <?= ViewEscape::escape($row['name']) ?>">
                    <i class="<?= Icon::Preview->classes() ?>" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
            <a class="btn btn--sm btn--ghost btn--icon" href="/ui/logs/download?file=<?= ViewEscape::escape(rawurlencode($row['name'])) ?>" download
               data-tooltip="Download" aria-label="Download <?= ViewEscape::escape($row['name']) ?>">
                <i class="<?= Icon::Download->classes() ?>" aria-hidden="true"></i>
            </a>
        </td>
    </tr>
<?php endforeach; ?>
