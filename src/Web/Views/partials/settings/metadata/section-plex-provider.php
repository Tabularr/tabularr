<?php
declare(strict_types=1);

/**
 * The Custom Metadata Provider for Plex section of the Metadata settings page, whose switch, the
 * Tabularr Metadata Provider, is off by default.
 *
 * The rows below the switch are swapped in with it, so a page that loads while the provider is off
 * names no address.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var bool $plexProviderOn
 * @var list<string> $plexProviderMissing The needs that the dialog that turns the Tabularr Metadata Provider on, and the rows, say are missing here.
 */
?>
<section class="settings-section" id="plex-provider" data-advanced>
    <?= $sectionHead('plex-provider') ?>
    <?php include __DIR__ . '/plex-provider-turn-on.php'; ?>
    <div class="card" id="plex-provider-rows">
        <?php include __DIR__ . '/plex-provider-rows.php'; ?>
    </div>
</section>
