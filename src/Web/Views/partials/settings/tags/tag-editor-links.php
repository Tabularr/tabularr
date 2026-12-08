<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\ServarrTagName;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\MediaServer\MediaServerService;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TagConfirm;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;
use App\Web\Query\TagViewLink;

/**
 * The linked app tags of the tag editor, an island each link action answers with.
 *
 * Each link shows its connection, the app's name for the tag and the titles it pulled, with
 * its direction and Unlink. Unlink asks through `app/confirm`, which offers to clear the app
 * only for a link that pushes. Link an App Tag picks a connection, then an app tag of it
 * or a new name, which a link that pushes creates in the app. For Sonarr, Radarr and Lidarr
 * the field starts on the tag's label in the dashed form of `ServarrTagName`.
 *
 * A held link, whose tag id its app now names otherwise, no longer has, or that belongs to an app
 * with no tags at all, says so under its row and offers Keep New Name where there is a new name,
 * and Link Another Tag. Link Another Tag opens the same form, which then replaces it. A link whose
 * changes wait for the app after a try that did not reach it says how many titles wait and what
 * the last try said.
 *
 * @param TagEditorTag $editor
 * @param list<TagSyncConnection> $connections the connections a link can be made on
 * @param bool $adding whether Link an App Tag is open
 * @param TagSyncConnection|null $addConnection the connection a new link is being made on
 * @param list<array{name: string, titles: int}> $choices that connection's unlinked app tags
 * @param string $notice what the last action did
 * @param string $error why the last action was refused
 * @param bool $withTitles whether the Titles line rides along out of band, after a link action
 * @param TagViewLink|null $replaces the held link the new link takes the place of
 */

