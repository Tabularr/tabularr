<?php

declare(strict_types=1);

/**
 * The title's details at the foot of the detail sheet's Overview.
 *
 * The sheet renders their heading and a loading line, and this partial replaces the loading
 * line on the Overview's first open. Each table is a column of its own, narrow enough that a
 * value sits near its label: what the title is and what the library holds of it, then the
 * format and language counts across its files. An album ends with what the NFO files of its artists say,
 * whole, each artist under their name.
 *
 * @var \App\Web\Presenters\MediaDetailTitlePanel $panel
 * @var \App\Web\Presenters\MetadataChoicesPanel|null $metadataChoices What a person chose for the title.
 * @var \App\Web\Repositories\AlbumArtistTexts|null $albumArtists What the NFO files of an album's artists say.
 * @var string $tablesHtml Prebuilt fact and count tables from DetailStatTables.
 */

use App\Web\Presenters\Badge;
use App\Web\Presenters\DetailStatTables;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MetadataChoicesPanel;
use App\Web\Presenters\ViewEscape;

/** @var \App\Web\Presenters\MediaDetailTitlePanel $panel */
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var MetadataChoicesPanel|null $metadataChoices */
$metadataChoices = $metadataChoices ?? null;
/** @var \App\Web\Repositories\AlbumArtistTexts|null $albumArtists */
$albumArtists = $albumArtists ?? null;
$tablesHtml = DetailStatTables::facts($panel->about, $dateFormatter, 'About', hug: true)
    . DetailStatTables::facts($panel->library, $dateFormatter, 'Library', hug: true)
    . implode('', array_map(DetailStatTables::counts(...), $panel->counts));
?>
<?php if ($metadataChoices !== null && $metadataChoices->chosen !== ''): ?>
    <dl class="media-detail__facts media-detail__choices">
        <dt>Metadata Choices</dt>
        <dd>
            <?= ViewEscape::escape($metadataChoices->chosen) ?>
            <button type="button" class="btn btn--link" data-action="metadata-choices.open" data-title-id="<?= (int) $metadataChoices->titleId ?>">Change</button>
        </dd>
    </dl>
<?php endif; ?>
<div class="detail-source-grid"><?= $tablesHtml ?></div>
<?php foreach ($albumArtists?->all() ?? [] as $artist): ?>
    <section class="media-detail__artist-text">
        <div class="media-detail__block-head"><span class="media-detail__eyebrow"><?= ViewEscape::escape($artist->name) ?></span></div>
        <?php if ($artist->dates() !== []): ?>
            <div class="media-detail__meta"><span class="parts"><?= LineParts::html($artist->dates()) ?></span></div>
        <?php endif; ?>
        <?php if ($artist->biography !== ''): ?>
            <p class="media-detail__summary media-detail__summary--whole"><?= ViewEscape::escape($artist->biography) ?></p>
        <?php endif; ?>
        <?php if ($artist->genres !== []): ?>
            <div class="media-detail__genres"><?php foreach ($artist->genres as $genre): ?><?= Badge::html($genre, small: true) ?><?php endforeach; ?></div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
