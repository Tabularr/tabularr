<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;

/**
 * The side by side list of a series in one episode order, in a dialog. The body draws itself
 * again when a person picks an order or answers for a file, and the footer sets the order shown
 * in Tabularr or in Plex.
 *
 * @var int $titleId
 * @var ModalArt|null $art The series' artwork, or null for the plain header.
 * @var array{title: string, service: string, provider: string, value: string, lines: list<\App\Web\Presenters\EpisodeOrderLine>, rows: list<\App\Web\Presenters\EpisodeCompareRow>, free: list<array{value: string, label: string}>, held: list<array{value: string, label: string}>, answered: bool, usedInTabularr: bool, servers: list<\App\Web\Presenters\EpisodeCompareServer>, usedBy?: array<string, list<\App\Web\Presenters\EpisodeOrderUser>>} $compared
 */
$art = ($art ?? null) instanceof ModalArt ? $art : null;
?>
<div class="modal-backdrop" id="episode-compare-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="episode-compare-title">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title(HelpDialog::CompareEpisodes->title(), Icon::CompareVersions, 'episode-compare-title');
            $artActionsHtml = ModalChrome::help(HelpDialog::CompareEpisodes, $helpTopics ?? null) . ModalChrome::close('Close', ['data-action' => 'modal.remove']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <?= ModalChrome::title($compared['title'], Icon::CompareVersions, 'episode-compare-title') ?>
                <div class="modal-header__actions">
                    <?= ModalChrome::help(HelpDialog::CompareEpisodes, $helpTopics ?? null) ?>
                    <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="modal-body modal-body--scrollable" id="episode-compare-body">
            <?php require __DIR__ . '/episode-compare-body.php'; ?>
        </div>
        <?php require __DIR__ . '/episode-compare-footer.php'; ?>
    </div>
</div>
