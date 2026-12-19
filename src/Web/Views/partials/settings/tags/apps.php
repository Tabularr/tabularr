<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;

/**
 * The app cards of the Title Tags page, an HTMX island.
 *
 * One card per Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby connection: its mode as a segmented control,
 * Sync now while it is on, the gear that opens its sync settings, how many of the app's tags
 * are linked here, and when it last synced or what stopped it. A mode change and Sync now answer with this island again, so
 * the card they concern shows their refusal or their notice.
 *
 * Every control that answers with this island syncs on it with `replace`. A second click
 * aborts the first request, because the first answer would replace the card the second
 * click came from, and htmx cannot place an answer for a button no longer on the page.
 *
 * @param TagPageSummary $summary
 * @param array<int, string> $errors connection id to a refusal its card shows
 * @param array<int, string> $notices connection id to a status its card shows
 * @param bool $swapHeader also update the page header's counts out of band
 * @param bool $closeDialog also empty the dialog anchor, after a dialog saves or confirms
 * @param bool $outOfBand swap the island out of band, in the answer to an action on the pane
 * @param DateFormatter $dateFormatter template global
 */

/** @var TagPageSummary $summary */
/** @var array<int, string> $errors */
/** @var array<int, string> $notices */
$errors ??= [];
$notices ??= [];
$swapHeader = (bool) ($swapHeader ?? false);
$closeDialog = (bool) ($closeDialog ?? false);
$outOfBand = (bool) ($outOfBand ?? false);
$plural = static fn(int $n, string $one, string $many): string => CountFormatter::withNoun($n, $one, $many);
/** @var DateFormatter|null $dates */
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$modes = [TagSyncMode::Off->value => 'Off', TagSyncMode::Review->value => 'Review', TagSyncMode::Automatic->value => 'Automatic'];

