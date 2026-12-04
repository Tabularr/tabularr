<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\AppDestination;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPage;
use App\Web\Help\HelpPages;
use App\Web\Help\HelpSearchHit;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\StatusCallout;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * Serves the Help page, the help pages the build wrote, their shots, and the help panel's
 * fragments.
 *
 * Every address sits behind `AuthGuard` like the rest of the app. See docs/HELP_PAGES.md.
 */
final class HelpController
{
    public function __construct(
        private readonly HelpPages $helpPages,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly Config $config,
    ) {}

    /** GET /help/{section}/{group}/{page} and /help/{section}/{group}: one help page in the app's layout. */
    public function page(Request $request): Response
    {
        $index = $this->index(__METHOD__);
        if ($index->isFailure()) {
            return $this->layout('Help', $this->unreadable($index), 404);
        }

        $page = $this->helpPages->page(self::routePath($request))->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return $this->layout('Help', $this->viewRenderer->render('pages/help/missing.php', []), 404);
        }

        $help = $page->getValue();

        return $this->layout($help->entry->title, $this->viewRenderer->render('pages/help/page.php', [
            'page'     => $help,
            'index'    => $index->getValue(),
            'bodyHtml' => $help->bodyHtml,
        ]), current: $help->entry->path);
    }

    /** GET /ui/help/{section}/{group}/{page} and /ui/help/{section}/{group}: one help page as the help panel shows it. */
    public function panelPage(Request $request): Response
    {
        $index = $this->index(__METHOD__);
        if ($index->isFailure()) {
            return $this->panel('Help', $this->unreadable($index), 404);
        }

        $page = $this->helpPages->page(self::routePath($request))->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return $this->panel('Help', StatusCallout::error('No help page has this address.'), 404);
        }

        return $this->panelFor($page->getValue(), '');
    }

    /** The path a page's address names: a page's three parts, or a group's two. */
    private static function routePath(Request $request): string
    {
        $path = $request->getStringRoute('section') . '/' . $request->getStringRoute('group');
        $page = $request->getStringRoute('page');

        return $page === '' ? $path : $path . '/' . $page;
    }

    /** GET /ui/help/topic/{topic}: the page that claims a topic, opened at the anchor it names. */
    public function panelTopic(Request $request): Response
    {
        $index = $this->index(__METHOD__);
        if ($index->isFailure()) {
            return $this->panel('Help', $this->unreadable($index), 404);
        }

        $claim = $index->getValue()->claim($request->getStringRoute('topic'));
        $page  = $claim === null ? null : $this->helpPages->page($claim['page']->path)->log($this->resultHandler, __METHOD__);
        if ($claim === null || $page === null || $page->isFailure()) {
            return $this->panel('Help', StatusCallout::error('No help page covers this yet.'), 404);
        }

        return $this->panelFor($page->getValue(), $claim['anchor']);
    }

    /** GET /ui/help?q=: every shipped page, which F1 opens where nothing in view has a topic, or the pages a search found. */
    public function panelIndex(Request $request): Response
    {
        $index = $this->index(__METHOD__);
        if ($index->isFailure()) {
            return $this->panel('Help', $this->unreadable($index), 404);
        }

        $query = trim($request->getStringQuery('q'));
        $hits  = $this->helpPages->search($query)->log($this->resultHandler, __METHOD__);

        return $this->panel('Help', $this->viewRenderer->render('partials/help/panel-list.php', [
            'index' => $index->getValue(),
            'hits'  => $hits->isSuccess() ? $hits->getValue() : [],
            'query' => $query,
        ]), pageUrl: AppLink::url(AppDestination::Help, query: $query === '' ? [] : ['q' => $query]), isList: true);
    }

    /** GET /help/shots/{theme}/{file}: a shot the build copied, in one theme. */
    public function shot(Request $request): Response
    {
        $file = $this->helpPages->shotFile($request->getStringRoute('theme'), $request->getStringRoute('file'));

        return $file === null ? Response::html('', 404) : Response::serveFile($file, 'image/jpeg');
    }

    /** GET /help: the search, every shipped page by section and group, and the website's links. */
    public function home(Request $request): Response
    {
        return $this->layout(AppDestination::Help->label(), $this->viewRenderer->render('pages/help/index.php', $this->homeData($request)), searches: false);
    }

    /**
     * GET /help/pages?q=: what the Help page shows under its search box, which the box swaps in. The
     * address takes the words, so Back from a page shows the same results.
     */
    public function pages(Request $request): Response
    {
        $query = trim($request->getStringQuery('q'));

        return Response::html($this->viewRenderer->render('partials/help/index-content.php', $this->homeData($request)))
            ->withHeader('HX-Replace-Url', AppLink::url(AppDestination::Help, query: $query === '' ? [] : ['q' => $query]));
    }

    /**
     * @return array{index: HelpIndex|null, hits: list<HelpSearchHit>, query: string, missingHtml: string}
     */
    private function homeData(Request $request): array
    {
        $query = $request->getStringQuery('q');
        $index = $this->index(__METHOD__);
        $hits  = $index->isSuccess() ? $this->helpPages->search($query)->log($this->resultHandler, __METHOD__) : null;

        return [
            'index'       => $index->isSuccess() ? $index->getValue() : null,
            'hits'        => $hits !== null && $hits->isSuccess() ? $hits->getValue() : [],
            'query'       => $query,
            'missingHtml' => $index->isSuccess() ? '' : $this->unreadable($index),
        ];
    }

    /**
     * The help index, logged. A missing folder is an error in an install and a notice in a
     * checkout in development mode, which shows the build command and keeps it off Events.
     *
     * @return Result<HelpIndex>
     */
    private function index(string $origin): Result
    {
        $index = $this->helpPages->index();
        if ($index->isFileNotFoundFailure() && $this->config->fileSettingBool('development_mode')) {
            $index = $index->withLogLevel(LogLevel::Notice);
        }

        return $index->log($this->resultHandler, $origin);
    }

    /**
     * The message for help that cannot be read. A checkout in development mode names the
     * command that builds the folder.
     *
     * @param Result<mixed> $failure
     */
    private function unreadable(Result $failure): string
    {
        if (!$failure->isFileNotFoundFailure()) {
            return StatusCallout::error('The help pages cannot be read. Build them again with this version.');
        }

        return $this->config->fileSettingBool('development_mode')
            ? StatusCallout::error('The help pages are not built. Run ' . HelpPages::BUILD_COMMAND . ' in the checkout.')
            : StatusCallout::error('This install has no help pages.');
    }

    private function panelFor(HelpPage $page, string $anchor): Response
    {
        return $this->panel(
            $page->entry->title,
            $this->viewRenderer->render('partials/help/panel-page.php', ['page' => $page, 'bodyHtml' => $page->bodyHtml]),
            pageUrl: $page->entry->url(),
            anchor: $anchor,
        );
    }

    /**
     * The help panel's header and body. `app/help-panel` swaps the whole fragment into the panel.
     *
     * @param string $pageUrl The page Open Full Page goes to, or empty for none.
     * @param string $anchor The heading the panel scrolls to, or empty for the top.
     * @param bool $isList Whether the body is the list of every page.
     */
    private function panel(string $title, string $bodyHtml, int $status = 200, string $pageUrl = '', string $anchor = '', bool $isList = false): Response
    {
        return Response::html($this->viewRenderer->render('partials/help/panel.php', [
            'title'    => $title,
            'bodyHtml' => $bodyHtml,
            'pageUrl'  => $pageUrl,
            'anchor'   => $anchor,
            'isList'   => $isList,
        ]), $status);
    }

    /**
     * Every help address takes the help's own menu in the sidebar.
     *
     * @param string $current The path of the page the menu marks, or empty for none.
     * @param bool $searches Whether the menu holds a search box, which the Help page has in its text.
     */
    private function layout(string $title, string $content, int $status = 200, string $current = '', bool $searches = true): Response
    {
        $index = $this->helpPages->index();

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'    => $title,
            'activeNav'    => 'help',
            'contentHtml'  => $content,
            'helpMenuHtml' => $this->viewRenderer->render('partials/help/menu.php', [
                'index'    => $index->isSuccess() ? $index->getValue() : null,
                'current'  => $current,
                'searches' => $searches && $index->isSuccess(),
            ]),
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]), $status);
    }
}
