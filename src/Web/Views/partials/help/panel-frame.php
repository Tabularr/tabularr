<?php
declare(strict_types=1);

/**
 * The help panel's empty frame, on the right edge of every page.
 *
 * The layout includes it. `app/help-panel` opens it, sets its width as the reader drags the grip,
 * and loads `partials/help/panel.php` into its content from `/ui/help/...`. It is a dialog that is
 * not modal, so the dialog under it stays in reach. docs/HELP_PAGES.md.
 *
 * @var bool $helpPanelPinned Whether the reader pinned the panel, so a click outside it leaves it
 *     open, a ViewRenderer global that WebRuntimeBootstrapper publishes from the saved preference.
 */
$helpPanelPinned = (bool) ($helpPanelPinned ?? false);
?>
<aside id="help-panel" class="help-panel" role="dialog" aria-modal="false" aria-labelledby="help-panel-title" tabindex="-1"
       data-help-pinned="<?= $helpPanelPinned ? '1' : '0' ?>" hidden>
    <div class="help-panel-grip" role="separator" aria-orientation="vertical" aria-label="Width of the help" tabindex="0" data-help-panel-grip></div>
    <div class="help-panel-content" data-help-panel-content></div>
</aside>
