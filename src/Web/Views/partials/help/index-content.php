<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\Config\Icon;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpSearchHit;
use App\Web\Presenters\FeedbackLink;
use App\Web\Presenters\ViewEscape;

/**
 * What the Help page shows under its search box: the pages it found, or the list of every page
 * with the website's links.
 *
 * @var HelpIndex|null $index Every page, or null when none can be read.
 * @var list<HelpSearchHit> $hits The pages the search found.
 * @var string $query The search, empty for every page.
 * @var string $missingHtml The status callout shown in place of the pages when `$index` is null.
 */

$searching = trim($query) !== '';
$shellSections = [
    'help-online' => ['title' => 'Online', 'icon' => Icon::Website, 'description' => 'The project\'s own pages, which need a network.'],
];
require __DIR__ . '/../settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
$indexSectionHead = $sectionHead;
?>
<?php if ($index === null): ?>
    <?= $missingHtml ?>
<?php elseif ($searching): ?>
    <?php include __DIR__ . '/hits.php'; ?>
<?php else: ?>
    <?php include __DIR__ . '/pages.php'; ?>
<?php endif; ?>

<?php if (!$searching): ?>
    <section class="settings-section" id="help-online">
        <?= $indexSectionHead('help-online') ?>
        <div class="card">
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Website</strong>
                    <span class="settings-row-desc">Opens the project's home page in your browser.</span>
                </div>
                <div class="settings-row-value">
                    <a class="reference-link" href="<?= ViewEscape::escape(AppVersion::WEBSITE) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape(AppVersion::WEBSITE) ?></a>
                </div>
            </div>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Release Notes</strong>
                    <span class="settings-row-desc">Opens what each release added, changed, and fixed in your browser.</span>
                </div>
                <div class="settings-row-value">
                    <a class="reference-link" href="<?= ViewEscape::escape(AppVersion::CHANGELOG_URL) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape(AppVersion::CHANGELOG_URL) ?></a>
                </div>
            </div>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Feedback</strong>
                    <span class="settings-row-desc">Opens a form on the website in your browser. Its link carries the version, the system, and the install kind, which you can clear there.</span>
                </div>
                <div class="settings-row-value">
                    <a class="reference-link" href="<?= ViewEscape::escape(FeedbackLink::ofThisInstall()->url()) ?>" target="_blank" rel="noopener noreferrer">Send Feedback</a>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>
