<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Core\Files\WriteRefusal;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MetadataSourcesLine;
use App\Web\Presenters\ProviderCredit;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The detail band: the poster, three lines on the left and the links on the right. The title
 * has its line to itself, so its copy button never pushes anything, and its facts and the
 * location follow under it.
 *
 * Required by partials/media-detail-panel.php, whose variables it reads. Each part a band
 * option can hide carries the hook the panel shell's data attribute hides it by, in
 * media-detail-panel.css.
 *
 * @var bool $showPoster
 * @var string $poster
 * @var bool $isAlbum
 * @var string $titleName
 * @var list<string> $alternateTitles
 * @var string $artist
 * @var string $mediaTypeLabel
 * @var string $contentRating
 * @var list<array{label: string, value: string, logo: string}> $ratings
 * @var int $mediaTitleId
 * @var string $titleTagLaneHtml
 * @var string $code
 * @var string $libraryName
 * @var list<string> $libraryFolders
 * @var list<string> $locationParts
 * @var string $folderPath
 * @var callable(string): string $showPath
 * @var callable(string, string, string, string=): string $copySlot
 * @var list<array{key: string, label: string, url: string}> $sources
 * @var list<array{key: string, label: string, url: string}> $bandSources
 * @var array<string, int> $metadataSources
 * @var array<string, string> $metadataPages
 * @var list<array{label: string, url: string, id: string, logo: string, entity: string, provider_enabled: bool, named_by: string, declined_label: string}> $idChips
 * @var array<string, string> $tabs
 * @var array<string, int> $tabCounts
 * @var list<string> $fileSummary
 * @var list<string> $tracksSummary
 * @var array<string, mixed> $detail
 * @var bool $titleEpisodeOrders Whether a media server with episode orders holds the title as a series.
 * @var list<array{connection_id: int, name: string, type: string}> $titleEditConnections
 * @var array{files: int, volumes: int} $titleFolderCounts
 * @var string $titleCommandsSummary
 * @var WriteRefusal|null $titleWriteRefusal
 * @var string $titlePath
 * @var bool $isFileView
 * @var callable(string): string $sourceDot
 * @var string $posterFallback
 */
