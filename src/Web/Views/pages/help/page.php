<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPage;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * One help page: where it is, its title and lede, its sections in one column under them, the pages
 * before and after it, and its `##` headings in the "On this page" rail beside them.
 *
 * The body is the build's HTML and prints as it is, because `tools/build-help.php` escaped every
 * word of it. Its heading ids are the website's, so a link to an anchor reads the same in both.
 *
 * @var HelpPage $page
 * @var HelpIndex $index Every page, which names the pages around this one.
 * @var string $bodyHtml The page's body, built and escaped by `tools/build-help.php`.
 */

$entry = $page->entry;
$meta = $entry->where;
if ($index->groupOf($entry->path)?->overview?->path !== $entry->path) {
    $meta[] = CountFormatter::withNoun($entry->minutes, 'minute', 'minutes') . ' to read';
}
[$previous, $next] = $index->neighbors($entry->path);

/** @var array<string, array{title: string, icon: Icon|string, description: string}> $shellSections */
$shellSections = [];
foreach ($entry->toc as $heading) {
    if ($heading['level'] === 2) {
        $shellSections[$heading['id']] = ['title' => $heading['text'], 'icon' => Icon::Help, 'description' => ''];
    }
}
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string=): string $shellRail */
?>
<?php require __DIR__ . '/../../partials/help/finder.php'; ?>
<div class="settings-page help-page">

    <header class="help-page-head" data-page-head>
        <nav class="help-crumbs" aria-label="Breadcrumb">
            <a href="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>"><?= ViewEscape::escape(AppDestination::Help->label()) ?></a>
            <span><?= ViewEscape::name($entry->sectionTitle) ?></span>
            <?php foreach ($index->ancestors($entry->path) as $ancestor): ?>
                <a href="<?= ViewEscape::escape($ancestor->url()) ?>"><?= ViewEscape::name($ancestor->title) ?></a>
            <?php endforeach; ?>
        </nav>
        <h1><?= ViewEscape::name($entry->title) ?></h1>
        <p class="help-page-lede"><?= OptionName::marked($entry->description) ?></p>
        <?php if ($meta !== []): ?>
            <p class="help-page-meta"><span class="parts"><?= LineParts::html($meta) ?></span></p>
        <?php endif; ?>
    </header>

    <div class="settings-page-main" id="help-text" tabindex="-1">
        <div class="help-body">
            <?= $bodyHtml ?>
        </div>
        <?php if ($previous !== null || $next !== null): ?>
            <nav class="help-pager" aria-label="Pages before and after this one">
                <?php if ($previous !== null): ?>
                    <a class="help-pager-link" href="<?= ViewEscape::escape($previous->url()) ?>"><small>Previous</small><?= ViewEscape::name($previous->title) ?></a>
                <?php endif; ?>
                <?php if ($next !== null): ?>
                    <a class="help-pager-link help-pager-link--next" href="<?= ViewEscape::escape($next->url()) ?>"><small>Next</small><?= ViewEscape::name($next->title) ?></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </div>

    <?php if ($shellSections !== []): ?>
        <div class="help-page-rail"><?= $shellRail() ?></div>
    <?php endif; ?>

</div>
