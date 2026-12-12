<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsWrongRow;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The dialog of the files a media server shows wrong, such as Files Jellyfin Shows Wrong, which a media server's cell in an Episode Matching card's season table and the
 * server's line in the card's warning open: each file the server shows as the wrong episode, as no
 * episode, or as an episode Tabularr cannot tell, in the order the server shows the series in now,
 * with what the server shows for it, and under the list what puts the files right, where Tabularr
 * knows. It reads this one series on this one server when it opens, changes nothing, and has only
 * Close, because only Set Episode Order changes an order, and a card changes one through the panels
 * under its season table.
 *
 * @var OrderPreview $preview
 * @var string $serverName The name of the media server's connection.
 * @var string $typeLabel The type of the server, such as Jellyfin.
 * @var ModalArt|null $art
 * @var string $fixText What puts the files right, or ''.
 */
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$rows = ServerShowsWrongRow::listOf($preview);
$several = count(array_unique(array_map(static fn(ServerShowsWrongRow $row): string => $row->library, $rows))) > 1;
$server = $serverName !== '' ? $serverName : $typeLabel;
$title = 'Files ' . $typeLabel . ' Shows Wrong';
$unknown = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->shownAs === 'Not known');
?>
<div class="modal-backdrop" id="server-shows-wrong-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="server-shows-wrong-title">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($title, Icon::StatusWarning, 'server-shows-wrong-title');
            $artActionsHtml = ModalChrome::help(HelpDialog::ServerShowsWrong, $helpTopics ?? null) . ModalChrome::close('Close', ['data-action' => 'modal.remove']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($title, Icon::StatusWarning, 'server-shows-wrong-title') ?>
                <div class="modal-header__actions">
                    <?= ModalChrome::help(HelpDialog::ServerShowsWrong, $helpTopics ?? null) ?>
                    <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="modal-body modal-body--scrollable">
            <?php if ($preview->problem !== ''): ?>
                <?= Callout::html(ViewEscape::escape($preview->problem), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
            <?php elseif ($rows === []): ?>
                <p><?= ViewEscape::escape($server . ' now shows every file of this series as the right episode.') ?></p>
            <?php else: ?>
                <div class="data-table-stack">
                    <table class="data-table data-table--sm data-table--sticky">
                        <thead><tr><th>File</th><th>File Holds</th><th><?= ViewEscape::escape($typeLabel) ?> Shows</th><?php if ($several): ?><th>Library</th><?php endif; ?><th>Shown As</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td class="data-table__mono data-table__fit"><?= ViewEscape::escape($row->file) ?></td>
                                <td<?= ValueTitle::attribute($row->holds) ?>><?= ViewEscape::escape($row->holds) ?></td>
                                <td<?= ValueTitle::attribute($row->shows) ?>><?= ViewEscape::name($row->shows) ?></td>
                                <?php if ($several): ?><td><?= ViewEscape::name($row->library) ?></td><?php endif; ?>
                                <td><?= Badge::html($row->shownAs, $row->shownAs === 'Not known' ? BadgeTone::Neutral : BadgeTone::Warning, small: true) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($unknown && ($unlisted = $preview->unlistedText()) !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($unlisted), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php endif; ?>
                <?php if ($fixText !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($fixText), CalloutTone::Guide, Icon::Guide, small: true) ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>
        </div>
    </div>
</div>
