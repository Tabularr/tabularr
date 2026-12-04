<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;

/**
 * Your Apps section of the Desktop settings page: the programs on this computer that a
 * Default Apps rule's "One of Your Apps" choice opens files with.
 *
 * Each computer keeps its own list in the desktop app's settings file, so the Server renders
 * only the frame. `app/your-apps`'s `installYourApps()` fills the list over the Tauri bridge
 * and enables Add App.
 * Adding, changing, and removing an app take effect at once, like the Default Apps rules above
 * it, rather than waiting for the page's Save, and the header says what happened. A browser tab
 * keeps the line below and the disabled button, because it cannot know any computer's apps.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="your-apps">
    <?= $sectionHead('your-apps', InlineStatus::html('', small: true, attributes: ['data-your-apps-status' => true, 'role' => 'status', 'aria-live' => 'polite'])
        . '<button data-setting-key="desktop.add_app" data-setting-section="your-apps" type="button" class="btn btn--sm" id="your-apps-add" data-action="your-apps.add" disabled>' . Icon::AddItem->html() . ' Add App…</button>') ?>
    <div class="card card--flush desktop-settings-card" data-your-apps data-settings-form-exclude>
        <div class="desktop-settings-wait"><?= EmptyState::loading() ?></div>
        <div class="default-apps-apps" role="list" aria-label="Your apps" data-your-apps-list></div>
        <?= EmptyState::line('Each computer names its own apps in ' . AppVersion::NAME . ' Desktop.', attributes: ['data-your-apps-empty' => true]) ?>
    </div>
</section>
