<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\LibraryPeekCard;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The card a poster on the library band's shelf opens on hover: the title's artwork, poster,
 * ratings, overview and links, the detail band's head shrunk.
 *
 * app/library-band fetches it from `/partials/title/{id}/peek` into the band's peek.
 *
 * @var LibraryPeekCard $card
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter
 */
$dateFormatter = $dateFormatter ?? null;
// Each fact is the parts of its line, which stand apart by a gap and read with commas in the tooltip.
$facts = array_filter([
    'Added' => $card->addedAt !== null && $dateFormatter !== null ? [$dateFormatter->relative($card->addedAt)] : [],
    'In the library' => $card->inLibrary,
    'Tracks' => $card->tracks,
], static fn(array $parts): bool => $parts !== []);
$heroImages = $card->backdrop->stamped(AssetVersionStamp::fromServer());
?>
<div class="library-stats-peek__hero" style="background-image:url(<?= ViewEscape::escape($heroImages[0]['url']); ?>)">
    <?php if (count($heroImages) > 1): ?>
        <?php
        $probeUrl = $heroImages[0]['url'];
        $probeNext = array_slice($heroImages, 1);
        require __DIR__ . '/backdrop-probe.php';
        ?>
    <?php endif; ?>
    <?php if ($card->sources !== []): ?>
        <span class="library-stats-peek__sources">
            <?php foreach ($card->sources as $source): ?>
                <a class="library-stats-peek__source" href="<?= ViewEscape::escape($source['url']); ?>" target="_blank" rel="noreferrer noopener"
                   data-tooltip="Open <?= ViewEscape::escape($card->title); ?> in <?= ViewEscape::escape($source['label']); ?>">
                    <?= StateDot::html(StateDotTone::Data, attributes: ['style' => '--state-dot-color: var(--' . $source['key'] . ', var(--accent))']) ?>
                    <?= ViewEscape::escape($source['label']); ?>
                </a>
            <?php endforeach; ?>
        </span>
    <?php endif; ?>
</div>

<div class="library-stats-peek__id">
    <span class="media-panel-poster<?= $card->isAlbum ? ' media-panel-poster--square' : ''; ?><?= $card->poster === '' ? ' media-panel-poster--empty' : ''; ?> library-stats-peek__poster">
        <?php if ($card->poster !== ''): ?>
            <span class="media-panel-poster__placeholder" aria-hidden="true"><?= Icon::ofNoPoster($card->isAlbum)->html() ?></span>
            <img src="<?= ViewEscape::escape($card->poster); ?>" alt="" data-action-error="detail-panel.poster-fallback">
        <?php else: ?>
            <?= Icon::ofNoPoster($card->isAlbum)->html() ?>
        <?php endif; ?>
    </span>
    <div class="library-stats-peek__heading">
        <h3 class="library-stats-peek__title"><?= ViewEscape::escape($card->title); ?></h3>
        <?php if ($card->meta !== []): ?>
            <div class="library-stats-peek__meta"><span class="parts"><?= LineParts::html($card->meta); ?></span></div>
        <?php endif; ?>
        <?php if ($card->ratings !== []): ?>
            <div class="library-stats-peek__ratings">
                <?php foreach ($card->ratings as $rating): ?>
                    <span class="library-stats-peek__rating"><?= Icon::Rating->html('library-stats-peek__star') ?> <b><?= ViewEscape::escape($rating['value']); ?></b> <?= ViewEscape::escape($rating['label']); ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="library-stats-peek__body">
    <?php if ($card->overview !== ''): ?>
        <p class="library-stats-peek__overview"><?= ViewEscape::escape($card->overview); ?></p>
    <?php endif; ?>
    <?php if ($facts !== []): ?>
        <dl class="library-stats-peek__facts">
            <?php foreach ($facts as $label => $value): ?>
                <dt><?= ViewEscape::escape($label); ?></dt>
                <dd class="parts parts--cut"<?= ValueTitle::attribute(implode(', ', $value)) ?>><?= LineParts::html($value); ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <?php if ($card->genres !== []): ?>
        <div class="library-stats-peek__genres">
            <?php foreach ($card->genres as $genre): ?>
                <?= Badge::html($genre, small: true) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="library-stats-peek__foot">
    <button type="button" class="btn btn--primary btn--sm" data-action="library-band.open-title"
            data-title-id="<?= (int) $card->titleId; ?>" data-title-path="<?= ViewEscape::path($card->titlePath); ?>"
            data-title-name="<?= ViewEscape::escape($card->title); ?>">
        <?= Icon::OpenInTable->html() ?> Open in the Table
    </button>
    <?php if ($card->sites !== []): ?>
        <span class="library-stats-peek__sites">
            <?php foreach ($card->sites as $site): ?>
                <a href="<?= ViewEscape::escape($site['url']); ?>" target="_blank" rel="noreferrer noopener"><?= ViewEscape::escape($site['label']); ?></a>
            <?php endforeach; ?>
        </span>
    <?php endif; ?>
</div>
