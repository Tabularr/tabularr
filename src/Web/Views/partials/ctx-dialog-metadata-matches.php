<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;

/**
 * Metadata Matches of one title, opened from the Edit submenu of the media detail panel's menu or
 * of the media table's right-click menu, and from Metadata Matches… on the panel's Overview.
 *
 * The dialog draws the match block Metadata Matches shares, `provider-match-block.php`, so each
 * provider's state, its candidates with their Details and Confirm, Search Match, Not on Provider,
 * and Clear Decision work here as they do there, and a Confirm lists where the record disagrees. An action draws the block again inside the dialog with a
 * line saying what it did, and raises the event the top bar count follows.
 *
 * @var int $titleId
 * @var list<array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<\App\MetadataProvider\Matching\MatchCandidate>}> $states
 * @var ModalArt|null $art The title's artwork, or null when it has none.
 * @var array<string, \App\Web\Presenters\ReviewMatchDetails> $detailsByService Each provider's Details for its candidates.
 */

$titleId = Cast::toInt($titleId ?? 0);
$art = ($art ?? null) instanceof ModalArt ? $art : null;
$notice = '';
$failed = false;
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="metadata-matches-heading">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title('Metadata Matches', Icon::ReviewMatches, id: 'metadata-matches-heading');
            $artActionsHtml = ModalChrome::help(HelpDialog::MetadataMatches, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']);
            require __DIR__ . '/modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <div class="modal-header__main modal-header__main--icon">
                    <?= ModalChrome::titleIcon(Icon::ReviewMatches) ?>
                    <?= ModalChrome::title('Metadata Matches', id: 'metadata-matches-heading') ?>
                </div>
                <?= ModalChrome::help(HelpDialog::MetadataMatches, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        <?php endif; ?>
        <div class="modal-body">
            <?php require __DIR__ . '/provider-match-block.php'; ?>
        </div>
    </div>
</div>
