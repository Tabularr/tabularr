<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\HeldLibrariesAnswers;

/**
 * Libraries on Hold in Restore Complete, which its own answers replace.
 *
 * @param HeldLibrariesPanel|null $heldPanel What is on hold, or null when nothing is.
 * @param string $heldNote What an answer did ('' = none).
 * @param bool $heldFailed Whether that answer changed nothing.
 */

$heldPanel = ($heldPanel ?? null) instanceof HeldLibrariesPanel ? $heldPanel : null;
$heldNote = Cast::toString($heldNote ?? '');
if ($heldPanel === null && $heldNote === '') {
    return;
}
$heldRemoval = $heldPanel?->removal;
$heldUrl = HeldLibrariesAnswers::REPORT_URL;
$heldTarget = '#restore-report-held';
?>
<div class="field" id="restore-report-held" data-restore-report-held>
    <label>Libraries on Hold</label>
    <?php if ($heldPanel !== null): ?>
        <span class="field-help">
            The <?= OptionName::html('Bulk Delete Guard') ?> holds the backup's libraries, because the libraries in this machine's
            <code>config.json</code> would take them out. Choose which stay, here or later in
            <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?>.
        </span>
        <span class="field-help"><?= ViewEscape::escape($heldRemoval !== null ? HeldLibrariesPanel::state($heldRemoval) : $heldPanel->problem) ?></span>
        <?php if ($heldRemoval !== null): ?>
            <span class="field-help"><?= HeldLibrariesPanel::choiceHtml() ?></span>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($heldNote !== ''): ?>
        <?= InlineStatus::html($heldNote, (bool) ($heldFailed ?? false) ? StatusTone::Error : StatusTone::Success, small: true) ?>
    <?php endif; ?>
    <?php if ($heldRemoval !== null): ?>
        <div class="held-libraries-answers">
            <?php include __DIR__ . '/held-libraries-answers.php'; ?>
        </div>
    <?php endif; ?>
</div>