?>
<div class="media-detail__band">
    <?php if ($showPoster): ?>
        <div class="media-panel-poster<?= $isAlbum ? ' media-panel-poster--square' : ''; ?><?= $poster === '' ? ' media-panel-poster--empty' : ''; ?> media-detail__poster">
            <?php if ($poster !== ''): ?>
                <span class="media-panel-poster__placeholder" aria-hidden="true"><?= Icon::ofNoPoster($isAlbum)->html() ?></span>
                <span class="chip-tooltip-host chip-tooltip-host--image" role="button" aria-label="Enlarge <?= $isAlbum ? 'album cover' : 'poster'; ?>">
                    <img class="media-detail__poster-image" src="<?= ViewEscape::escape($poster); ?>"
                         data-action-error="detail-panel.poster-fallback"<?= $posterFallback !== '' ? ' data-fallback-src="' . ViewEscape::escape($posterFallback) . '"' : '' ?>
                         alt="<?= $isAlbum ? 'Album cover' : 'Poster'; ?> for <?= ViewEscape::escape($titleName); ?>">
                    <span class="chip-tooltip chip-tooltip--image" aria-hidden="true">
                        <img class="chip-tooltip-image" src="<?= ViewEscape::escape($poster); ?>" alt="">
                    </span>
                </span>
            <?php else: ?>
                <?= Icon::ofNoPoster($isAlbum)->html() ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="media-detail__info">
        <div class="media-detail__line">
            <?php
            // The title's slot reaches over the room after the title, up to what follows it.
            $titleSlotClass = 'media-detail__title-slot' . match (true) {
                $alternateTitles !== [] => ' media-detail__title-slot--aka',
                $isAlbum && $artist !== '' => ' media-detail__title-slot--artist',
                default => '',
            };
            ?>
            <?= $copySlot('<h2 class="media-detail__title"' . ValueTitle::attribute($titleName) . '>' . ViewEscape::escape($titleName) . '</h2>', $titleName, 'Copy the title', $titleSlotClass) ?>
            <?php if ($alternateTitles !== []): ?>
                <?php // app/tooltip-edge opens the list on hover, and pins it on a click or Enter.?>
                <span class="chip-tooltip-host media-detail__aka" role="button" aria-label="Alternate titles" aria-haspopup="true">
                    <?= Icon::AlternateTitles->html('media-detail__aka-icon') ?>
                    <span class="chip-tooltip" aria-hidden="true">
                        <span class="chip-tooltip-title">Alternate Titles</span>
                        <span class="media-detail__aka-list">
                            <?php foreach ($alternateTitles as $alternateTitle): ?>
                                <span class="media-detail__aka-name"><?= ViewEscape::name($alternateTitle) ?></span>
                            <?php endforeach; ?>
                        </span>
                    </span>
                </span>
            <?php endif; ?>
            <?php if ($isAlbum && $artist !== ''): ?>
                <span class="media-detail__artist"><?= ViewEscape::escape($artist); ?></span>
            <?php endif; ?>
        </div>

        <?php // A line with nothing to show is left out.?>
        <?php if ($mediaTypeLabel !== '' || !empty($detail['release_year']) || $contentRating !== '' || $ratings !== [] || $mediaTitleId > 0): ?>
        <div class="media-detail__line media-detail__line--facts">
            <?php if ($mediaTypeLabel !== '' || !empty($detail['release_year']) || $contentRating !== ''): ?>
                <span class="media-detail__badges">
                    <?php if ($mediaTypeLabel !== ''): ?>
                        <?= Badge::html($mediaTypeLabel, BadgeTone::Overlay, small: true); ?>
                    <?php endif; ?>
                    <?php if (!empty($detail['release_year'])): ?>
                        <?= Badge::html(Cast::toString($detail['release_year']), BadgeTone::Overlay, small: true); ?>
                    <?php endif; ?>
                    <?php if ($contentRating !== ''): ?>
                        <?= Badge::html($contentRating, BadgeTone::Overlay, small: true); ?>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
            <?php if ($ratings !== []): ?>
                <span class="media-detail__ratings" data-band-part="ratings">
                    <?php foreach (array_slice($ratings, 0, 2) as $entryRating): ?>
                        <span class="media-detail__rating"><?= Icon::Rating->html('media-detail__star') ?><b><?= ViewEscape::escape($entryRating['value']) ?></b> <?= ViewEscape::escape($entryRating['label']) ?></span>
                    <?php endforeach; ?>
                </span>
            <?php endif; ?>
            <?php if ($mediaTitleId > 0): ?>
                <span class="media-detail__tags" data-band-part="title-tags"><?= $titleTagLaneHtml ?></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($code !== '' || $libraryName !== '' || $locationParts !== []): ?>
        <div class="media-detail__line media-detail__line--location">
            <?php if ($code !== ''): ?>
                <span class="media-detail__code"><?= ViewEscape::escape($code) ?></span>
            <?php endif; ?>
            <?php if ($libraryName !== ''): ?>
                <span class="media-detail__library"><?= ViewEscape::escape($libraryName) ?></span>
            <?php endif; ?>
            <?php if ($locationParts !== []): ?>
                <span class="media-detail__location media-detail__location--short" data-band-part="location-short">
                    <?php
                    $separator = Icon::PathSeparator->html('media-detail__crumb-sep');
                    if ($libraryName !== '') {
                        echo Icon::PathSeparator->html('media-detail__crumb-sep media-detail__crumb-sep--lead');
                    }
                    foreach ($libraryFolders as $libraryFolder) {
                        echo '<span class="media-detail__library media-detail__library--folder">' . ViewEscape::escape($libraryFolder) . '</span>' . $separator;
                    }
                    $crumbs = [];
                    foreach ($locationParts as $part) {
                        $crumbs[] = '<span class="media-detail__crumb">' . ViewEscape::escape($part) . '</span>';
                    }
                    echo $copySlot(implode($separator, $crumbs), $folderPath, 'Copy the folder path');
                    ?>
                </span>
                <span class="media-detail__location media-detail__location--full" data-band-part="location-full">
                    <?= $copySlot('<span class="media-detail__crumb">' . ViewEscape::escape($showPath($folderPath)) . '</span>', $folderPath, 'Copy the folder path') ?>
                </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="media-detail__side">
        <div class="media-detail__links">
            <?php if ($bandSources !== []): ?>
                <span class="media-detail__connections" data-band-part="connections">
                    <?php foreach ($bandSources as $source): ?>
                        <a class="media-detail__connection" href="<?= ViewEscape::escape($source['url']) ?>"
                           target="_blank" rel="noreferrer noopener"
                           style="--media-detail-connection: var(--<?= ViewEscape::escape($source['key']) ?>, var(--accent))"
                           data-tooltip="Open <?= ViewEscape::escape($titleName) ?> in <?= ViewEscape::escape($source['label']) ?>"><i class="fa-solid fa-arrow-up-right-from-square media-detail__connection-glyph" aria-hidden="true"></i><?= ViewEscape::escape($source['label']) ?></a>
                    <?php endforeach; ?>
                </span>
            <?php endif; ?>
            <span class="media-detail__tools">
                <span class="media-detail__tool">
                    <button type="button" class="btn btn--overlay btn--sm btn--icon"
                            data-action="media-panel.toggle-options" aria-haspopup="dialog" aria-expanded="false"
                            aria-controls="media-panel-options" data-tooltip="What the band shows" aria-label="Band options">
                        <?= Icon::Options->html() ?>
                    </button>
                </span>
                <?php if ($mediaTitleId > 0): ?>
                    <?php /*
                        The title commands. app/title-tag-panel opens them as a menu built with the
                        right-click menu's builder, from what this button carries. Each command
                        covers the whole title, because this band also shows a file, and the
                        title's folder carries its library's write refusal as a folder row would.
                    */ ?>
                    <span class="media-detail__tool">
                        <button type="button" class="btn btn--overlay btn--sm btn--icon"
                                data-action="title-commands.open" aria-haspopup="menu" aria-expanded="false"
                                data-tooltip="Title commands" aria-label="Title commands"
                                data-media-title-id="<?= $mediaTitleId ?>"
                                data-title-name="<?= ViewEscape::escape($titleName) ?>"
                                data-title-path="<?= ViewEscape::path($titlePath) ?>"
                                data-title-summary="<?= ViewEscape::escape($titleCommandsSummary) ?>"
                                data-title-file-count="<?= (int) $titleFolderCounts['files'] ?>"
                                data-title-edit-connections="<?= ViewEscape::jsonAttribute($titleEditConnections) ?>"
                                data-title-episode-orders="<?= $titleEpisodeOrders ? '1' : '0' ?>"
                                data-title-matches="<?= ($kind ?? null) === MediaKind::Movie || ($kind ?? null) === MediaKind::Series ? '1' : '0' ?>"
                                data-file-view="<?= $isFileView ? '1' : '0' ?>"
                                <?= $titleWriteRefusal === WriteRefusal::LibraryReadOnly || $titleWriteRefusal === WriteRefusal::LibraryNotWritable ? 'data-read-only="1"' : '' ?>
                                <?= $titleWriteRefusal === WriteRefusal::LibraryNotWritable ? 'data-not-writable="1"' : '' ?>>
                            <?= Icon::MoreActions->html() ?>
                        </button>
                    </span>
                <?php endif; ?>
                <?php // Back to the library band, outermost, where the selection band has Clear Selection, past a divider that sets it apart from the tools.?>
                <span class="media-detail__tools-divider" aria-hidden="true"></span>
                <span class="media-detail__tool">
                    <button type="button" class="btn btn--overlay btn--sm btn--icon" data-action="detail-panel.back"
                            data-tooltip="Back to the library (Esc)" aria-label="Back to the library">
                        <?= Icon::Close->html() ?>
                    </button>
                </span>
            </span>
        </div>
        <?php if ($idChips !== []): ?>
            <div class="media-detail__ids" data-band-part="ids">
                <?php foreach ($idChips as $site): ?>
                    <?php if ($site['entity'] !== ''): ?>
                        <a class="media-detail__id" href="<?= ViewEscape::escape($site['url']) ?>" target="_blank" rel="noreferrer noopener"
                           data-tooltip="Open the <?= ViewEscape::escape(strtolower($site['entity'])) ?> on MusicBrainz"><span class="media-detail__id-site">MusicBrainz</span><?= ViewEscape::escape($site['entity']) ?></a>
                    <?php else: ?>
                        <?php // A site whose metadata provider has an enabled connection leads with the provider's dot.?>
                        <span class="media-detail__id<?= $site['provider_enabled'] ? ' media-detail__id--provider" style="--media-detail-connection: var(--' . ViewEscape::escape($site['logo']) . ', var(--accent))' : '' ?>">
                            <?php // A provider the person marked the title as not on shows the media manager's id, labeled as the manager's.?>
                            <?php $declinedNote = $site['named_by'] !== '' ? '. ' . $site['named_by'] . ' names this ID, and you marked the title as not on ' . $site['declined_label'] . ', so it is not a match.' : ''; ?>
                            <a href="<?= ViewEscape::escape($site['url']) ?>" target="_blank" rel="noreferrer noopener"
                               data-tooltip="Open on <?= ViewEscape::escape($site['label'] . $declinedNote) ?>" class="media-detail__id-site"><?= ViewEscape::escape(($site['named_by'] !== '' ? $site['named_by'] . "'s " : '') . $site['label']) ?></a>
                            <?php if ($site['id'] !== ''): ?>
                                <span class="media-detail__id-number" data-band-part="id-numbers"><?= ViewEscape::escape($site['id']) ?></span>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="media-detail__foot">
        <div class="tabs tabs--header media-detail__tabs" role="tablist" aria-label="<?= ViewEscape::escape($titleName) ?>">
            <?php foreach ($tabs as $tabKey => $tabLabel): ?>
                <button type="button" role="tab" class="tabs__tab" id="media-detail-tab-<?= ViewEscape::escape($tabKey) ?>"
                        aria-selected="false" aria-controls="media-detail-pane-<?= ViewEscape::escape($tabKey) ?>"
                        data-action="media-panel.tab" data-tab="<?= ViewEscape::escape($tabKey) ?>"><?= ViewEscape::escape($tabLabel) ?>
                    <?php if (isset($tabCounts[$tabKey])): ?>
                        <span class="tabs__count" data-band-part="tab-counts"><?= ViewEscape::escape(CountFormatter::format($tabCounts[$tabKey])) ?></span>
                    <?php endif; ?>
                    <?php if ($tabKey === 'file' && $fileSummary !== []): ?>
                        <span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><?= LineParts::html($fileSummary) ?></span></span>
                    <?php elseif ($tabKey === 'tracks' && $tracksSummary !== []): ?>
                        <span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><?= LineParts::html($tracksSummary) ?></span></span>
                    <?php elseif ($tabKey === 'sources'): ?>
                        <span class="tabs__summary" data-band-part="tab-summaries" aria-hidden="true">
                            <?php foreach ($sources as $source): ?><?= $sourceDot($source['key']) ?><?php endforeach; ?>
                        </span>
                    <?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>
        <?php
        // The sources the title's details came from, at the band's bottom right beside the tabs.
        // Each name is a part that never wraps inside, so the line breaks only between names.
        $metadataNames = MetadataSourcesLine::names($metadataSources, $metadataPages);
        ?>
        <?php if ($metadataNames !== []): ?>
            <div class="media-detail__metadata">
                <p class="media-detail__metadata-line">
                    <?php foreach ($metadataNames as $metadataIndex => $metadataSource): ?>
                        <?php $joiners = MetadataSourcesLine::joiners($metadataIndex, count($metadataNames)); ?>
                        <span class="media-detail__metadata-part"><?php if ($metadataIndex === 0): ?><span class="media-detail__metadata-word" data-tooltip="<?= ViewEscape::escape(MetadataSourcesLine::TOOLTIP) ?>">Metadata</span> from <?php endif; ?><?= ViewEscape::escape($joiners['before']) ?><?php if ($metadataSource['url'] !== ''): ?><?= ProviderCredit::link($metadataSource['name'], $metadataSource['url'], $metadataSource['tooltip']) ?><?php else: ?><span class="media-detail__metadata-name" data-tooltip="<?= ViewEscape::escape($metadataSource['tooltip']) ?>"><?= ViewEscape::escape($metadataSource['name']) ?></span><?php endif; ?><?= ViewEscape::escape($joiners['after']) ?></span>
                    <?php endforeach; ?>
                </p>
            </div>
        <?php endif; ?>
    </div>
</div>
