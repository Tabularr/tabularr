<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;

/**
 * The Title Tags settings page: app cards over a tag area with a left nav and a pane.
 *
 * The cards, the nav and the pane are three HTMX islands the page renders inline and each
 * refetches on its own events. The rules and
 * policies are panes of the nav, and their dialogs, the workspace dialog, Export and Import
 * are the static dialogs of `modals.php`. The page keeps no htmx history snapshot, because
 * the rule dialog's conditions builder binds to its elements once and would not bind again
 * on a restored snapshot.
 *
 * @param string $csrfToken CSRF protection token.
 * @param TagPageSummary|null $summary The counts of the cards and the nav, null when they failed.
 * @param string $summaryError Why the counts failed to load.
 * @param string $paneHtml The pane the request's `view` names, rendered.
 * @param string $activeView That view, whose nav item starts marked.
 * @param array<string, mixed> $filterVocabulary Shared media-filter vocabulary, which the rule dialog's conditions read.
 */

/** @var string $csrfToken */
/** @var array<string, mixed> $filterVocabulary */
/** @var string $paneHtml */
$summary = ($summary ?? null) instanceof TagPageSummary ? $summary : null;
$summaryError = Cast::toString($summaryError ?? '');
$activeView = Cast::toString($activeView ?? 'all');

require __DIR__ . '/../../partials/settings/tags/_header-sub.php';
/** @var callable(TagPageSummary): string $headerSub */
?>
<div class="settings-page settings-page--wide" hx-history="false">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Title Tags</h1>
            <p id="ttag-header-sub" class="settings-header-sub"><?= $summary !== null ? ViewEscape::escape($headerSub($summary)) : 'Tags for titles, kept in step with your connections.' ?></p>
        </div>
        <div class="settings-action-bar-actions">
            <button data-setting-key="tags.import" type="button" class="btn btn--ghost" data-ttag-import>
                <i class="<?= Icon::Import->classes() ?>" aria-hidden="true"></i> Import
            </button>
            <button data-setting-key="tags.export" type="button" class="btn btn--ghost" data-ttag-export>
                <i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php if ($summary === null): ?>
            <?= Callout::open(CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?><span>Could not load the connections. <?= OptionName::marked($summaryError) ?></span><?= Callout::close() ?>
        <?php else: ?>
            <?php
            $errors = [];
            $notices = [];
            $swapHeader = false;
            $closeDialog = false;
            include __DIR__ . '/../../partials/settings/tags/apps.php';
            ?>
            <div class="card card--flush card--clip ttag-browser">
                <?php include __DIR__ . '/../../partials/settings/tags/nav.php'; ?>
                <div class="ttag-main"><?= $paneHtml ?></div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json"
        id="ttag-filter-vocabulary"><?= ViewEscape::jsonElement($filterVocabulary) ?></script>

<?php include __DIR__ . '/../../partials/settings/tags/modals.php'; ?>
