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
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsWrongRow;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The dialog of the files a media server shows wrong, such as Files Plex Shows Wrong, which a media
 * server's cell in an Episode Matching card's season table and the server's line in the card's
 * warning open: each file the server shows as the wrong episode, as no episode, which is marked Not
 * matched, or as an episode Tabularr cannot tell, in the order the server shows the series in now, each file on disk the server
 * holds no episode of, as Missing, and each file the server lists at a path that is no longer on
 * disk, as Not on disk. The file name is the point
 * everything is compared with, so Title in Filename gives the episode title the file's own name
 * gives, and the Sonarr column and the server's column each give their episode title, or a Same chip
 * where it is the file name's, so a right row reads Same and Same and a title there always names
 * another episode. A toggle above the table, the segmented control of Compare Episodes, switches
 * between Files with a Problem, where it opens, and All Files, where a right file is marked Right
 * episode. Under the list, a sentence for each kind of file says what is wrong and ends in a button
 * that opens the dialog where it is put right, after a sentence that says to scan the library in the
 * server where the server's list is out of date, or when Tabularr reads the server again while it is
 * about to after a rename: Rename in Sonarr for the files whose name and Sonarr
 * name different episodes, and Choose Episodes, on the order the server shows, for the files
 * Tabularr is not sure of and those it knows only by the episode number in their file names. Other
 * sentences say when the server shows a file under an episode ID no match names, or no episode ID at
 * all, as Emby shows each file by its file name. Last comes what puts the files the server shows
 * wrong right, where Tabularr knows, naming only those files where the list holds files that are not
 * known too, and the title says which of the two the list holds. An empty list says the server shows
 * every file right, because a file on disk the server holds no episode of is always listed, and the
 * title then says the same, so the title never says the opposite of the body. It reads this one
 * series on this one server when it opens, changes nothing, and closes from its header like every
 * dialog that only shows something, because only Set Episode Order changes an order, and a card
 * changes one through the panels under its season table. Its buttons only open another dialog.
 *
 * @var OrderPreview $preview
 * @var string $serverName The name of the media server's connection.
 * @var string $typeLabel The type of the server, such as Jellyfin.
 * @var ModalArt|null $art
 * @var string $rightText What has the server show the files as the right episode, or ''.
 * @var string $applying That the server is still applying the order Set Episode Order set, and when
 *                       Tabularr reads the series again, '' when it is not, in which case the dialog lists nothing.
 * @var string $readAgain When Tabularr reads renamed files of the series on the server again, which the sentence
 *                        under the list says in place of a scan of the library, '' while no such read waits.
 * @var string|null $shownOrder The order the server shows the series in, as `service|value`, which Choose Episodes opens on, or ''.
 */
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$shownOrder = isset($shownOrder) && is_string($shownOrder) ? $shownOrder : '';
$applying ??= '';
$readAgain ??= '';
$all = ServerShowsWrongRow::allOf($preview);
$rows = array_values(array_filter($all, static fn(ServerShowsWrongRow $row): bool => $row->problem));
// A file the server holds no episode of is in none of its libraries, so it adds no library to count.
$several = count(array_unique(array_filter(array_map(static fn(ServerShowsWrongRow $row): string => $row->library, $all), static fn(string $library): bool => $library !== ''))) > 1;
// Sonarr's column stands where Sonarr has a record of some file, because a series Sonarr does not manage has nothing to compare there.
$managed = array_any($all, static fn(ServerShowsWrongRow $row): bool => $row->sonarr !== null);
$server = $serverName !== '' ? $serverName : $typeLabel;
$title = ServerShowsWrongRow::title($rows, $typeLabel, $preview);
// The title's icon says the same as the title: a check where the server shows every file right, a warning otherwise.
$titleIcon = match (true) {
    $applying !== '' => Icon::StatusInfo,
    $rows === [] && $preview->problem === '' && $preview->plan !== null => Icon::StatusSuccess,
    default => Icon::StatusWarning,
};
$unknown = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->shownAs === ServerShowsWrongRow::NOT_KNOWN && $row->why === '');
// A Not known file with no other reason is one the server shows by no episode ID, as Emby shows each file by its file name.
$noIds = count(array_filter($rows, static fn(ServerShowsWrongRow $row): bool => $row->shownAs === ServerShowsWrongRow::NOT_KNOWN && $row->why === ''));
// A file whose name and Sonarr name different episodes is put right in Sonarr first, so the sentence about the files Tabularr is not sure of leaves it out.
$renamed = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->sonarrDiffers());
$toCheck = array_values(array_filter($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::TO_CHECK && !$row->sonarrDiffers()));
$byNumber = array_values(array_filter($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::BY_NUMBER && !$row->sonarrDiffers()));
$uncompared = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::UNCOMPARED);
$severalEpisodes = array_any($rows, static fn(ServerShowsWrongRow $row): bool => $row->why === HeldEpisode::SEVERAL);
$scan = ServerShowsWrongRow::scanText($rows, $server, $readAgain);
[$orderService, $orderValue] = [...explode('|', $shownOrder, 2), ''];
/**
 * The button that opens Choose Episodes on the files of `$chosen`, in the order the server shows, in
 * the place of this dialog.
 *
 * @param list<ServerShowsWrongRow> $chosen
 */
