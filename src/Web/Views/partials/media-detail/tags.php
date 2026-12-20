<?php
declare(strict_types=1);

use App\Library\TitleTags\Models\TitleTag;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\TitleTagGroups;
use App\Web\Presenters\ViewEscape;

/**
 * The sheet's Tags pane, fetched on its first open: the title's tags in one group per source.
 *
 * Your Tags lead, the tags a person gave last, with Edit, which opens the title tag editor. A
 * connection's group shows the app tags its links bring in as chips, each a filter on the table as
 * on the band, and its own tags that no link maps as plain badges. Each chip's tooltip names the
 * tag's last change, and each group's note says where its tags come from.
 *
 * @var TitleTagGroups $groups
 * @var int $mediaTitleId
 * @var array<int, string> $tagTooltips each tag's last change, by tag id
 */
$tagTooltips = $tagTooltips ?? [];
?>
<div class="media-detail__tag-groups">
    <?php foreach ($groups->groups as $group): ?>
        <section class="media-detail__tag-group" data-tag-group="<?= ViewEscape::escape($group['key']) ?>">
            <h5 class="media-detail__list-heading">
                <?php if ($group['type'] !== ''): ?>
                    <?= StateDot::html(StateDotTone::Data, attributes: ['style' => '--state-dot-color: var(--' . $group['type'] . ', var(--accent))']) ?>
                <?php endif; ?>
                <?= ViewEscape::escape($group['heading']) ?>
                <span class="media-detail__muted"><?= count($group['tags']) + count($group['plain']) ?></span>
                <?php if ($group['editable']): ?>
                    <button type="button" class="btn btn--xs media-detail__block-end" data-action="media-panel.edit-tags" data-title-id="<?= $mediaTitleId ?>">
                        <?= Icon::EditItem->html() ?> Edit
                    </button>
                <?php endif; ?>
            </h5>
            <?php if ($group['tags'] !== [] || $group['plain'] !== []): ?>
                <div class="media-detail__tag-list">
                    <?php foreach ($group['tags'] as $effective): ?>
                        <?= TitleTagChip::render(
                            $effective->tag,
                            href: TitleTag::filterUrl($effective->tag->tagKey),
                            automatic: !$effective->givenByAPerson(),
                            tooltip: $tagTooltips[$effective->tag->id] ?? '',
                        ) ?>
                    <?php endforeach; ?>
                    <?php foreach ($group['plain'] as $label): ?>
                        <?= Badge::html($label, small: true) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <p class="media-detail__note"><?= OptionName::marked($group['note']) ?></p>
        </section>
    <?php endforeach; ?>
</div>
