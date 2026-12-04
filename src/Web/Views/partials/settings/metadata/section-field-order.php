<?php
declare(strict_types=1);

/**
 * Field Order section of the Metadata settings page: the title fields that follow a source
 * order of their own. The list is `field-priority.php`, and a new order waits for the page's
 * Save button. All variables and closures below are inherited from the page. It is an advanced
 * section, which Show advanced hides.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<\App\Config\Model\MetadataSource> $metadata_precedence
 * @var array<string, list<\App\Config\Model\MetadataSource>> $metadata_field_precedence
 * @var array<string, int> $metadata_source_counts
 */
?>
<section class="settings-section" id="field-order" data-advanced data-setting-key="metadata.field_precedence">
    <?= $sectionHead('field-order') ?>
    <div class="card card--flush">
        <?php include __DIR__ . '/field-priority.php'; ?>
    </div>
</section>
