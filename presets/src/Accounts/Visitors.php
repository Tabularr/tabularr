<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use Closure;
use PresetSite\AccountPages;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Http\Cookies;
use PresetSite\Http\WebRequest;
use PresetSite\Reviews\ReviewQueue;
use PresetSite\View\BarView;
use PresetSite\View\NoticeView;
use PresetSite\View\Pages;
use Site\Http\Response;

/**
 * Who asks for a page, what the bar shows them, and whether a form they sent counts.
 */
final readonly class Visitors
{
    public function __construct(
        private Pages $pages,
        private HostConfig $config,
        private Switches $switches,
        private SignIn $signIn,
        private Sessions $sessions,
        private ReviewQueue $queue,
        private Limits $limits,
        private SiteLog $log,
    ) {}

    /** The session of a request, or null. A database that does not answer signs nobody in. */
    public function session(WebRequest $request): ?Session
    {
        try {
            return $this->sessionOrFail($request);
        } catch (DatabaseFailure $failure) {
            $this->log->write('No session was read. ' . $failure->getMessage());

            return null;
        }
    }

    /**
     * The session of a request, or null.
     *
     * @throws DatabaseFailure
     */
    public function sessionOrFail(WebRequest $request): ?Session
    {
        $token = Cookies::secret($request, Cookies::SESSION);

        return $token === '' || $this->switches->noSignIn ? null : $this->sessions->find($token);
    }

    /** Whether a visitor sees ratings, downloads, and reports. While accounts are closed, the operator alone does. */
    public function isOpenTo(?Session $session): bool
    {
        return $this->config->open || $session?->isOperator === true;
    }

    /** Whether a page of this site sent a form, which is all that tells it for a visitor who is not signed in. */
    public function isOwnForm(WebRequest $request): bool
    {
        return $request->isForm() && $request->isFrom($this->config->url);
    }

    /** The answer to an address that asks for more pages than a person reads, or null. GitHub's messages are signed and are not counted. */
    public function tooMany(WebRequest $request): ?Response
    {
        if ($this->switches->readOnly || $request->path() === AccountPages::WEBHOOK) {
            return null;
        }
        try {
            $isWithin = $this->limits->allowsAddress(Limit::Page, $request->address);
        } catch (DatabaseFailure) {
            // The page itself says that there is no database, or shows what needs none.
            return null;
        }

        return $isWithin ? null : $this->pages->notice(429, new NoticeView('Too many pages at once', 'Your internet connection asked for more than ' . Limit::Page->most() . ' pages in a minute. Wait a minute, and then go on.'))->with(['Retry-After' => '60', 'Cache-Control' => 'no-store']);
    }

    /** The bar of a page, or null for a visitor who is offered no account. */
    public function bar(WebRequest $request, ?Session $session): ?BarView
    {
        if ($session === null) {
            return $this->signIn->isOffered() ? new BarView($request->path()) : null;
        }

        return new BarView($request->path(), $session->person->login, $session->isOperator, $session->isOperator ? $this->queue->waiting() : null);
    }

    /** Lets a page's form lead to GitHub, which a browser counts as where the form is sent. */
    public static function toGitHub(Response $response): Response
    {
        return $response->with(['Content-Security-Policy' => str_replace("form-action 'self'", "form-action 'self' https://github.com", Response::CONTENT_SECURITY_POLICY)]);
    }

    /** The answer to a form that does not count, or null for one that does. */
    public function refusal(WebRequest $request, Session $session, bool $changes = true): ?Response
    {
        $notice = match (true) {
            !$this->isOwnForm($request) || !$session->accepts($request->field(Session::FORM)) => [403, 'The form did not come from a page of this session. Open the page again and repeat it there.'],
            $changes && $this->switches->readOnly                                                                              => [503, 'The website is read only at the moment. Try again later, or write to contact@tabularr.com.'],
            default                                                                                                            => null,
        };

        return $notice === null ? null : $this->pages->notice($notice[0], new NoticeView('Nothing was changed', $notice[1], link: '/account', label: 'Your account'), $this->bar($request, $session));
    }

    /**
     * Answers a request of an account's pages. The answer is kept by no cache, and a database that does
     * not answer is said so.
     *
     * @param list<string> $methods The methods the path answers.
     * @param Closure(): Response $answer
     */
    public function guarded(WebRequest $request, array $methods, Closure $answer): Response
    {
        if (!in_array($request->method(), $methods, true)) {
            return Response::methodNotAllowed()->with(['Allow' => implode(', ', $methods)]);
        }
        if ($request->isTooLarge()) {
            return $this->pages->notice(413, new NoticeView('That is too large', 'The form held more than this website takes.'));
        }
        try {
            $response = $answer();
        } catch (DatabaseFailure $failure) {
            // The rest of a path can hold what a person typed.
            $this->log->write('A page under /' . explode('/', $request->path())[1] . ' could not be answered. ' . $failure->getMessage());
            $response = $this->pages->notice(503, new NoticeView('Accounts are not available', 'Something is wrong on this website, and it was written down. Nothing was changed. Try again later.'));
        }
        $response = $response->with(['Cache-Control' => 'no-store']);

        return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
    }
}
