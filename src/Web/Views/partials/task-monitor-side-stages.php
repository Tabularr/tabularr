<?php
declare(strict_types=1);

use App\Core\Progress\StageSnapshot;

/**
 * The side panel's Stages card, the checklist of a file-mode run that declared one. A file list
 * pull sends it out of band once the run is over, so the card ends in the run's final states,
 * and a run with nothing to show keeps an empty placeholder as the swap target.
 *
 * @param StageSnapshot|null $sideStages A checklist to show here, or null for none.
 * @param bool $runOver
 * @param bool $oob
 */
$sideStages = ($sideStages ?? null) instanceof StageSnapshot ? $sideStages : null;
$runOver = (bool) ($runOver ?? false);
$oobAttribute = (bool) ($oob ?? false) ? ' hx-swap-oob="true"' : '';
?>
<?php
// A running file-mode run shows the card even before its first checklist, so the live
// rows have a list to land in. A finished run shows it only when it has one.
?>
<?php if ($sideStages !== null && (!$sideStages->isEmpty() || !$runOver)): ?>
    <section class="card card--sm tm-side-section" id="tm-side-stages"<?= $oobAttribute ?>>
        <h3 class="tm-side-heading">Stages</h3>
        <?php
        $snapshot = $sideStages;
        $isActive = !$runOver;
        require __DIR__ . '/task-monitor-stages.php';
        ?>
    </section>
<?php else: ?>
    <div id="tm-side-stages" hidden<?= $oobAttribute ?>></div>
<?php endif; ?>
