<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupReturn;
use App\Web\Setup\SetupStep;

/**
 * The step's pinned foot: Back on the left, and on the right Skip and the step's commit on a
 * first run, or Unsaved changes, Next and Save on a setup opened again. Skip and Next go to the
 * next step, and the commit and Save move on to the next step that is not set up. Save is on
 * while the step has a change to save or is not set up yet, so a step whose settings were made
 * on a settings page can always be saved. First Scan commits with
 * Start Scan, and Later starts nothing, so each new library waits until a person presses Start
 * First Scan on the Media page or on Settings → Libraries. Once every library has had its first
 * scan, First Scan has Next alone. Skip leaves without saving, and every other way out of a
 * step saves it first, which setup.js does.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var bool $firstScanDone Whether every library has had its first scan, which the settings say whether or not the step was saved.
 * @var bool $firstScanRunning Whether a first scan runs or waits, which turns Start Scan off.
 * @var string $exitUrl Where Exit Setup goes: the page that opened Setup, or the media page.
 * @var string $returnTo The page that opened Setup, which every link inside Setup carries on, or ''.
 * @var SetupStep $onward Where the commit and Save move on to.
 * @var bool $stepSet Whether this step is set up.
 */
$previous = $step->previous();
$next = $step->next();
$hasForm = in_array($step, [SetupStep::Welcome, SetupStep::Connections, SetupStep::Libraries, SetupStep::Security, SetupStep::Safety, SetupStep::Automation, SetupStep::Features], true);
// Libraries names its commit from the checked count once its list lands, so it starts at Next.
$savesOnCommit = $hasForm && $step !== SetupStep::Libraries;
$scanFinished = $firstScanDone;
$scanRunning = $firstScanRunning ?? false;
?>
<div class="setup-page__foot">
    <?php if ($previous !== null && $step !== SetupStep::Summary): ?>
        <a class="btn btn--ghost" href="<?= ViewEscape::escape($previous->url($firstRun, $returnTo)) ?>" data-setup-leave><?= Icon::Back->html() ?> Back</a>
    <?php endif; ?>
    <span class="setup-page__spacer"></span>
    <?php if ($next === null): ?>
        <a class="btn btn--primary" href="<?= ViewEscape::escape(SetupReturn::MEDIA_PAGE) ?>" data-setup-leave>Open Media Table</a>
    <?php elseif ($firstRun && $step === SetupStep::Welcome): ?>
        <button type="button" class="btn btn--primary" data-action="setup.commit" data-next-url="<?= ViewEscape::escape($onward->url(true, $returnTo)) ?>"><?= Icon::Forward->html() ?> Start Setup</button>
    <?php elseif ($step === SetupStep::FirstScan): ?>
        <?php include __DIR__ . '/first-scan-actions.php'; ?>
    <?php elseif ($firstRun): ?>
        <a class="btn btn--ghost" href="<?= ViewEscape::escape($next->url(true, $returnTo)) ?>" data-setup-skip>Skip</a>
        <button type="button" class="btn btn--primary" data-action="setup.commit" data-next-url="<?= ViewEscape::escape($onward->url(true, $returnTo)) ?>"><?= $savesOnCommit ? 'Save and Continue' : 'Next' ?></button>
    <?php else: ?>
        <?php if ($hasForm): ?>
            <span class="setup-unsaved" role="status" data-setup-unsaved hidden>Unsaved changes</span>
        <?php endif; ?>
        <a class="btn btn--ghost" href="<?= ViewEscape::escape($next->url(false, $returnTo)) ?>" data-setup-leave>Next</a>
        <?php if ($hasForm): ?>
            <button type="button" class="btn btn--primary" data-action="setup.save" data-next-url="<?= ViewEscape::escape($onward->url(false, $returnTo)) ?>"<?= $stepSet ? '' : ' data-setup-unset' ?> disabled><?= Icon::Save->html() ?> Save</button>
        <?php endif; ?>
    <?php endif; ?>
</div>
