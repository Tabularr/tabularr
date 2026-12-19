<?php
declare(strict_types=1);

/**
 * The Set-Aside Files section of the Backups settings page, which is on the page only while
 * Tabularr has set files aside, because it shows nothing else. Its card is
 * `set-aside-files.php`, which a Delete draws again in place. All variables and closures below are
 * inherited from the page.
 *
 * @var list<\App\Backup\SetAsideFile> $setAsideFiles
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
if ($setAsideFiles === []) {
    return;
}
$files = $setAsideFiles;
$problem = '';
?>
<section class="settings-section" id="set-aside">
    <?= $sectionHead('set-aside') ?>
    <?php include __DIR__ . '/set-aside-files.php'; ?>
</section>