require __DIR__ . '/_header-sub.php';
/** @var callable(TagPageSummary): string $headerSub */
?>
<div id="ttag-apps" class="ttag-apps"<?= $outOfBand ? ' hx-swap-oob="true"' : '' ?>
     hx-get="/partials/tags/apps"
     hx-target="this" hx-disinherit="hx-target" hx-trigger="titleTagsChanged from:body delay:500ms, title-tags-refresh from:body, live-updates-opened from:body"
     hx-swap="outerHTML" data-live-morph>
    <?php if ($summary->connections === []): ?>
        <?php // It states what is true until a connection is added, so it is no tip a person dismisses.?>
        <div class="ttag-apps__none">
            <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <span>No Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on. To sync the tags of one of them, add a connection to it on the <?= AppLink::html(SettingsDestination::Connections) ?> page, or turn on a connection that is already there.</span>
            <?= Callout::close() ?>
        </div>
    <?php endif; ?>
    <?php foreach ($summary->connections as $card): ?>
        <?php
        /** @var TagConnectionSummary $card */
        $id = $card->connectionId;
        $mode = $card->mode;
        $lastError = $card->lastError;
        $state = $card->state();
        $stateName = match ($state) {
            'error' => 'Last sync failed',
            'automatic' => 'Automatic',
            'review' => 'Review',
            default => 'Off',
        };
        $noun = [$card->tagNoun(), $card->tagNoun(2)];
        $count = $mode === TagSyncMode::Off && $card->linkCount === 0
            ? $plural($card->catalogCount, $noun[0], $noun[1])
            : CountFormatter::format($card->linkedInCatalog()) . ' of ' . $plural($card->catalogCount, $noun[0], $noun[1]);
        $lastRun = $card->lastRunAt;
        ?>
        <article id="ttag-app-<?= (int) $id ?>" class="card card--sm ttag-sync-app ttag-sync-app--<?= ViewEscape::escape($state) ?>" data-connection-id="<?= (int) $id ?>">
            <div class="ttag-sync-app-head">
                <?= ServiceMark::html($card->type, 'sm') ?>
                <span class="ttag-sync-app-name"<?= ValueTitle::attribute($card->name) ?>><?= ViewEscape::name($card->name) ?></span>
                <?= StateDot::html(StateDotTone::forTagSync($state), $stateName) ?>
                <?php if ($mode !== TagSyncMode::Off): ?>
                    <button type="button" class="btn btn--icon btn--xs btn--ghost"
                            hx-post="/ui/tags/sync/<?= (int) $id ?>/run" hx-target="#ttag-apps" hx-swap="outerHTML" hx-sync="#ttag-apps:replace"
                            data-tooltip="Sync now" aria-label="Sync <?= ViewEscape::escape($card->name) ?> now"><?= Icon::Rescan->html() ?></button>
                <?php endif; ?>
                <button type="button" class="btn btn--icon btn--xs btn--ghost"
                        hx-get="/partials/tags/sync/<?= (int) $id ?>" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"
                        data-tooltip="Sync settings" aria-label="Sync settings of <?= ViewEscape::escape($card->name) ?>"><?= Icon::Settings->html() ?></button>
            </div>
            <div class="segmented-control segmented-control--fill ttag-sync-app-mode" role="group" aria-label="Sync mode of <?= ViewEscape::escape($card->name) ?>">
                <?php foreach ($modes as $value => $label): ?>
                    <button type="button" class="segmented-control__item"
                            aria-pressed="<?= $mode->value === $value ? 'true' : 'false' ?>"
                            hx-post="/ui/tags/sync/<?= (int) $id ?>/mode" hx-vals="<?= ViewEscape::jsonAttribute(['mode' => $value]) ?>"
                            hx-target="#ttag-apps" hx-swap="outerHTML" hx-sync="#ttag-apps:replace"><?= ViewEscape::escape($label) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="ttag-sync-app-foot">
                <span class="ttag-sync-app-count"><?= ViewEscape::escape($count) ?></span>
                <?php if (isset($notices[$id])): ?>
                    <span class="ttag-sync-app-when"><?= OptionName::marked($notices[$id]) ?></span>
                <?php elseif ($mode === TagSyncMode::Review && $card->reviewCount !== null && $card->reviewCount > 0): ?>
                    <a class="ttag-sync-app-when ttag-sync-app-when--review" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Tags, query: ['view' => 'review'])) ?>"
                       hx-get="/partials/tags/view?view=review" hx-target="#ttag-pane" hx-swap="outerHTML"
                       hx-replace-url="/settings/tags?view=review"><?= ViewEscape::escape(CountFormatter::format($card->reviewCount)) ?> waiting</a>
                <?php elseif ($mode === TagSyncMode::Off && $card->linkCount === 0): ?>
                    <?php // An Off app's tags are still read for the tag editor's warnings, which is no sync.?>
                    <span class="ttag-sync-app-when">Sync off</span>
                <?php elseif ($lastRun === null || $lastRun === ''): ?>
                    <span class="ttag-sync-app-when">Not synced</span>
                <?php elseif ($mode === TagSyncMode::Off): ?>
                    <span class="ttag-sync-app-when">Links synced <?= $dates !== null ? $dates->eventHtml($lastRun) : ViewEscape::escape($lastRun) ?></span>
                <?php else: ?>
                    <?php // The Sync Now icon stands for the word Synced, which its tooltip and a screen reader still say.?>
                    <span class="ttag-sync-app-when ttag-sync-app-when--synced" data-tooltip="<?= ViewEscape::escape('Synced ' . ($dates !== null ? $dates->event($lastRun) : $lastRun)) ?>"><?= Icon::Rescan->html() ?><span class="sr-only">Synced </span><?= $dates !== null ? $dates->eventHtml($lastRun) : ViewEscape::escape($lastRun) ?></span>
                <?php endif; ?>
            </div>
            <?php if (isset($errors[$id])): ?>
                <p class="ttag-sync-app-error" role="alert"><?= OptionName::marked($errors[$id]) ?></p>
            <?php elseif ($state === 'error'): ?>
                <p class="ttag-sync-app-error"<?= ValueTitle::attribute((string) $lastError) ?>><?= ViewEscape::escape((string) $lastError) ?></p>
            <?php elseif ($card->reviewError !== null): ?>
                <p class="ttag-sync-app-error"<?= ValueTitle::attribute($card->reviewError) ?>>Could not list the tags waiting for review. <?= ViewEscape::escape($card->reviewError) ?></p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>
<?php if ($swapHeader): ?>
    <p id="ttag-header-sub" class="settings-header-sub" hx-swap-oob="true"><?= ViewEscape::escape($headerSub($summary)) ?></p>
<?php endif; ?>
<?php if ($closeDialog): ?>
    <div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>
<?php endif; ?>
