<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Accounts\AccountExport;
use PresetSite\Accounts\People;
use PresetSite\Accounts\Session;
use PresetSite\Accounts\Sessions;
use PresetSite\Accounts\SignIn;
use PresetSite\Accounts\SignInTrouble;
use PresetSite\Accounts\Visitors;
use PresetSite\GitHub\GitHub;
use PresetSite\GitHub\Webhook;
use PresetSite\Host\HostConfig;
use PresetSite\Host\Switches;
use PresetSite\Http\Cookies;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Voids;
use PresetSite\Reviews\Blocks;
use PresetSite\Submissions\Submissions;
use PresetSite\View\AccountView;
use PresetSite\View\NoticeView;
use PresetSite\View\Pages;
use PresetSite\View\SignInView;
use Site\Http\Response;

/**
 * Answers the pages of an account: signing in and out, what the site keeps, the export, and deleting it.
 *
 * Every change is a POST that a page of the same session sent. No answer is kept by a cache.
 */
final readonly class AccountPages implements PageHandler
{
    public const string SIGN_IN = '/sign-in';

    public const string SIGN_OUT = '/sign-out';

    public const string ACCOUNT = '/account';

    public const string EXPORT = '/account/export.json';

    public const string DELETE = '/account/delete';

    public const string DELETED = '/account/deleted';

    /** GitHub's own messages to the site. */
    public const string WEBHOOK = '/github/webhook';

    /** The forms' fields. */
    public const string EVERYWHERE = 'everywhere';
    public const string SURE = 'sure';
    public const string PRESETS = 'presets';
    public const string LEAVE = 'leave';

    /** Each path with the methods it answers. A `HEAD` is a `GET` without its body. */
    private const array METHODS = [
        self::SIGN_IN    => ['GET', 'HEAD', 'POST'],
        GitHub::CALLBACK => ['GET'],
        self::SIGN_OUT   => ['POST'],
        self::ACCOUNT    => ['GET', 'HEAD'],
        self::EXPORT     => ['GET', 'HEAD'],
        self::DELETE     => ['GET', 'HEAD', 'POST'],
        self::DELETED    => ['GET', 'HEAD'],
        self::WEBHOOK    => ['POST'],
    ];

    public function __construct(
        private Pages $pages,
        private HostConfig $config,
        private Switches $switches,
        private Visitors $visitors,
        private SignIn $signIn,
        private Sessions $sessions,
        private People $people,
        private AccountExport $export,
        private Submissions $submissions,
        private Blocks $blocks,
        private Ratings $ratings,
        private Voids $voids,
        private Webhook $webhook,
    ) {}

    public function answers(string $path): bool
    {
        return isset(self::METHODS[$path]);
    }

    public function handle(WebRequest $request): Response
    {
        return $this->visitors->guarded($request, self::METHODS[$request->path()] ?? [], fn(): Response => $this->route($request));
    }

    private function route(WebRequest $request): Response
    {
        if ($request->path() === self::WEBHOOK) {
            return $this->hear($request);
        }
        if ($request->path() === GitHub::CALLBACK) {
            return $this->finish($request);
        }
        if ($request->path() === self::SIGN_IN && $request->isPost()) {
            return $this->start($request);
        }
        $session = $this->visitors->sessionOrFail($request);

        return match ($request->path()) {
            self::SIGN_IN => $session === null ? $this->signInPage($request) : Response::redirect(303, self::ACCOUNT),
            self::DELETED => $session === null ? $this->pages->notice(200, new NoticeView('The account is deleted', 'What this website kept under your account is gone. A backup can hold it for up to 35 days.')) : Response::redirect(303, self::ACCOUNT),
            default       => $session === null ? Response::redirect(303, self::SIGN_IN) : $this->signedIn($request, $session),
        };
    }

    private function signedIn(WebRequest $request, Session $session): Response
    {
        $refusal = $request->isPost() ? $this->visitors->refusal($request, $session, $request->path() !== self::SIGN_OUT) : null;
        if ($refusal !== null) {
            return $refusal;
        }

        return match ($request->path()) {
            self::EXPORT   => new Response(200, $this->export->json($session->person), [
                'Content-Type'        => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="presets-account.json"',
            ]),
            self::SIGN_OUT => $this->signOut($request, $session),
            self::DELETE   => $request->isPost() ? $this->delete($request, $session) : $this->accountPage($request, $session, 'Delete your account', 'account-delete'),
            default        => $this->accountPage($request, $session, 'Your account', 'account'),
        };
    }

    private function accountPage(WebRequest $request, Session $session, string $title, string $template): Response
    {
        $person = $session->person->id;
        $view   = new AccountView($session, count($this->sessions->of($person)), $this->submissions->count($person), $this->submissions->countPublic($person), $this->blocks->find($person), $this->switches->readOnly, $this->ratings->of($person), $this->voids->find($person), $this->pages->privacyUrl());

        return $this->pages->page(200, $title, $template, $view, '', $this->visitors->bar($request, $session));
    }

    private function signInPage(WebRequest $request): Response
    {
        $closed = $this->signIn->closed();

        return $closed !== null
            ? $this->trouble($closed)
            : Visitors::toGitHub($this->pages->page(200, 'Sign in', 'sign-in', new SignInView($this->config->open, SignIn::leadsTo($request->query(SignIn::TO)), $this->pages->privacyUrl()), '', $this->visitors->bar($request, null)));
    }

    private function start(WebRequest $request): Response
    {
        $start = $this->signIn->start($request);

        return $start instanceof SignInTrouble ? $this->trouble($start) : Response::redirect(303, $start->url)->with([], [$start->cookie]);
    }

    private function finish(WebRequest $request): Response
    {
        $end   = $this->signIn->finish($request);
        $clear = Cookies::clear(Cookies::SIGN_IN);

        return $end instanceof SignInTrouble
            ? $this->trouble($end)->with([], [$clear])
            : Response::redirect(303, $end->url)->with([], [$clear, $end->cookie]);
    }

    private function trouble(SignInTrouble $trouble): Response
    {
        return $this->pages->notice($trouble->status(), $trouble->canTryAgain()
            ? new NoticeView($trouble->title(), $trouble->sentence(), 'Sign in', self::SIGN_IN, 'Sign in again')
            : new NoticeView($trouble->title(), $trouble->sentence(), 'Sign in'));
    }

    private function signOut(WebRequest $request, Session $session): Response
    {
        if (!$this->switches->readOnly) {
            $request->field(self::EVERYWHERE) === '1'
                ? $this->sessions->endAll($session->person->id)
                : $this->sessions->end(Cookies::secret($request, Cookies::SESSION));
        }

        return Response::redirect(303, '/')->with([], [Cookies::clear(Cookies::SESSION)]);
    }

    private function delete(WebRequest $request, Session $session): Response
    {
        if ($request->field(self::SURE) !== '1') {
            return $this->accountPage($request, $session, 'Delete your account', 'account-delete');
        }
        $this->people->delete($session->person->id, $request->field(self::PRESETS) === self::LEAVE);

        return Response::redirect(303, self::DELETED)->with([], [Cookies::clear(Cookies::SESSION)]);
    }

    /**
     * Signs a person out everywhere when GitHub says they took back their permission, except in a
     * browser that signed in within {@see GitHub::OWN_GRANT_SECONDS}. Each sign-in deletes the
     * person's grant of the App, and GitHub's message about that deletion must not end the session
     * that sign-in just began.
     */
    private function hear(WebRequest $request): Response
    {
        $plain = static fn(int $status, string $text): Response => new Response($status, $text . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
        if (!$this->webhook->isSigned($request)) {
            return $plain(403, 'Not signed by the GitHub App of the preset website.');
        }
        $person = $this->webhook->revoked($request);
        if ($person === null) {
            return $plain(200, 'Nothing to do.');
        }
        if ($this->switches->readOnly) {
            return $plain(503, 'Read only.');
        }
        $this->sessions->endAllOlderThan($person, GitHub::OWN_GRANT_SECONDS);

        return $plain(200, 'Signed out.');
    }
}
