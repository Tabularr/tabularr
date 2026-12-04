<?php
declare(strict_types=1);

/**
 * Connections section of the Connections settings page: the table of every connection
 * with a group row per role, in a flush card that is the swap target of the connection
 * endpoints. The header renders on the page and the card's inside is `table.php`. All
 * variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<int, array<string, mixed>> $connections
 * @var array<int, array<string, mixed>> $libraries
 * @var list<\App\Config\Model\MetadataSource> $metadata_precedence
 */
?>
<section class="settings-section" id="connections">
    <?= $sectionHead('connections') ?>
    <div id="connection-list" class="card card--flush">
        <?php include __DIR__ . '/table.php'; ?>
    </div>
</section>