/** @var TagEditorTag $editor */
/** @var list<TagSyncConnection> $connections */
/** @var bool $adding */
/** @var TagSyncConnection|null $addConnection */
/** @var list<array{name: string, titles: int}> $choices */
/** @var string $notice */
/** @var string $error */
/** @var TagViewLink|null $replaces */
$replaces ??= null;
$titles = static fn(int $n): string => CountFormatter::withNoun($n, 'title', 'titles');
$tag = $editor->tag;
$base = '/partials/tags/editor/' . (int) $tag->id . '/links';
$post = '/ui/tags/editor/' . (int) $tag->id;
$vals = static fn(int $mappingId, string $direction = ''): string => ViewEscape::jsonAttribute(
    $direction === '' ? ['mapping_id' => $mappingId] : ['mapping_id' => $mappingId, 'direction' => $direction],
);
$directions = ['inbound' => 'Pull', 'bidirectional' => 'Both Ways'];
?>
<div id="ttag-editor-links" class="ttag-links">
    <?php if ($error !== ''): ?>
        <?= InlineStatus::html($error, StatusTone::Error, attributes: ['role' => 'alert'], extra: 'ttag-links-status') ?>
    <?php elseif ($notice !== ''): ?>
        <?= InlineStatus::html($notice, attributes: ['role' => 'status'], extra: 'ttag-links-status') ?>
    <?php endif; ?>
    <?php if ($editor->links === [] && !$adding): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?>No connection links to this tag. Rules and people assign it.<?= EmptyState::close('p') ?>
    <?php endif; ?>
    <?php foreach ($editor->links as $link): ?>
        <div class="ttag-link-row<?= $link->isHeld() ? ' ttag-link-row--held' : '' ?>">
            <?= ServiceMark::html($link->connectionType, 'sm') ?>
            <span class="ttag-link-connection"><?= ViewEscape::name($link->connectionName) ?></span>
            <code class="code-token code-token--clip"><?= ViewEscape::name($link->remoteName !== '' ? $link->remoteName : $link->remoteKey) ?></code>
            <span class="ttag-link-titles"><?= ViewEscape::escape($titles($link->titleCount)) ?></span>
            <span class="ttag-link-gap"></span>
            <?php if ($link->direction === 'outbound'): ?>
                <?= Badge::html('Push') ?>
            <?php else: ?>
                <div class="segmented-control segmented-control--sm ttag-link-direction" role="group" aria-label="Direction of the <?= ViewEscape::escape($link->connectionName) ?> link">
                    <?php foreach ($directions as $value => $name): ?>
                        <button type="button" class="segmented-control__item" aria-pressed="<?= $link->direction === $value ? 'true' : 'false' ?>"
                                hx-post="<?= ViewEscape::escape($post) ?>/links" hx-vals="<?= $vals($link->id, $value) ?>"
                                hx-target="#ttag-editor-links" hx-swap="outerHTML"><?= ViewEscape::name($name) ?></button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <button type="button" class="btn btn--icon btn--sm btn--ghost" data-tooltip="Unlink" aria-label="Unlink from <?= ViewEscape::escape($link->connectionName) ?>"
                    data-action="ttag.editor-unlink" data-unlink-url="<?= ViewEscape::escape($post) ?>/unlink" data-mapping-id="<?= (int) $link->id ?>"
                    data-confirm="<?= ViewEscape::jsonAttribute(TagConfirm::editorUnlink($editor, $link)) ?>"><?= Icon::UnlinkAppTag->html() ?></button>
        </div>
        <?php if ($link->isHeld()): ?>
            <div class="ttag-link-held">
                <?php
                // A number the app no longer has leaves no new name to keep, an app with no tags
                // at all says so, because every link to it is held at once, and a number another
                // tag holds now says what Keep New Name would send into that tag. A link to an app
                // with no tags at all still pulls, so a link that pulls says what that took here.
                $heldText = $link->appName === ''
                    ? ($link->appEmpty
                        ? sprintf(
                            '%s answered two tag refreshes in a row with no tags at all, so it no longer has tag %s “%s”, as happens when it was set up again. This link sends nothing until you link another connection tag once %s has its tags again, or unlink it.',
                            $link->connectionName,
                            $link->remoteKey,
                            $link->remoteName,
                            $link->connectionName,
                        ) . ($link->direction === 'outbound' ? '' : sprintf(
                            ' The titles that had this tag here only from %s no longer have it.',
                            $link->connectionName,
                        ))
                        : sprintf(
                            '%s no longer has tag %s “%s”. This link sends and pulls nothing until you link another connection tag or unlink it.',
                            $link->connectionName,
                            $link->remoteKey,
                            $link->remoteName,
                        ))
                    : sprintf(
                        '%s now names tag %s “%s” instead of “%s”. This link sends and pulls nothing until you keep it under the new name or link another connection tag.',
                        $link->connectionName,
                        $link->remoteKey,
                        $link->appName,
                        $link->remoteName,
                    ) . ($link->keepAdds > 0 ? sprintf(
                        ' Keep New Name also adds “%s” in %s to %s here that %s this tag.',
                        $link->appName,
                        $link->connectionName,
                        CountFormatter::withNoun($link->keepAdds, 'title', 'titles'),
                        $link->keepAdds === 1 ? 'has' : 'have',
                    ) : '');
                if ($link->waitingPushes > 0) {
                    $heldText .= sprintf(
                        ' %s %s for this tag to change in %s until then.',
                        CountFormatter::withNoun($link->waitingPushes, 'title', 'titles'),
                        $link->waitingPushes === 1 ? 'waits' : 'wait',
                        $link->connectionName,
                    );
                }
                ?>
                <?= InlineStatus::html($heldText, StatusTone::Warning, small: true, attributes: ['role' => 'status']) ?>
                <div class="ttag-link-actions">
                    <button type="button" class="btn btn--ghost btn--sm" hx-get="<?= ViewEscape::escape($base) ?>?connection=<?= (int) $link->connectionId ?>&amp;replace=<?= (int) $link->id ?>"
                            hx-target="#ttag-editor-links" hx-swap="outerHTML">Link Another Tag</button>
                    <?php if ($link->appName !== ''): ?>
                        <button type="button" class="btn btn--primary btn--sm" hx-post="<?= ViewEscape::escape($post) ?>/links/keep"
                                hx-vals="<?= ViewEscape::jsonAttribute(['mapping_id' => $link->id, 'name' => $link->appName]) ?>"
                                hx-target="#ttag-editor-links" hx-swap="outerHTML"><?= Icon::LinkAppTag->html() ?> Keep New Name</button>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif ($link->waitingPushes > 0 && $link->waitingReason !== ''): ?>
            <div class="ttag-link-held">
                <?= InlineStatus::html(sprintf(
                    '%s %s for this tag to change in %s, because the last try said: “%s”',
                    CountFormatter::withNoun($link->waitingPushes, 'title', 'titles'),
                    $link->waitingPushes === 1 ? 'waits' : 'wait',
                    $link->connectionName,
                    $link->waitingReason,
                ), StatusTone::Warning, small: true, attributes: ['role' => 'status']) ?>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($tag->isArchived): ?>
        <?= EmptyState::open(small: true, tag: 'p') ?>Restore the tag to link it to a connection.<?= EmptyState::close('p') ?>
    <?php elseif (!$adding): ?>
        <button type="button" class="btn btn--sm btn--ghost ttag-link-add" hx-get="<?= ViewEscape::escape($base) ?>?add=1" hx-target="#ttag-editor-links" hx-swap="outerHTML">
            <?= Icon::AddItem->html() ?> Link a Connection Tag
        </button>
    <?php elseif ($addConnection === null): ?>
        <div class="card card--sm ttag-link-form">
            <?php if ($connections === []): ?>
                <?= EmptyState::open(small: true, tag: 'p') ?>No Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is enabled.<?= EmptyState::close('p') ?>
            <?php endif; ?>
            <div class="ttag-link-connections" role="group" aria-label="Connection">
                <?php foreach ($connections as $connection): ?>
                    <button type="button" class="btn btn--ghost btn--sm btn--cut" hx-get="<?= ViewEscape::escape($base) ?>?connection=<?= (int) $connection->connectionId ?>"
                            hx-target="#ttag-editor-links" hx-swap="outerHTML"<?= ValueTitle::attribute($connection->name) ?>><?= ServiceMark::html($connection->type, 'sm') ?> <span class="btn__cut"><?= ViewEscape::name($connection->name) ?></span></button>
                <?php endforeach; ?>
            </div>
            <div class="ttag-link-actions">
                <button type="button" class="btn btn--ghost btn--sm" hx-get="<?= ViewEscape::escape($base) ?>" hx-target="#ttag-editor-links" hx-swap="outerHTML">Cancel</button>
            </div>
        </div>
    <?php else: ?>
        <?php
        $mediaServer = MediaServerService::tryFrom($addConnection->type) !== null;
        $suggested = $mediaServer ? $tag->label : ServarrTagName::fromLabel($tag->label);
        $known = false;
        foreach ($choices as $choice) {
            $known = $known || mb_strtolower($choice['name']) === mb_strtolower($suggested);
        }
        $direction = $known ? 'inbound' : 'bidirectional';
        $combo = [
            'name' => 'remote_name',
            'value' => $suggested,
            'allowFreeText' => true,
            'placeholder' => 'Tag name',
            'options' => array_map(
                static fn(array $choice): array => ['value' => $choice['name'], 'label' => $choice['name'], 'badge' => CountFormatter::format($choice['titles'])],
                $choices,
            ),
        ];
        ?>
        <div class="card card--sm ttag-link-form">
            <input type="hidden" name="connection_id" value="<?= (int) $addConnection->connectionId ?>">
            <?php if ($replaces !== null): ?>
                <input type="hidden" name="replaces_mapping_id" value="<?= (int) $replaces->id ?>">
            <?php endif; ?>
            <div class="ttag-link-row ttag-link-row--new">
                <?= ServiceMark::html($addConnection->type, 'sm') ?>
                <span class="ttag-link-connection"><?= ViewEscape::name($addConnection->name) ?></span>
                <div class="ttag-link-name" data-combo="<?= ViewEscape::jsonAttribute($combo) ?>"></div>
                <div class="segmented-control segmented-control--sm ttag-link-direction" role="radiogroup" aria-label="Direction of the new link">
                    <?php foreach ($directions as $value => $name): ?>
                        <input type="radio" class="segmented-control__input" id="ttag-link-direction-<?= ViewEscape::escape($value) ?>" name="direction" value="<?= ViewEscape::escape($value) ?>"<?= $direction === $value ? ' checked' : '' ?>><label class="segmented-control__item" for="ttag-link-direction-<?= ViewEscape::escape($value) ?>"><?= ViewEscape::name($name) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($replaces !== null): ?>
                <p class="ttag-link-hint"><?= ViewEscape::escape(sprintf(
                    'The new link replaces the link to “%s”. Titles that link pulled lose the tag unless the new link pulls them too.',
                    $replaces->remoteName,
                )) ?></p>
            <?php endif; ?>
            <p class="ttag-link-hint"><?= OptionLines::html('', [
                'Pull' => 'reads the tag from ' . $addConnection->name . '.',
                'Both Ways' => 'also adds it there to the titles that have it here, and creates a connection tag this list lacks with the first one.',
            ]) ?></p>
            <div class="ttag-link-actions">
                <button type="button" class="btn btn--ghost btn--sm" hx-get="<?= ViewEscape::escape($base) ?>" hx-target="#ttag-editor-links" hx-swap="outerHTML">Cancel</button>
                <button type="button" class="btn btn--primary btn--sm" hx-post="<?= ViewEscape::escape($post) ?>/links" hx-include="closest .ttag-link-form"
                        hx-target="#ttag-editor-links" hx-swap="outerHTML"><?= Icon::LinkAppTag->html() ?> Link</button>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php if (($withTitles ?? false) === true): ?>
    <?php $outOfBand = true; ?>
    <?php require __DIR__ . '/_tag-editor-titles.php'; ?>
<?php endif; ?>
