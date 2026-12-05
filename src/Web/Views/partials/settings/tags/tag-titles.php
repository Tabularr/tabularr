<?php

declare(strict_types=1);

use App\Core\TitlePage;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\DataTable;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/** @var TitleTag $tag */
/** @var list<array{id: int, title: string, year: int|null, files: int}> $titles */
/** @var int $totalTitles */
$base = TitleTag::filterUrl($tag->tagKey);
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-titles-dialog" role="dialog" aria-modal="true" aria-labelledby="ttag-titles-title">
        <div class="modal-header">
            <?= ModalChrome::title($tag->label . ' Titles', id: 'ttag-titles-title') ?>
            <?= ModalChrome::help(HelpDialog::TagTitles, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body breakdown-body">
            <?php if ($titles === []): ?>
                <?= EmptyState::open() ?>No titles have this tag.<?= EmptyState::close() ?>
            <?php else: ?>
                <div class="breakdown-meta"><span>Showing <?= ViewEscape::escape(CountFormatter::format(count($titles))) ?> of <?= ViewEscape::escape(CountFormatter::withNoun($totalTitles, 'title', 'titles')) ?></span></div>
                <div class="breakdown-scroll">
                    <table class="data-table data-table--sm data-table--sticky ttag-titles">
                        <thead><tr>
                            <?= DataTable::sortHead('Title', 'asc', attributes: ['data-ttag-title-sort' => 'title'], defaultDirection: 'asc') ?>
                            <?= DataTable::sortHead('Year', null, class: 'data-table__num', attributes: ['data-ttag-title-sort' => 'year']) ?>
                            <?= DataTable::sortHead('Files', null, class: 'data-table__num', attributes: ['data-ttag-title-sort' => 'files']) ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($titles as $title): ?>
                            <?php $name = $title['title'] !== '' ? $title['title'] : 'Untitled'; ?>
                            <?php $year = $title['year'] === null ? '' : (string) $title['year']; ?>
                            <tr data-title="<?= ViewEscape::escape($name) ?>" data-year="<?= ViewEscape::escape($year) ?>" data-files="<?= (int) $title['files'] ?>" data-id="<?= (int) $title['id'] ?>">
                                <td class="data-table__fill"<?= ValueTitle::attribute($name) ?>><a class="ttag-title-link" href="<?= ViewEscape::escape(TitlePage::path($title['id'], $title['title'])) ?>"><?= ViewEscape::escape($name) ?></a></td>
                                <td class="data-table__num"><?= $title['year'] === null ? '–' : (int) $title['year'] ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($title['files'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Close</button><a class="btn btn--primary" href="<?= ViewEscape::escape($base) ?>">Show in Library</a></div>
    </div>
</div>
