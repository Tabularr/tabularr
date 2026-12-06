<?php
declare(strict_types=1);

/**
 * Metadata Priority section of the Metadata settings page: the ranked list of the sources that
 * have a connection. The list is `priority-list.php`, and a new order waits for the page's Save
 * button. All variables and closures below are inherited from the page. It is an advanced
 * section, which Show Advanced hides.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<\App\Config\Model\MetadataSource> $metadata_precedence
 * @var array<string, int> $metadata_source_counts
 */
?>
<section class="settings-section" id="metadata-priority" data-advanced data-setting-key="metadata.source_precedence">
    <?= $sectionHead('metadata-priority') ?>
    <div class="card card--flush">
        <?php include __DIR__ . '/priority-list.php'; ?>
    </div>
</section>
