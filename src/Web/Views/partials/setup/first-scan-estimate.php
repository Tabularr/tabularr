<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\FirstScanEstimate;

/**
 * The First Scan step's two figures: the new libraries and their folders, and the files the
 * media servers count in them, with the servers asked.
 *
 * @var FirstScanEstimate $estimate
 */
?>
<?php if ($estimate->emptyLine() !== ''): ?>
    <p class="setup-tiles setup-tiles--done"><?= $estimate->emptyLineHtml() ?></p>
<?php else: ?>
    <div class="setup-section">
        <div class="setup-tiles">
            <div class="stat-tile"><span class="stat-tile__value"><?= ViewEscape::escape(CountFormatter::format($estimate->libraries)) ?></span><span class="stat-tile__label">Libraries</span><span class="stat-tile__caption"><?= ViewEscape::escape($estimate->foldersCaption()) ?></span></div>
            <div class="stat-tile"><span class="stat-tile__value"><?= ViewEscape::escape($estimate->filesValue()) ?></span><span class="stat-tile__label">Files</span><span class="stat-tile__caption"><?= ViewEscape::escape($estimate->filesCaption()) ?></span></div>
        </div>
        <?php if ($estimate->asked !== []): ?>
            <p class="field-help"><?= ViewEscape::escape($estimate->askedLine()) ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>
