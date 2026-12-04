<?php

declare(strict_types=1);

use App\Web\Presenters\MetadataChoicesChanges;

/**
 * What saving the path dialog's Metadata fields would change. It is empty while no title would, so the
 * heading comes with the first line. An answer to a touched field also draws the line under each field
 * again, out of band.
 *
 * @var MetadataChoicesChanges $changes
 * @var bool $outOfBand
 */

/** @var MetadataChoicesChanges $changes */
?>
<?php if ($changes->lines !== [] || $changes->warnings !== []): ?>
    <h3 class="modal-form-section" id="path-metadata-changes-heading">What Changes</h3>
<?php endif; ?>
<?php require __DIR__ . '/../../metadata-choices-changes.php'; ?>
