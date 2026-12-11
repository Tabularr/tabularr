<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Accounts\Session;
use PresetSite\Accounts\SignIn;
use PresetSite\Accounts\Visitors;
use PresetSite\Catalog\Preset;
use PresetSite\Collections\Collections;
use PresetSite\Community\PublicPresets;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Score;
use PresetSite\Ratings\Scores;
use PresetSite\Submissions\About;
use PresetSite\View\CollectionFormView;
use PresetSite\View\CollectionsView;
use PresetSite\View\CollectionView;
use PresetSite\View\NoticeView;
use PresetSite\View\Pages;
use Site\Http\Response;

/**
 * Answers collections: the list of those that show, one collection's page, sending one, and deleting one's own.
 * While the website is closed to a visitor, these are not found, as the presets people made are not.
 */
final readonly class CollectionPages implements PageHandler
{
    public const string LIST = '/collections';
    public const string NEW = '/collections/new';
    public const string DELETE = '/collections/delete/';

    /** The fields of the form beside a name and a description. */
    public const string PRESETS = 'presets';
    public const string PROJECTS = 'projects';

    private const string PAGE = '~^/c/([0-9a-f]{8})(?:/([A-Za-z0-9-]*))?$~D';

    /**
     * @param list<string> $banned The operator's own list of words no text may hold.
     */
    public function __construct(
        private Pages $pages,
        private Switches $switches,
        private Visitors $visitors,
        private Collections $collections,
        private PublicPresets $community,
        private Scores $scores,
        private string $siteUrl,
        private array $banned,
        private int $now,
    ) {}

    public function answers(string $path): bool
    {
        return in_array($path, [self::LIST, self::NEW], true) || str_starts_with($path, self::DELETE) || preg_match(self::PAGE, $path) === 1;
    }

    public function handle(WebRequest $request): Response
    {
        $methods = $request->path() === self::NEW ? ['GET', 'HEAD', 'POST'] : (str_starts_with($request->path(), self::DELETE) ? ['POST'] : ['GET', 'HEAD']);

        return $this->visitors->guarded($request, $methods, fn(): Response => $this->route($request));
    }

    private function route(WebRequest $request): Response
    {
        $session = $this->visitors->sessionOrFail($request);
        if (!$this->visitors->isOpenTo($session)) {
            return $this->pages->notFound($this->visitors->bar($request, $session));
        }
        $path = $request->path();
        if ($path === self::LIST) {
            return $this->page($request, $session, 'Collections', 'collections', new CollectionsView($this->collections->approved(), self::NEW));
        }
        if (preg_match(self::PAGE, $path, $m) === 1) {
            return $this->collection($request, $session, $m[1], $m[2] ?? '');
        }
        if ($session === null) {
            return Response::redirect(303, AccountPages::SIGN_IN . '?' . SignIn::TO . '=' . rawurlencode(SignIn::leadsTo(self::NEW)));
        }
        if (str_starts_with($path, self::DELETE)) {
            return $this->delete($request, $session, substr($path, strlen(self::DELETE)));
        }

        if ($request->isPost()) {
            return $this->send($request, $session);
        }
        $mine = $this->collections->of($session->person->id);

        return $this->form($request, $session, new CollectionFormView($session, $session->person->login, $session->isOperator, $mine, hidden: $this->collections->hiddenOf($mine)));
    }

    private function collection(WebRequest $request, ?Session $session, string $id, string $slug): Response
    {
        $collection = $this->collections->find($id);
        if ($collection === null) {
            return $this->pages->notFound($this->visitors->bar($request, $session));
        }
        if ($slug !== basename($collection->url())) {
            return Response::redirect(302, $collection->url())->with(['Cache-Control' => 'no-cache']);
        }
        $cards = [];
        foreach ($collection->presets as $presetId) {
            $preset = $this->pages->catalog->find($presetId) ?? $this->community->find($presetId);
            if ($preset instanceof Preset) {
                $cards[] = ['preset' => $preset, 'score' => $preset->published === null ? new Score() : $this->scores->of($preset->id)];
            }
        }
        $view = new CollectionView($collection, $cards, $this->siteUrl, $this->now);

        return $this->page($request, $session, $collection->name . ' - Collections', 'collection', $view);
    }

    private function send(WebRequest $request, Session $session): Response
    {
        $refusal = $this->visitors->refusal($request, $session);
        if ($refusal !== null) {
            return $refusal;
        }
        $name        = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $request->field(About::NAME)));
        $description = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $request->field(About::DESCRIPTION)));
        $text        = $request->field(self::PRESETS);
        $isProjects  = $session->isOperator && $request->field(self::PROJECTS) === '1';
        $presets     = $this->collections->presetsOf($text);
        $problems    = Collections::problems($name, $description, $this->banned) + ($presets['problem'] === '' ? [] : [self::PRESETS => $presets['problem']]);
        if ($problems === [] && $this->switches->readOnly) {
            $problems = ['send' => 'The website is read only at the moment. Try again later.'];
        }
        $sent = $problems === [] ? $this->collections->send($session->person, $isProjects, $name, $description, $presets['ids']) : $problems;
        if (is_string($sent)) {
            return Response::redirect(303, $isProjects ? (string) $this->collections->find($sent)?->url() : self::NEW);
        }
        $mine = $this->collections->of($session->person->id);

        return $this->form($request, $session, new CollectionFormView($session, $session->person->login, $session->isOperator, $mine, $name, $description, $text, $isProjects, $sent, $this->collections->hiddenOf($mine)), 422);
    }

    private function delete(WebRequest $request, Session $session, string $id): Response
    {
        $refusal = $this->visitors->refusal($request, $session);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!$this->collections->delete($session->person->id, $id)) {
            return $this->pages->notice(404, new NoticeView('Nothing was deleted', 'That collection is not one of yours.', link: self::NEW, label: 'Back to your collections'), $this->visitors->bar($request, $session));
        }

        return Response::redirect(303, self::NEW);
    }

    private function form(WebRequest $request, Session $session, CollectionFormView $view, int $status = 200): Response
    {
        return $this->pages->page($status, 'Send a collection', 'collection-new', $view, '', $this->visitors->bar($request, $session));
    }

    private function page(WebRequest $request, ?Session $session, string $title, string $template, object $view): Response
    {
        $response = $this->pages->page(200, $title, $template, $view, '', $this->visitors->bar($request, $session));

        // A collection can be taken down, so a browser asks again, and one that shows who is signed in is kept by none.
        return $session === null ? $response->with(['Vary' => 'Cookie', 'Cache-Control' => 'no-cache']) : $response->with(['Cache-Control' => 'no-store']);
    }
}
