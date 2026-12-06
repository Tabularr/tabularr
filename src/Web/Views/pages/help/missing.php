<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

/**
 * What an address no help page has shows, beside the help's menu and its search.
 */
?>
<?php require __DIR__ . '/../../partials/help/finder.php'; ?>
<div class="settings-page settings-page--wide help-page">
    <header class="help-page-head" data-page-head>
        <h1>Help</h1>
    </header>
    <div class="settings-page-main" id="help-text" tabindex="-1">
        <?= EmptyState::line('No help page has this address.') ?>
        <p><a class="reference-link" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>">All Help Pages</a></p>
    </div>
</div>
