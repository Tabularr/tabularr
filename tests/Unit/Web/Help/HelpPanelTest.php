<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Help;

use App\Config\Config;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Controllers\HelpController;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPages;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopic;
use App\Web\Help\HelpTopics;
use App\Web\Http\Request;
use App\Web\Presenters\HelpButton;
use App\Web\Presenters\ModalChrome;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Site\Content\ContentChecker;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

require_once __DIR__ . '/../../../../tools/build-help-core.php';

/**
 * The topics a help page claims, the help button they draw, and the help panel's fragments.
 */
final class HelpPanelTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../../site';

    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    public function testAnEntryIsATopicAndAnOptionalAnchor(): void
    {
        self::assertSame(['topic' => 'dialog:library-path', 'anchor' => 'add-its-folders'], HelpTopic::parse('dialog:library-path#add-its-folders'));
        self::assertSame(['topic' => 'page:Settings.Libraries', 'anchor' => ''], HelpTopic::parse('page:Settings.Libraries'));
        self::assertSame(['topic' => 'task:5b39c7e4', 'anchor' => 'undo'], HelpTopic::parse('task:5b39c7e4#undo'));
        self::assertSame('task:5b39c7e4', HelpTopic::task('5b39c7e4'));
        self::assertNull(HelpTopic::parse('script:bb3ab062'));
        self::assertNull(HelpTopic::parse('dialog:'));
        self::assertSame('page:Settings.Libraries', HelpTopic::page(SettingsDestination::Libraries));
        self::assertSame('page:Settings', HelpTopic::page(SettingsDestination::Index));
        self::assertSame('page:MediaTable', HelpTopic::mediaTable());
        self::assertSame('dialog:library-path', HelpDialog::LibraryPath->topic());
        self::assertSame(['topic' => 'subject:scan-kinds', 'anchor' => 'three-scans'], HelpTopic::parse('subject:scan-kinds#three-scans'));
        self::assertSame('subject:scan-kinds', HelpSubject::ScanKinds->topic());
        self::assertNull(HelpTopic::parse('subject:scan-kinds#café-mode'), 'An anchor outside ASCII is no topic.');
    }

    /** The site's checker accepts exactly the entries the app reads, so a claim it passes draws a button. */
    public function testTheSiteChecksATopicWithTheAppsOwnPattern(): void
    {
        self::assertSame(HelpTopic::PATTERN, ContentChecker::HELP_TOPIC);
    }

    public function testThePagesAHelpHeaderMayClaimAreEveryPageOfTheApp(): void
    {
        $pages = HelpTopic::buttonPages();

        self::assertSame('Media Table', $pages[HelpTopic::MEDIA_TABLE]);
        self::assertSame(SettingsPath::Libraries->value, $pages['Settings.Libraries']);
        self::assertArrayNotHasKey('Settings', $pages, 'The settings index redirects to General.');
        self::assertSame('Task Dashboard', $pages['Tasks']);
        self::assertSame('Help', $pages['Help']);
        self::assertCount(count(SettingsDestination::cases()) + count(AppDestination::cases()), $pages, 'Every settings page but the index, the Media Table, and every other page.');
    }

    public function testTheIndexFindsThePageAndTheAnchorATopicOpens(): void
    {
        $index = HelpIndex::fromArray(['sections' => [['slug' => 'guides', 'title' => 'Guides', 'groups' => [['slug' => 'g', 'title' => 'G', 'pages' => [
            ['path' => 'guides/g/one', 'title' => 'One', 'help' => ['page:Settings.Libraries', 'dialog:library-path#add-its-folders', 'nonsense']],
            ['path' => 'guides/g/two', 'title' => 'Two'],
        ]]]]]]);

        $claim = $index->claim('dialog:library-path');
        self::assertNotNull($claim);
        self::assertSame(['guides/g/one', 'add-its-folders'], [$claim['page']->path, $claim['anchor']]);
        self::assertSame('', $index->claim('page:Settings.Libraries')['anchor'] ?? null);
        self::assertNull($index->claim('dialog:library'));
        self::assertSame(['page:Settings.Libraries', 'dialog:library-path'], $index->topics());
    }

    public function testTheButtonDrawsOnlyForAClaimedTopic(): void
    {
        $topics = new HelpTopics(['dialog:library-path', 'page:Settings.Libraries']);

        self::assertSame('', ModalChrome::help(HelpDialog::Library, $topics));
        self::assertSame('', ModalChrome::help(HelpDialog::LibraryPath, null), 'A render without the global draws no button.');

        $html = ModalChrome::help(HelpDialog::LibraryPath, $topics);
        self::assertStringContainsString('class="help-button" data-action="help.open" data-help-topic="dialog:library-path"', $html);
        self::assertStringContainsString('aria-label="Help" data-tooltip="Help"', $html);
        self::assertStringContainsString('fa-circle-question', $html);
    }

    /** The bar's button opens the page's help, the list where the page has none, and nothing without help. */
    public function testTheTopBarsButtonOpensThePagesHelpOrTheList(): void
    {
        $topics = new HelpTopics(['page:Settings.Libraries', 'page:MediaTable', 'page:Help', 'page:Settings.Tags']);

        self::assertStringContainsString('class="topbar-help-btn" data-action="help.open" data-help-topic="page:Settings.Libraries" aria-label="Help"', HelpButton::topbar('libraries', $topics));
        self::assertStringContainsString('data-help-topic="page:MediaTable"', HelpButton::topbar('media-table', $topics));
        self::assertStringContainsString('data-help-topic="page:Settings.Tags"', HelpButton::topbar('title-tags', $topics));
        self::assertStringContainsString('data-help-topic="page:Help"', HelpButton::topbar('help', $topics));
        foreach (['dashboard', 'general', 'none', ''] as $activeNav) {
            self::assertStringContainsString('class="topbar-help-btn" data-action="help.list" aria-label="Help"', HelpButton::topbar($activeNav, $topics));
        }
        self::assertSame('', HelpButton::topbar('libraries', HelpTopics::none()));
        self::assertSame('', HelpButton::topbar('libraries', null));
    }

    public function testATopicOpensItsPageAtItsAnchorInThePanel(): void
    {
        $response = $this->controller($this->built())->panelTopic($this->request(['topic' => 'dialog:library-path']));

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        self::assertStringContainsString('id="help-panel-title"', $html);
        self::assertStringContainsString('Add a library</h2>', $html);
        self::assertStringContainsString('data-help-anchor="add-its-folders"', $html);
        self::assertStringContainsString('id="add-its-folders"', $html);
        // Open Full Page goes to the page in the same tab, which closes the panel, and in the
        // desktop app in the same window.
        self::assertMatchesRegularExpression('~<a class="btn btn--sm btn--ghost" href="/help/guides/your-library/add-a-library" aria-label="Open Full Page" data-help-page-link>\s*<i class="fa-solid fa-maximize" aria-hidden="true"></i> <span class="help-panel-label">Open Full Page</span>~', $html);
        self::assertStringNotContainsString('target="_blank" rel="noopener" aria-label', $html);
        self::assertStringContainsString('data-action="help.close"', $html);
        self::assertMatchesRegularExpression('~data-action="help.back" aria-label="Back" data-tooltip="Back" hidden>~', $html);
        self::assertStringContainsString('data-action="help.list" aria-label="All Help Pages"', $html);
        self::assertStringNotContainsString('<html', $html, 'A fragment carries no layout.');
    }

    /**
     * The pin sits on the right of Open Full Page, before the close button, and the script marks
     * it pressed from the frame, which the layout draws with the saved preference.
     */
    public function testThePinSitsBetweenOpenFullPageAndTheCloseButton(): void
    {
        $html = $this->controller($this->built())->panelTopic($this->request(['topic' => 'dialog:library-path']))->getBody();

        self::assertMatchesRegularExpression(
            '~Open Full Page</span>\s*</a>\s*<button type="button" class="btn btn--icon btn--sm btn--ghost" data-action="help.pin" aria-pressed="false" aria-label="Pin Help">\s*<i class="fa-solid fa-thumbtack" aria-hidden="true"></i>\s*</button>\s*<button[^>]*data-action="help.close"~',
            $html,
        );
    }

    public function testAPageOpensInThePanelByItsPath(): void
    {
        $response = $this->controller($this->built())->panelPage($this->request(['section' => 'guides', 'group' => 'your-library', 'page' => 'scan-and-update']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-help-anchor=""', $response->getBody());
        self::assertStringContainsString('<p class="help-panel-lede">A scan reads what changed on disk', $response->getBody());
        self::assertStringNotContainsString('Guides, Your library', $response->getBody(), 'The panel draws no trail.');
    }

    public function testAnUnclaimedTopicAndAMissingPageAnswer404InThePanel(): void
    {
        $controller = $this->controller($this->built());

        $topic = $controller->panelTopic($this->request(['topic' => 'dialog:no-such-dialog']));
        self::assertSame(404, $topic->getStatusCode());
        self::assertStringContainsString('No help page covers this yet.', $topic->getBody());

        $page = $controller->panelPage($this->request(['section' => 'guides', 'group' => 'nowhere', 'page' => 'gone']));
        self::assertSame(404, $page->getStatusCode());
        self::assertStringContainsString('No help page has this address.', $page->getBody());
        self::assertStringNotContainsString('Open Full Page', $page->getBody());
    }

    public function testTheIndexListsEveryPageAndAMissingFolderSaysSo(): void
    {
        $index = $this->controller($this->built())->panelIndex(new Request('GET', '/ui/help'));
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('href="/help/guides/your-library/add-a-library"', $index->getBody());
        self::assertStringContainsString('href="/help" aria-label="Open Full Page"', $index->getBody());

        self::assertStringContainsString('data-help-panel-search', $index->getBody());
        self::assertStringNotContainsString('data-action="help.list"', $index->getBody(), 'The list leads nowhere but to itself.');

        $found = $this->controller($this->built())->panelIndex(new Request('GET', '/ui/help', ['q' => 'nano']));
        self::assertStringContainsString('<strong>nano</strong>', $found->getBody());
        self::assertStringContainsString('href="/help?q=nano" aria-label="Open Full Page"', $found->getBody());
        self::assertStringContainsString('value="nano"', $found->getBody());

        $missing = $this->controller(new HelpPages($this->createTemporaryDirectory('help-none')))->panelIndex(new Request('GET', '/ui/help'));
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('This install has no help pages.', $missing->getBody());
    }

    public function testTheShippedPagesClaimTheAddPathDialog(): void
    {
        $topics = $this->built()->topics();

        self::assertTrue($topics->has(HelpDialog::LibraryPath->topic()));
        self::assertTrue($topics->has(HelpTopic::page(SettingsDestination::Libraries)));
        foreach (AppDestination::cases() as $destination) {
            self::assertTrue($topics->has(HelpTopic::page($destination)), $destination->name . ' has a page of its own.');
        }
        self::assertEquals(HelpTopics::none(), (new HelpPages($this->createTemporaryDirectory('help-unbuilt')))->topics());
    }

    private function built(): HelpPages
    {
        $out = $this->createTemporaryDirectory('help-panel');
        self::assertSame([], \HelpBuild::build(self::SITE, $out)['problems']);

        return new HelpPages($out);
    }

    private function controller(HelpPages $pages): HelpController
    {
        return new HelpController(
            $pages,
            new CheckedViewRenderer(self::VIEWS),
            self::createStub(CsrfService::class),
            new MercureSettings('https://hub.test/.well-known/mercure', null, null, false),
            self::createStub(ResultHandler::class),
            self::createStub(Config::class),
        );
    }

    /**
     * @param array<string, string> $route
     */
    private function request(array $route): Request
    {
        return (new Request('GET', '/ui/help'))->withRouteParams($route);
    }
}
