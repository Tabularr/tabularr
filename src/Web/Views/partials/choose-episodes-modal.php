<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;

/**
 * Choose Episodes: the files a dialog of the files a media server shows wrong named, each beside its
 * episode in the order that dialog lists, with a list in which a person chooses the episode each file
 * holds, as Compare Episodes chose before it only compared. A choice is kept at once and the body draws
 * itself again, so the dialog has no footer and closes from its header's X and Escape. It changes no
 * order: an order is changed on the series' card, by clicking the order's name and choosing an action
 * in a panel below the table.
 *
 * @var int $titleId
 * @var ModalArt|null $art The series' artwork, or null for the plain header.
 * @var list<int> $entries The files the dialog lists, by media entry.
 * @var array{title: string, service: string, provider: string, value: string, lines: list<\App\Web\Presenters\EpisodeOrderLine>, rows: list<\App\Web\Presenters\EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool} $compared
 */
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$choosing = true;
?>
<div class="modal-backdrop" id="choose-episodes-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="choose-episodes-title">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title(HelpDialog::ChooseEpisodes->title(), Icon::CompareVersions, 'choose-episodes-title');
            $artActionsHtml = ModalChrome::help(HelpDialog::ChooseEpisodes, $helpTopics ?? null) . ModalChrome::close('Close', ['data-action' => 'modal.remove']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title(HelpDialog::ChooseEpisodes->title(), Icon::CompareVersions, 'choose-episodes-title') ?>
                <div class="modal-header__actions">
                    <?= ModalChrome::help(HelpDialog::ChooseEpisodes, $helpTopics ?? null) ?>
                    <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="modal-body modal-body--scrollable" id="episode-compare-body">
            <?php require __DIR__ . '/episode-compare-body.php'; ?>
        </div>
    </div>
</div>
