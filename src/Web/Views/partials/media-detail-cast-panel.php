<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\MediaDetailCastPanel;
use App\Web\Presenters\ViewEscape;

/**
 * @var \App\Web\Repositories\TitleCast $cast The bounded actor list and stored total.
 */
$remaining = max(0, $cast->total - count($cast->members));
?>
<div class="chip-tooltip-title-row">
    <span class="chip-tooltip-title">Cast</span>
    <span class="chip-tooltip-caption"><?= ViewEscape::escape(CountFormatter::withNoun($cast->total, 'actor', 'actors')) ?></span>
</div>
<div class="detail-cast-list">
    <?php foreach ($cast->members as $member): ?>
        <div class="detail-cast-row">
            <div class="detail-cast-photo">
                <span class="detail-cast-initials" aria-hidden="true"><?= ViewEscape::escape(MediaDetailCastPanel::initials($member->name)) ?></span>
                <?php if ($member->hasPhoto): ?>
                    <img class="detail-cast-image" src="<?= ViewEscape::escape(MediaDetailCastPanel::photoUrl($member)) ?>" loading="lazy" alt="" data-action-error="detail-panel.cast-photo-fallback">
                <?php endif; ?>
            </div>
            <div class="detail-cast-text">
                <a class="detail-cast-name" href="<?= ViewEscape::escape(MediaDetailCastPanel::filterUrl($member->name)) ?>"><?= ViewEscape::escape($member->name) ?></a>
                <?php if ($member->characterName !== ''): ?>
                    <span class="detail-cast-character"><?= ViewEscape::escape($member->characterName) ?></span>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php if ($remaining > 0): ?>
    <div class="detail-cast-more"><?= ViewEscape::escape((string) $remaining) ?> more stored</div>
<?php elseif ($cast->total === 0): ?>
    <div class="detail-cast-more">No cast stored.</div>
<?php endif; ?>
