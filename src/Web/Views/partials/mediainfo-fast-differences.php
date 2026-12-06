<?php
declare(strict_types=1);

use App\MediaInfo\MediaInfoParseSpeed;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The list of what a fast MediaInfo read can leave empty or read differently, which the
 * Scanning settings page and the First Scan step of Setup both fold open under their Detailed
 * MediaInfo choice. The rows are {@see MediaInfoParseSpeed::FAST_DIFFERENCES}.
 */
?>
<p class="field-help">A fast read can leave these fields of a Matroska file empty or read them differently, and the Detailed MediaInfo of the file sets them right. Other formats read the same either way, apart from the Encoded Library of an MP3 file, which a fast read often reads more completely.</p>
<table class="data-table data-table--sm data-table--flush">
    <thead>
    <tr>
        <th class="data-table__fit">Track</th>
        <th>Field</th>
        <th>After a Fast Read</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach (MediaInfoParseSpeed::FAST_DIFFERENCES as $difference): ?>
        <tr>
            <th scope="row" class="data-table__fit"><?= ViewEscape::escape($difference['track']) ?></th>
            <td class="data-table__fit"><?= ViewEscape::escape($difference['field']) ?></td>
            <td class="data-table__fill"<?= ValueTitle::attribute($difference['fast']) ?>><?= ViewEscape::escape($difference['fast']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
