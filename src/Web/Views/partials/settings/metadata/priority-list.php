<?php
declare(strict_types=1);

use App\Config\Model\MetadataSource;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\ViewEscape;

/**
 * The metadata source priority list of the Metadata settings page: a ranked list of
 * the {@see MetadataSource} cases that have a connection, highest first, rendered from
 * the enum. `app/settings-metadata-priority` only moves opaque rows and writes the resulting
 * order into the hidden `precedence` field, which the page's Save button posts when the order
 * changed, so it never names a source and cannot fall behind one.
 *
 * A source whose media server type names no icon shows the letter tile, as the connections
 * table does.
 *
 * A source with no enabled connection is not listed, because it contributes nothing
 * until one exists. The server appends the omitted cases when it stores an order, so the
 * list grows back once a connection is added.
 *
 * @var list<MetadataSource> $metadata_precedence Effective order, highest first.
 * @var array<string, int> $metadata_source_counts Source value to configured, enabled connection count.
 * @var array{reading: int, of: int} $metadata_nfo_paths How many library paths read their NFO files.
 */

/** @var list<MetadataSource> $precedence */
$precedence = is_array($metadata_precedence ?? null) ? $metadata_precedence : [];
/** @var array<string, int> $counts */
$counts = is_array($metadata_source_counts ?? null) ? $metadata_source_counts : [];

/** @var array{reading: int, of: int} $nfoPaths */
$nfoPaths = is_array($metadata_nfo_paths ?? null) ? $metadata_nfo_paths : ['reading' => 0, 'of' => 0];

// mediainfo reads the files themselves, so "no connection" is not a gap for it. NFO files are
// listed once a library path reads them.
$listed = MetadataSource::listed($precedence, $counts);
$total = count($listed);
?>
<input type="hidden" name="precedence" data-settings-post-changed data-metadata-order-of="metadata-priority-list"
       value="<?= ViewEscape::escape(implode(',', array_map(static fn(MetadataSource $source): string => $source->value, $listed))) ?>">
<ol id="metadata-priority-list" class="metadata-priority-list">

    <?php foreach ($listed as $index => $source):
        $rank = $index + 1; ?>
        <li class="metadata-priority-row" data-metadata-source="<?= ViewEscape::escape($source->value) ?>">
            <?= Badge::html((string) (int) $rank, BadgeTone::Accent, attributes: ['data-metadata-rank' => true, 'aria-hidden' => 'true']) ?>
            <?= ServiceMark::html($source->value) ?>
            <div class="metadata-priority-text">
                <span class="metadata-priority-name"><?= ViewEscape::escape($source->label()) ?></span>
                <span class="metadata-priority-desc"><?= OptionName::marked($source->descriptionFor($nfoPaths['reading'], $nfoPaths['of'])) ?></span>
            </div>
            <div class="metadata-priority-move">
                <button type="button" class="btn btn--sm btn--icon btn--ghost" data-metadata-move="up"
                        data-tooltip="Move <?= ViewEscape::escape($source->label()) ?> up"
                        aria-label="Move <?= ViewEscape::escape($source->label()) ?> up"
                    <?= $rank === 1 ? 'disabled' : '' ?>>
                    <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn--sm btn--icon btn--ghost" data-metadata-move="down"
                        data-tooltip="Move <?= ViewEscape::escape($source->label()) ?> down"
                        aria-label="Move <?= ViewEscape::escape($source->label()) ?> down"
                    <?= $rank === $total ? 'disabled' : '' ?>>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
            </div>
        </li>
    <?php endforeach; ?>
</ol>