$chooseButton = static function (array $chosen) use ($preview, $orderService, $orderValue): string {
    $entries = array_values(array_unique(array_filter(array_map(static fn(mixed $row): int => $row instanceof ServerShowsWrongRow ? $row->entryId : 0, $chosen), static fn(int $entry): bool => $entry > 0)));
    if ($entries === []) {
        return '';
    }
    $url = '/partials/title/' . $preview->titleId . '/choose-episodes?' . http_build_query(['service' => $orderService, 'order' => $orderValue, 'entries' => implode(',', $entries)], '', '&', PHP_QUERY_RFC3986);

    return '<button type="button" class="btn btn--sm" hx-get="' . ViewEscape::escape($url) . '" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Opens these files in Choose Episodes, where you choose the episode each one holds">Choose Episodes…</button>';
};
$same = Badge::html('Same', BadgeTone::Muted, small: true, attributes: ['data-same' => '']);
?>
<div class="modal-backdrop" id="server-shows-wrong-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="server-shows-wrong-title">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($title, $titleIcon, 'server-shows-wrong-title');
            $artActionsHtml = ModalChrome::help(HelpDialog::ServerShowsWrong, $helpTopics ?? null) . ModalChrome::close('Close', ['data-action' => 'modal.remove']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($title, $titleIcon, 'server-shows-wrong-title') ?>
                <div class="modal-header__actions">
                    <?= ModalChrome::help(HelpDialog::ServerShowsWrong, $helpTopics ?? null) ?>
                    <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="modal-body modal-body--scrollable">
            <?php if ($applying !== ''): ?>
                <?= Callout::html(ViewEscape::escape($applying), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-applying' => '']) ?>
            <?php elseif ($preview->problem !== ''): ?>
                <?= Callout::html(ViewEscape::escape($preview->problem), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
            <?php elseif ($rows === [] && $preview->plan !== null): ?>
                <p><?= ViewEscape::escape($server . ' now shows every file of this series as the right episode.') ?></p>
            <?php else: ?>
                <div class="list-toolbar">
                    <div class="segmented-control segmented-control--sm" role="group" aria-label="Files">
                        <button type="button" class="segmented-control__item" aria-pressed="true" data-action="server-shows-wrong.filter" data-fit="problem">Files with a Problem<span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format(count($rows))) ?></span></button>
                        <button type="button" class="segmented-control__item" aria-pressed="false" data-action="server-shows-wrong.filter" data-fit="">All Files<span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format(count($all))) ?></span></button>
                    </div>
                </div>
                <div class="data-table-stack">
                    <table class="data-table data-table--sm data-table--sticky">
                        <thead><tr><th>File</th><th>Title in Filename</th><?php if ($managed): ?><th>Sonarr</th><?php endif; ?><th><?= ViewEscape::escape($typeLabel) ?></th><?php if ($several): ?><th>Library</th><?php endif; ?><th><?= ViewEscape::escape('Shown in ' . $typeLabel . ' as') ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($all as $row): ?>
                            <tr data-fit="<?= $row->problem ? 'problem' : 'right' ?>"<?= $row->problem ? '' : ' hidden' ?>>
                                <td class="data-table__mono data-table__fit"><?= ViewEscape::escape($row->code) ?></td>
                                <?php if ($row->fileTitle === ''): ?>
                                    <td class="data-table__muted">No title in the file name</td>
                                <?php else: ?>
                                    <td<?= ValueTitle::attribute($row->fileTitle) ?>><?= ViewEscape::name($row->fileTitle) ?></td>
                                <?php endif; ?>
                                <?php if ($managed): ?>
                                    <?php if ($row->shownAs === ServerShowsWrongRow::NOT_ON_DISK): ?>
                                        <td class="data-table__muted">No file</td>
                                    <?php elseif ($row->sonarr === null): ?>
                                        <td class="data-table__muted">Not in Sonarr</td>
                                    <?php elseif ($row->sonarrSame()): ?>
                                        <td><?= $same ?></td>
                                    <?php elseif ($row->sonarr === ''): ?>
                                        <td class="data-table__muted">No title</td>
                                    <?php else: ?>
                                        <td<?= ValueTitle::attribute($row->sonarr) ?>><?= ViewEscape::name($row->sonarr) ?></td>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($row->serverSame()): ?>
                                    <td><?= $same ?></td>
                                <?php elseif (!$row->onServer): ?>
                                    <td class="data-table__muted"><?= ViewEscape::escape($row->shows) ?></td>
                                <?php else: ?>
                                    <td<?= ValueTitle::attribute($row->shows) ?>><?= ViewEscape::name($row->shows) ?></td>
                                <?php endif; ?>
                                <?php if ($several): ?><td><?= ViewEscape::name($row->library) ?></td><?php endif; ?>
                                <td><?= Badge::html($row->shownAs, match ($row->shownAs) {
                                    ServerShowsWrongRow::NOT_KNOWN, ServerShowsWrongRow::NOT_ON_DISK => BadgeTone::Neutral,
                                    ServerShowsWrongRow::RIGHT                                       => BadgeTone::Success,
                                    default                                                          => BadgeTone::Warning,
                                }, small: true) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($scan !== ''): ?>
                    <?= Callout::html(OptionName::marked($scan), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-not-on-disk' => '']) ?>
                <?php endif; ?>
                <?php if ($renamed): ?>
                    <?= Callout::html(OptionName::marked(ServerShowsWrongRow::OUT_OF_DATE), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-renamed' => ''], trailing: '<button type="button" class="btn btn--sm" hx-get="/partials/title/' . (int) $preview->titleId . '/rename-in-sonarr" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the file names Sonarr would give the files named for other episodes">Rename in Sonarr…</button>') ?>
                <?php endif; ?>
                <?php if ($toCheck !== []): ?>
                    <?= Callout::html(ViewEscape::escape('Tabularr is not sure which episode ' . ($renamed ? 'some other files' : 'some of these files') . ' hold, so it cannot check which episode ' . $typeLabel . ' shows for them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-to-check' => ''], trailing: $chooseButton($toCheck)) ?>
                <?php endif; ?>
                <?php if ($byNumber !== []): ?>
                    <?= Callout::html(ViewEscape::escape('Tabularr knows some of these files only by the episode number in their file names, which ' . $typeLabel . ' read too, so it cannot check which episode ' . $typeLabel . ' shows for them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-by-number' => ''], trailing: $chooseButton($byNumber)) ?>
                <?php endif; ?>
                <?php if ($noIds > 0): ?>
                    <?= Callout::html(ViewEscape::escape($typeLabel . ' shows no episode ID for ' . ($noIds === count($rows) ? 'these files' : 'some of these files') . ', so Tabularr cannot check which episode it shows for them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-no-ids' => '']) ?>
                <?php endif; ?>
                <?php if ($severalEpisodes): ?>
                    <?= Callout::html(ViewEscape::escape('Some of these files hold several episodes, and ' . $typeLabel . ' shows only one episode for each, so Tabularr cannot check them.'), CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-server-shows-several' => '']) ?>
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
