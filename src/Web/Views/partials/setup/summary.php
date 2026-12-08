<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupStep;
use App\Web\Templating\AssetVersionStamp;

/**
 * Summary: where each part of the setup stands, read from the settings, with the hard-drive
 * robot beside the heading. A first run ends here, its heading says it is set up only when no
 * step is left, and its lead names the steps left and says when the first scan is running.
 * Setup opened from Settings opens here. It draws itself again from `/setup/live` when a scan
 * starts or ends, so its lead and its First Scan line follow the scan while the page is open.
 *
 * @var bool $firstRun
 * @var string $returnTo The page that opened Setup, or ''.
 * @var list<SetupLine> $lines
 * @var bool|null $showIllustrations Settings → General → Illustrations, a template global.
 */
$robotUrl = ($showIllustrations ?? true) ? SettingsRegistry::randomIllustrationUrl('setup_summary') : '';
$left = array_map(static fn(SetupStep $place): string => $place->label(), SetupChecklist::stepsLeft($lines));
$scanRunning = array_filter($lines, static fn(SetupLine $line): bool => $line->step === SetupStep::FirstScan && $line->value === SetupChecklist::FIRST_SCAN_RUNNING) !== [];
?>
<div id="setup-summary" class="setup-stack" data-live-morph hx-get="<?= ViewEscape::escape(SetupStep::Summary->liveUrl(SetupStep::LIVE_SUMMARY, $firstRun, $returnTo ?? '')) ?>" hx-target="this" hx-disinherit="hx-target" hx-trigger="<?= ViewEscape::escape(SetupStep::SCAN_TRIGGER) ?>" hx-swap="outerHTML">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count" aria-hidden="true"></span>
            <?php if ($firstRun): ?>
                <h2><?= $left === [] ? 'Tabularr Is Set Up' : 'Setup Is Done for Now' ?></h2>
                <p><?= $left === [] ? '' : 'Still to set up: ' . ViewEscape::escape(SetupChecklist::listPhrase($left)) . '. ' ?><?= $scanRunning ? 'The first scan is running. ' : '' ?>Setup stays in <?= OptionName::html('Settings') ?>, so you can come back to any step and change it. Want to hear when a scan or a trigger fails? Add a target in <?= AppLink::html(SettingsDestination::Notifications) ?>.</p>
            <?php else: ?>
                <h2>Your Setup</h2>
                <p>Open a step in the list of steps beside this page to change it there, or open the settings page that a line names. A step saves when you press its <?= OptionName::html('Save') ?> button.</p>
            <?php endif; ?>
        </div>
        <?php if ($robotUrl !== ''): ?>
            <img class="setup-step-head__robot" src="<?= ViewEscape::escape(AssetVersionStamp::fromServer()->url($robotUrl)) ?>" alt="" aria-hidden="true" width="150" height="90">
        <?php endif; ?>
    </div>
    <div class="card">
        <?php include __DIR__ . '/checklist.php'; ?>
    </div>
</div>
