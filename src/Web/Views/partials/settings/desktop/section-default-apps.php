<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;

/**
 * Default Apps section of the Desktop settings page: the rule list, first match wins, that
 * decides what opening a file does.
 *
 * Unlike the rest of this page, this section is a Server setting: the rules apply in a
 * browser too, not only the shell, which is why `OpeningRulesController` stores and serves
 * it rather than the Tauri bridge the page's other sections use. The card fetches
 * `/partials/settings/opening-rules` on load and swaps itself for the answer, which is
 * `partials/opening-rules-settings.php`, the same lazy-load shape
 * `section-extension-groups.php` uses for the Extension Groups card. When it does not answer,
 * `app/default-apps` puts an error with Try Again in the card, which sends `retry`.
 *
 * A change saves at once, so the header says Saved or why it was refused. Add Rule is disabled
 * until the rules have loaded.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="default-apps">
    <?= $sectionHead('default-apps', InlineStatus::html('', small: true, attributes: ['id' => 'opening-rules-status', 'role' => 'status', 'aria-live' => 'polite'])
        . '<button data-setting-key="desktop.add_rule" data-setting-section="default-apps" type="button" class="btn btn--sm" id="opening-rules-add" data-action="opening-rule.add" disabled>' . Icon::AddItem->html() . ' Add Rule…</button>') ?>
    <div id="opening-rules-settings" class="card card--flush" data-settings-form-exclude data-live-morph
         hx-get="/partials/settings/opening-rules" hx-trigger="load, retry" hx-target="this" hx-swap="outerHTML">
        <?= EmptyState::loading() ?>
    </div>
</section>
