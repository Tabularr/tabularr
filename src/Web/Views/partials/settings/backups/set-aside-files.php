<?php
declare(strict_types=1);

use App\Backup\SetAsideFile;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\FileNameText;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The card of the Set-Aside Files section on Settings > Backups, which the section draws with
 * the page and a Delete draws again in place.
 *
 * Going back to an older version, restoring a backup, and a database that could not be opened each
 * set the replaced file aside under a `.set-aside-` name, and Tabularr never deletes one, because it
 * can be the only copy of what a newer version recorded. The card lists each with the file it was,
 * the date in its name, and its size with its `-wal`, `-shm`, and journal files, and a Delete that
 * asks first. The section is on the page only while there are such files, so the card shows none
 * only once a Delete took the last one, and then says so.
 *
 * Variables injected by the controller:
 *
 * @param list<SetAsideFile> $files
 * @param string $problem Why the last delete did not delete its file, or ''.
 */

/** @var list<SetAsideFile> $files */
$files = $files ?? [];
$problem = Cast::toString($problem ?? '');
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
$size = static fn(int $bytes): string => $byteFormatter !== null ? $byteFormatter->format($bytes) : '';
?>
<div id="set-aside-files" class="card card--flush" data-settings-form-exclude>
<?php if ($problem !== ''): ?>
    <div class="settings-section-rows">
        <?= Callout::html(ViewEscape::escape($problem), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    </div>
<?php endif; ?>
<?php if ($files !== []): ?>
    <table class="data-table data-table--share data-table--lg data-table--inset">
        <thead>
        <tr>
            <th>Set-Aside File</th>
            <th>Set Aside</th>
            <th class="data-table__num settings-col-standard">Size</th>
            <th class="data-table__actions"></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($files as $file): ?>
            <tr>
                <td class="data-table__fill">
                    <span class="data-table__line"><?= FileNameText::name($file->name) ?></span>
                    <span class="data-table__line data-table__muted">A copy of <?= OptionName::marked($file->description()) ?></span>
                </td>
                <td class="data-table__fit"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($file->setAsideAt) : ViewEscape::escape($file->setAsideAt) ?></td>
                <td class="data-table__num settings-col-standard"><?= ViewEscape::escape($size($file->bytes)) ?></td>
                <td class="data-table__actions">
                    <button class="btn btn--sm btn--ghost" type="button" hx-post="/ui/settings/set-aside-files/delete"
                            hx-vals="<?= ViewEscape::jsonAttribute(['folder' => $file->folder->value, 'name' => $file->name]) ?>"
                            hx-target="#set-aside-files" hx-swap="outerHTML"
                            hx-confirm="<?= ViewEscape::escape('This deletes ' . $file->name . ', the copy of ' . $file->description() . ' that Tabularr set aside. It may be the only copy of what a newer version of Tabularr recorded, and deleting it cannot be undone.') ?>"
                            data-confirm-title="Delete Set-Aside File" data-confirm-variant="danger" data-confirm-ok="Delete">Delete</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="data-table-foot"><span><?= ViewEscape::escape(CountFormatter::withNoun(count($files), 'set-aside file', 'set-aside files') . ', ' . $size((int) array_sum(array_map(static fn(SetAsideFile $file): int => $file->bytes, $files))) . ' on disk. Tabularr never deletes them itself.') ?></span></div>
<?php else: ?>
    <p class="data-table-caption">No set-aside files are left.</p>
<?php endif; ?>
</div>
