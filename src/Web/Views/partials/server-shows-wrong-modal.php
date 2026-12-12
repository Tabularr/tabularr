<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\EpisodeGuard\HeldEpisode;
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
 * with what the server shows for it. Under the list, one sentence for each reason a file is not
 * known says why and where a person settles it: its match waits for a person, Tabularr knows it
 * only by the episode number in its file name, which the server read too, the server shows it under
 * an episode ID no match names, or the server shows no episode ID for it at all, as Emby shows each
 * file by its file name. Last comes what puts the
 * files the server shows wrong right, where Tabularr knows, naming only those files where the list
 * holds files that are not known too, and the title says which of the two the list holds. An empty
 * list says the server shows every file right only where the read found every file on disk on the
 * server. It reads this one series on this one server when it opens, changes nothing, and closes
 * from its header like every dialog that only shows something, because only Set Episode Order
 * changes an order, and a card changes one through the panels under its season table.
 *
 * @var OrderPreview $preview
 * @var string $serverName The name of the media server's connection.
 * @var string $typeLabel The type of the server, such as Jellyfin.
 * @var ModalArt|null $art
 * @var string $rightText What has the server show the files as the right episode, or ''.
 */
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$rows = ServerShowsWrongRow::listOf($preview);
$several = count(array_unique(array_map(static fn(ServerShowsWrongRow $row): string => $row->library, $rows))) > 1;
$server = $serverName !== '' ? $serverName : $typeLabel;
$title = ServerShowsWrongRow::title($rows, $typeLabel);
$unknown = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->shownAs === ServerShowsWrongRow::NOT_KNOWN && $row->why === '');
// A Not known file with no other reason is one the server shows by no episode ID, as Emby shows each file by its file name.
$noIds = count(array_filter($rows, static fn(ServerShowsWrongRow $row): bool => $row->shownAs === ServerShowsWrongRow::NOT_KNOWN && $row->why === ''));
$toCheck = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::TO_CHECK);
$byNumber = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::BY_NUMBER);
$uncompared = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::UNCOMPARED);
$notHeld = $preview->plan->notHeld ?? 0;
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
            <?php elseif ($rows === [] && $preview->plan !== null && $notHeld === 0): ?>
                <p><?= ViewEscape::escape($server . ' now shows every file of this series as the right episode.') ?></p>
            <?php elseif ($rows === [] && $preview->plan !== null): ?>
                <p><?= ViewEscape::escape($server . ' now holds no episode of ' . CountFormatter::withNoun($notHeld, 'file', 'files') . ' of this series, and shows every other file as the right episode.') ?></p>
            <?php else: ?>
                <div class="data-table-stack">
                    <table class="data-table data-table--sm data-table--sticky">
                        <thead><tr><th>File</th><th>File Holds</th><th><?= ViewEscape::escape($typeLabel) ?> Shows</th><?php if ($several): ?><th>Library</th><?php endif; ?><th>Shown As</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td class="data-table__mono data-table__fit"><?= ViewEscape::escape($row->code) ?></td>
                                <td<?= ValueTitle::attribute($row->holds) ?>><?= ViewEscape::escape($row->holds) ?></td>
                                <td<?= ValueTitle::attribute($row->shows) ?>><?= ViewEscape::name($row->shows) ?></td>
                                <?php if ($several): ?><td><?= ViewEscape::name($row->library) ?></td><?php endif; ?>
                                <td><?= Badge::html($row->shownAs, $row->shownAs === ServerShowsWrongRow::NOT_KNOWN ? BadgeTone::Neutral : BadgeTone::Warning, small: true) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($toCheck): ?>
                    <?= Callout::html(ViewEscape::escape('Tabularr does not know which episode some of these files hold, because their matches wait for a person. Choose each file\'s episode in Compare Episodes, which a button on the series\' card opens.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-to-check' => '']) ?>
                <?php endif; ?>
                <?php if ($byNumber): ?>
                    <?= Callout::html(ViewEscape::escape('Tabularr knows some of these files only by the episode number in their file names, which ' . $typeLabel . ' read too. To confirm one, press Change beside it in Compare Episodes, which a button on the series\' card opens, and choose its episode.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-by-number' => '']) ?>
                <?php endif; ?>
                <?php if ($noIds > 0): ?>
                    <?= Callout::html(ViewEscape::escape($typeLabel . ' shows no episode ID for ' . ($noIds === count($rows) ? 'these files' : 'some of these files') . ', so Tabularr cannot check which episode it shows for them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-no-ids' => '']) ?>
                <?php endif; ?>
                <?php if ($uncompared): ?>
                    <?= Callout::html(ViewEscape::escape('Tabularr knows which episode some of these files hold, but ' . $typeLabel . ' shows them under episode IDs that no match of Tabularr names, so Tabularr cannot check them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-uncompared' => '']) ?>
                <?php endif; ?>
                <?php if ($unknown && ($unlisted = $preview->unlistedText()) !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($unlisted), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php endif; ?>
                <?php if ($rightText !== ''): ?>
                    <?= Callout::html(ViewEscape::escape($rightText), CalloutTone::Guide, Icon::Guide, small: true, attributes: ['data-server-shows-right' => '']) ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
