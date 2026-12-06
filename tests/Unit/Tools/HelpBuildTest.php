<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Help\HelpPageEntry;
use App\Web\Help\HelpPages;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\HelpPageMarkup;
use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/build-help-core.php';

/**
 * Builds every guide and manual page into a temporary folder, and reads it back the way the app does.
 */
final class HelpBuildTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../site';

    /** @var array<string, string> the body of each page by its path */
    private static array $pages = [];

    public static function tearDownAfterClass(): void
    {
        self::$pages = [];
    }

    public function testEveryGuideAndManualPageBuildsAndTheAppReadsIt(): void
    {
        $out = $this->createTemporaryDirectory('help-build');
        $result = \HelpBuild::build(self::SITE, $out);

        self::assertSame([], $result['problems']);
        self::assertGreaterThan(0, $result['pages'], 'The build wrote no page, so this test checks nothing.');

        $pages = new HelpPages($out);
        $index = $pages->index();
        self::assertTrue($index->isSuccess(), $index->getMessage());
        $entries = $index->getValue()->pages();
        foreach ($index->getValue()->sections as $section) {
            foreach ($section->groups as $group) {
                self::assertNotNull($group->overview, $group->slug . ' has no page of its own.');
                $entries[] = $group->overview;
            }
        }
        self::assertCount($result['pages'], $entries);

        foreach ($entries as $entry) {
            self::assertMatchesRegularExpression('~^(guides|manual)/~', $entry->path);
            $page = $pages->page($entry->path);
            self::assertTrue($page->isSuccess(), $page->getMessage());
            $html = $page->getValue()->bodyHtml;
            self::assertStringNotContainsString('class="callout caution"', $html, $entry->path . ' carries the website\'s callout.');
            self::assertStringNotContainsString('class="ui-name"', $html, $entry->path . ' carries the website\'s UI name.');
            self::assertStringNotContainsString('href="/guides/', $html, $entry->path . ' links to a website page.');
        }
    }

    public function testALinkBetweenPagesAndAReferenceToTheAppPointIntoTheApp(): void
    {
        $html = $this->built('guides/your-library/add-a-library');

        self::assertStringContainsString('href="/help/guides/your-library/', $html);
        self::assertStringContainsString('<a class="reference-link" href="/settings/libraries">', $html);
    }

    public function testASettingLinksToItsRowAndATaskAnswersNoAddressOfItsOwn(): void
    {
        $names = AppNames::fromJson((string) json_encode([
            'settings' => ['library_read_only' => ['label' => 'Read Only', 'page' => 'Settings.General', 'description' => '']],
            'tasks'    => ['0a44d5f0' => ['label' => 'Library Stats', 'description' => '']],
            'pages'    => ['Tasks' => ['label' => 'Task Dashboard']],
        ]));
        $references = new \HelpReferences($names);

        self::assertSame('/settings/general?setting=library_read_only', $references->href('setting', 'library_read_only'));
        self::assertSame(AppLink::url(AppDestination::Tasks), $references->href('page', 'Tasks'));
        self::assertNull($references->href('task', '0a44d5f0'));
        self::assertNull($references->href('setting', 'no_such_setting'));
    }

    /** A task links to its manual page through the help's own page links. */
    public function testATaskLinksToItsManualPageInTheHelp(): void
    {
        $html = $this->built('manual/system-tasks/scan-tasks');

        self::assertStringContainsString('<a class="reference-link" href="/help/manual/system-tasks/library-scan">', $html);
    }

    /** A category's page lists its tasks with their icons and Run Task's labels as the app's badges. */
    public function testACategorysPageListsItsTasksWithTheirIconsAndLabels(): void
    {
        $html = $this->built('manual/subtitle-tasks');

        self::assertStringContainsString('<a class="help-list-item" href="/help/manual/subtitle-tasks/rename-subtitle-files"><span class="help-list-title">'
            . '<i class="fa-solid fa-language help-list-icon" aria-hidden="true"></i>Rename Subtitle Files<span class="help-pages-labels"><span class="badge badge--sm" data-tooltip="', $html);
        self::assertStringContainsString('<h2 class="help-pages-head">Not listed in Run Task</h2><p class="help-pages-note">', $html);
    }

    public function testALinkToAPageTheAppDoesNotShipRendersAsItsText(): void
    {
        self::assertSame('', HelpPages::WEBSITE, 'The website has an address now, so this test must expect a link to it.');
        $links = new \HelpLinks();

        self::assertNull($links->path('/api/library/scan-library'));
        self::assertSame('/help/guides/your-library/scan-and-update', $links->path('/guides/your-library/scan-and-update'));

        $html = $this->built('guides/your-library/scan-and-update');
        self::assertStringNotContainsString('href="/api/', $html);
        self::assertStringContainsString('Scan a library starts a scan', $html);
        self::assertStringContainsString('then <span class="option-name">Scan &amp; Update</span>', $html, 'A menu item draws as a settings page draws a control it names.');
    }

    public function testTheBuildCopiesTheShotsAPageShowsInBothThemes(): void
    {
        $site = $this->createTemporaryDirectory('help-site');
        $files = [
            'content/guides/first/_group.md'      => "---\ntitle: First\norder: 1\n---\n",
            'content/guides/first/page.md'        => "---\ntitle: A page\ndescription: One shot.\norder: 1\n---\n\n## Look\n\n![The dialog](shot:demo-dialog \"Its caption\")\n\n![Not taken](shot:not-taken)\n",
            'data/app-names.json'                 => '{"settings": {}, "tasks": {}, "pages": {}}',
            'public/shots/dark/demo-dialog.jpg'   => 'dark',
            'public/shots/light/demo-dialog.jpg'  => 'light',
            'public/shots/dark/unused-shot.jpg'   => 'unused',
        ];
        foreach ($files as $file => $contents) {
            if (!is_dir(dirname($site . '/' . $file))) {
                mkdir(dirname($site . '/' . $file), 0o777, true);
            }
            file_put_contents($site . '/' . $file, $contents);
        }
        $out = $this->createTemporaryDirectory('help-shots');

        $result = \HelpBuild::build($site, $out);

        self::assertSame([], $result['problems']);
        self::assertSame(1, $result['shots']);
        self::assertStringEqualsFile($out . '/shots/dark/demo-dialog.jpg', 'dark');
        self::assertStringEqualsFile($out . '/shots/light/demo-dialog.jpg', 'light');
        self::assertFileDoesNotExist($out . '/shots/dark/unused-shot.jpg', 'the build copies only the shots a page shows');

        $pages = new HelpPages($out);
        self::assertSame($out . '/shots/light/demo-dialog.jpg', $pages->shotFile('light', 'demo-dialog.jpg'));
        $page = $pages->page('guides/first/page');
        self::assertTrue($page->isSuccess(), $page->getMessage());
        $html = $page->getValue()->bodyHtml;
        self::assertStringContainsString('src="/help/shots/dark/demo-dialog.jpg"', $html);
        self::assertStringContainsString('src="/help/shots/light/demo-dialog.jpg"', $html);
        self::assertStringContainsString('<figcaption>Its caption</figcaption>', $html);
        self::assertStringNotContainsString('Not taken', $html, 'A shot with no file draws nothing.');
    }

    public function testStepsTablesAndCodeSpansTakeTheAppsMarkup(): void
    {
        $html = $this->built('guides/getting-started/your-first-hour');

        self::assertStringContainsString("<ol class=\"help-steps\">\n<li class=\"help-section\">", $html);
        self::assertStringContainsString(
            '<header class="help-section-head"><span class="icon-tile icon-tile--sm" aria-hidden="true">'
            . '<span class="help-step-number">1</span></span><h2 id="install-it">Install it</h2></header>',
            $html,
        );
        self::assertStringContainsString('<span class="help-step-number">5</span></span><h2 id="choose-what-it-may-change">', $html);
        self::assertStringContainsString("<section class=\"help-section\">\n<header class=\"help-section-head\"><h2 id=\"where-to-go-next\">", $html);
        self::assertStringContainsString('<div class="help-table-box"><table class="data-table data-table--flush data-table--prose">', $html);
        self::assertStringContainsString('<div class="callout callout--info callout--prose">', $html);
        self::assertMatchesRegularExpression(
            '~<button type="button" class="help-shot" data-action="help.shot" data-tooltip="Enlarge">'
            . '<img class="help-shot-dark" src="/help/shots/dark/setup-add-library.jpg" alt="[^"]+" width="[0-9]+" height="[0-9]+" loading="lazy">~',
            $html,
        );
        self::assertStringContainsString('role="tab" aria-selected="false" tabindex="-1" data-action="help.tab" data-help-tab="windows" id="help-tab-1-windows" aria-controls="help-tabpanel-1-windows"', $html);
        self::assertStringContainsString('<span class="help-name">Read and Write</span>', $html);
        self::assertStringContainsString('choose the <span class="help-name help-name--outlined">Add Library</span> button', $html);
        self::assertStringContainsString('<div class="help-code-head"><span><i class="fa-solid fa-terminal help-mark-icon" aria-hidden="true"></i>Terminal</span>', $html);
        self::assertStringContainsString('<th scope="col"><i class="fa-solid fa-circle-check help-mark-icon" aria-hidden="true"></i>Works from the start</th>', $html);
        self::assertStringContainsString('<th scope="col"><i class="fa-solid fa-lock help-mark-icon help-mark-icon--gold" aria-hidden="true"></i>Waits for Read and Write</th>', $html);
        self::assertStringContainsString(
            '<a class="reference-link" href="/settings/libraries"><span class="help-name-keep">'
            . '<i class="fa-solid fa-book help-name-icon" aria-hidden="true"></i>' . SettingsPath::Libraries->value . '</span></a>',
            $html,
        );
        self::assertStringNotContainsString('text-emphasis', $html, 'A reference and a UI name no longer draw as emphasis.');
        self::assertStringContainsString('<code class="code-token code-token--wrap">', $this->built('guides/monitoring/homepage'));
        self::assertStringContainsString(
            '<code class="code-token code-token--wrap"><span class="code-token__keep">hostname -I</span></code>',
            $this->built('guides/getting-started/debian-and-ubuntu'),
        );
    }

    /** A block with no title has Copy beside it, and a console block with no prompt copies whole. */
    public function testABlockWithNoTitleHasCopy(): void
    {
        self::assertSame(
            '<div class="help-code help-code--bare"><pre>a &amp; b</pre>'
            . '<button type="button" class="btn btn--sm btn--ghost" data-action="clipboard.copy" data-copy-text="a &amp; b">'
            . Icon::CopyAction->html() . ' Copy</button></div>',
            HelpPageMarkup::code('', '', 'a &amp; b'),
        );
        self::assertStringContainsString('data-copy-text="Listening"', HelpPageMarkup::code('console', '', '<span class="c">Listening</span>'));
    }

    /** A marked value draws as the app's placeholder, its block says so, and Copy takes the value alone. */
    public function testAMarkedValueTakesTheAppsPlaceholderAndCopiesPlain(): void
    {
        $html = $this->built('guides/getting-started/debian-and-ubuntu');

        self::assertStringContainsString('<span class="help-code-placeholder">media</span> tabularr', $html);
        self::assertStringContainsString('<span class="help-code-note">Replace the highlighted values</span>', $html);
        self::assertMatchesRegularExpression('#data-copy-text="ls -ld /srv/media\s+sudo usermod -aG media tabularr\s#', $html);
        self::assertStringNotContainsString('[[', $html);
    }

    /** A fold opens with no script, draws the app's disclosure and adds its label to the search. */
    public function testAFoldTakesTheAppsDisclosureAndItsLabelReachesTheSearch(): void
    {
        $html = $this->built('guides/getting-started/install-on-linux');

        self::assertStringContainsString('<details class="reference-disclosure reference-disclosure--prose help-fold"><summary>What is a service?</summary>', $html);
        self::assertStringNotContainsString('docs-fold', $html);

        $out = $this->createTemporaryDirectory('help-fold');
        self::assertSame([], \HelpBuild::build(self::SITE, $out)['problems']);
        $index = (new HelpPages($out))->index();
        self::assertTrue($index->isSuccess(), $index->getMessage());
        $found = array_values(array_filter(
            $index->getValue()->pages(),
            static fn(HelpPageEntry $page): bool => $page->path === 'guides/getting-started/install-on-linux',
        ));
        self::assertCount(1, $found);
        self::assertContains('What is a service?', $found[0]->folds);

        $texts = json_decode((string) file_get_contents($out . '/' . HelpPages::SEARCH_FILE), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertCount(count($index->getValue()->pages()) + count(array_merge(...array_map(static fn($section): array => $section->groups, $index->getValue()->sections))), $texts, 'Every page and every group page has its text.');
        $text = $texts['guides/getting-started/debian-and-ubuntu'] ?? null;
        self::assertIsString($text);
        self::assertStringContainsString('sudo systemctl restart tabularr', $text);
        self::assertDoesNotMatchRegularExpression('/[<>]|Copy /', $text, 'The search reads words, and not the buttons.');
    }

    public function testTheIndexCarriesEachGroupsLineAndIconAndTheStartHereOrder(): void
    {
        $out = $this->createTemporaryDirectory('help-groups');
        self::assertSame([], \HelpBuild::build(self::SITE, $out)['problems']);
        $index = (new HelpPages($out))->index()->getValue();

        $group = $index->sections[0]->groups[0];
        self::assertSame('getting-started', $group->slug);
        self::assertSame(Icon::HelpGettingStarted, $group->icon);
        self::assertNotSame('', $group->description);
        self::assertSame(
            ['Your first hour', 'Add a library', 'Sonarr, Radarr, and Lidarr', 'Sign in and secure it'],
            array_map(static fn(HelpPageEntry $page): string => $page->title, $index->startPages()),
        );
    }

    public function testAMissingFolderAndABadIndexAreFailures(): void
    {
        $out = $this->createTemporaryDirectory('help-missing');
        $pages = new HelpPages($out);
        self::assertTrue($pages->index()->isFileNotFoundFailure());

        file_put_contents($out . '/' . HelpPages::INDEX_FILE, '{"format": 0}');
        self::assertTrue($pages->index()->isInvalidJsonFailure());
    }

    public function testAPathTheIndexDoesNotHoldNamesNoFile(): void
    {
        $out = $this->createTemporaryDirectory('help-paths');
        \HelpBuild::build(self::SITE, $out);
        $pages = new HelpPages($out);

        self::assertTrue($pages->page('guides/../../index')->isFileNotFoundFailure());
        self::assertTrue($pages->page('api/start-here/overview')->isFileNotFoundFailure());
        self::assertNull($pages->shotFile('dark', '../index.json'));
        self::assertNull($pages->shotFile('sepia', 'a.jpg'));
    }

    public function testARebuiltIndexIsReadAgain(): void
    {
        $out = $this->createTemporaryDirectory('help-reread');
        \HelpBuild::build(self::SITE, $out);
        $pages = new HelpPages($out);
        $first = $pages->index();
        self::assertTrue($first->isSuccess());

        $file = $out . '/' . HelpPages::INDEX_FILE;
        file_put_contents($file, '{"format": ' . HelpPages::FORMAT . ', "sections": []}');
        touch($file, time() + 10);

        $second = $pages->index();
        self::assertTrue($second->isSuccess());
        self::assertSame([], $second->getValue()->sections);
    }

    private function built(string $path): string
    {
        if (self::$pages === []) {
            // One build serves every test that reads a page of the site's help.
            $out = $this->createTemporaryDirectory('help-page');
            \HelpBuild::build(self::SITE, $out);
            $pages = new HelpPages($out);
            $index = $pages->index()->getValue();
            $entries = $index->pages();
            foreach ($index->sections as $section) {
                foreach ($section->groups as $group) {
                    array_push($entries, ...($group->overview === null ? [] : [$group->overview]));
                }
            }
            foreach ($entries as $entry) {
                $page = $pages->page($entry->path);
                self::assertTrue($page->isSuccess(), $page->getMessage());
                self::$pages[$entry->path] = $page->getValue()->bodyHtml;
            }
        }
        self::assertArrayHasKey($path, self::$pages);

        return self::$pages[$path];
    }
}
