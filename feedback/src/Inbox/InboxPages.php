<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use Closure;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Shell;
use FeedbackSite\Store\DatabaseFailure;
use FeedbackSite\View\InboxView;
use FeedbackSite\View\MessageView;
use FeedbackSite\View\ResultView;
use FeedbackSite\View\SessionBar;
use FeedbackSite\View\SignInView;
use SensitiveParameter;
use Site\Http\Response;

/**
 * The Inbox, where the operator alone reads the messages.
 *
 * `/inbox` itself signs the operator in, and GitHub sends the browser back to it. Every other address
 * under it is the operator's, and to anyone else it answers null, which the website shows as not found.
 */
final readonly class InboxPages
{
    public const string PATH = FeedbackConfig::INBOX;

    public const int PAGE_SIZE = 50;

    /** Messages are deleted 12 months after they arrive, so a longer download holds nothing more. */
    public const int MOST_DAYS = 366;

    /** How many messages a download reads from the database at once. */
    private const int PART = 500;

    /** GitHub's page is where the sign-in form leads, so its page alone may send a form there. */
    private const string SIGN_IN_POLICY = "default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self' https://github.com";

    /** Every answer of the Inbox. A search engine keeps none, and a link from it names no address. */
    private const array HEADERS = ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private FeedbackConfig $config,
        private SessionFile $sessions,
        private Messages $messages,
        private GitHub $github,
        private Shell $shell,
        private int $now,
    ) {}

    /** Whether a path is the Inbox's. */
    public static function owns(string $path): bool
    {
        return $path === self::PATH || str_starts_with($path, self::PATH . '/');
    }

    /** The answer to a request of the Inbox's, or null where it is not found to this browser. */
    public function handle(FormRequest $request): Response|Download|null
    {
        $token  = Cookies::secret($request->cookie(Cookies::SESSION));
        $endsAt = $this->sessions->sessionEnds($token, (int) $this->config->operator);
        if ($request->path === self::PATH) {
            return match (true) {
                $request->method === 'POST'                                     => $this->startSignIn($request),
                $request->method === 'GET' && self::isGitHubsAnswer($request)   => $this->finishSignIn($request, $token),
                $request->method !== 'GET' && $request->method !== 'HEAD'       => null,
                $endsAt === null                                                => $this->signInPage(),
                default                                                         => $this->signedIn(fn(SessionBar $bar): ?Response => $this->list($request, $bar), $token, $endsAt),
            };
        }
        if ($endsAt === null) {
            return null;
        }
        $read = $request->method === 'GET' || $request->method === 'HEAD';

        return match (true) {
            $read && $request->path === self::PATH . '/download'                                                   => $this->signedIn(fn(): Response|Download => $this->download($request), $token, $endsAt),
            $request->method === 'POST' && $request->path === self::PATH . '/sign-out'                             => $this->signOut($request, $token),
            $read && preg_match('~^' . self::PATH . '/([1-9][0-9]{0,17})$~D', $request->path, $id) === 1 => $this->signedIn(fn(SessionBar $bar): ?Response => $this->message((int) $id[1], $bar), $token, $endsAt),
            default                                                                                                => null,
        };
    }

    /** The value that proves to GitHub who started the sign-in, of 43 characters. */
    public static function verifier(#[SensitiveParameter] string $browser, #[SensitiveParameter] string $state): string
    {
        return self::base64Url(hash_hmac('sha256', 'verifier.' . $state, $browser, true));
    }

    /** What GitHub is told at the start of the verifier it is told at the end. */
    public static function challenge(#[SensitiveParameter] string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /** What the sign-out form carries, so that only a page of this session can send one. */
    public static function formToken(#[SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', 'sign-out', $token);
    }

    private static function isGitHubsAnswer(FormRequest $request): bool
    {
        return $request->query('state') !== '' || $request->query('code') !== '' || $request->query('error') !== '';
    }

    private function startSignIn(FormRequest $request): Response
    {
        if (!$request->isForm() || $request->isTooLarge() || $request->isFromElsewhere()) {
            return $this->signInPage(SignInTrouble::Elsewhere);
        }
        $kept    = Cookies::secret($request->cookie(Cookies::SIGN_IN));
        $browser = $kept === '' ? bin2hex(random_bytes(32)) : $kept;
        $state   = $this->sessions->startSignIn($browser);
        if ($state === null) {
            return $this->signInPage(SignInTrouble::Unavailable);
        }

        return Response::redirect(303, $this->github->authorizeUrl($state, self::challenge(self::verifier($browser, $state))))
            ->with(self::HEADERS, [Cookies::set(Cookies::SIGN_IN, $browser, SessionFile::SIGN_IN_SECONDS)]);
    }

    private function finishSignIn(FormRequest $request, #[SensitiveParameter] string $before): Response
    {
        $browser = Cookies::secret($request->cookie(Cookies::SIGN_IN));
        $state   = $request->query('state');
        $code    = $request->query('code');
        $error   = $request->query('error');
        $person  = match (true) {
            !$this->sessions->finishSignIn($browser, $state)      => SignInTrouble::Expired,
            $error !== ''                                         => $error === 'access_denied' ? SignInTrouble::Denied : SignInTrouble::GitHubRefused,
            preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $code) !== 1 => SignInTrouble::Expired,
            default                                               => $this->github->identify($code, self::verifier($browser, $state)),
        };
        $done  = [Cookies::clear(Cookies::SIGN_IN)];
        $token = $person === $this->config->operator ? $this->sessions->startSession($person, $before) : null;
        if ($token === null) {
            $trouble = $person instanceof SignInTrouble ? $person : ($person === $this->config->operator ? SignInTrouble::Unavailable : SignInTrouble::NotTheOperator);

            return $this->signInPage($trouble)->with([], $done);
        }

        // The address GitHub sent the browser to holds the code, so the Inbox leads on without it.
        return Response::redirect(303, self::PATH)->with(self::HEADERS, [...$done, Cookies::set(Cookies::SESSION, $token, SessionFile::SESSION_SECONDS)]);
    }

    private function signOut(FormRequest $request, #[SensitiveParameter] string $token): ?Response
    {
        if (!$request->isForm() || $request->isFromElsewhere() || !hash_equals(self::formToken($token), $request->field(SessionBar::FORM))) {
            return null;
        }
        $this->sessions->endSession($token);

        return Response::redirect(303, self::PATH)->with(self::HEADERS, [Cookies::clear(Cookies::SESSION)]);
    }

    private function signInPage(?SignInTrouble $trouble = null): Response
    {
        return $this->shell->page($trouble?->status() ?? 200, 'Inbox', 'inbox-sign-in', new SignInView($trouble))
            ->with(['Content-Security-Policy' => self::SIGN_IN_POLICY] + self::HEADERS);
    }

    /**
     * Runs a page of the signed-in Inbox, and says so when the database does not answer.
     *
     * @param Closure(SessionBar): (Response|Download|null) $page
     */
    private function signedIn(Closure $page, #[SensitiveParameter] string $token, int $endsAt): Response|Download|null
    {
        try {
            $answer = $page(new SessionBar(self::formToken($token), $endsAt));
        } catch (DatabaseFailure) {
            return $this->notice(503, 'The Inbox cannot be read', 'The database does not answer. The messages are still in it. Try again in a few minutes, and run bin/check-host.php if it lasts.');
        }

        return $answer instanceof Response ? $answer->with(self::HEADERS) : $answer;
    }

    private function list(FormRequest $request, SessionBar $bar): ?Response
    {
        $asked = $request->query('page');
        if ($asked !== '' && preg_match('/^[1-9][0-9]{0,5}$/D', $asked) !== 1) {
            return null;
        }
        $total = $this->messages->count();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page  = min($pages, $asked === '' ? 1 : (int) $asked);

        return $this->shell->page(200, 'Inbox', 'inbox', new InboxView($this->messages->page(($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE), $total, $page, $pages, $bar));
    }

    private function message(int $id, SessionBar $bar): ?Response
    {
        $message = $this->messages->find($id);

        return $message === null ? null : $this->shell->page(200, 'Message ' . $id, 'inbox-message', new MessageView($message, $bar));
    }

    private function download(FormRequest $request): Response|Download
    {
        $days = $request->query('days');
        if ($days !== '' && (preg_match('/^[1-9][0-9]{0,2}$/D', $days) !== 1 || (int) $days > self::MOST_DAYS)) {
            return $this->notice(400, 'Nothing was downloaded', 'Name a number of days from 1 to ' . self::MOST_DAYS . ', or download every message.');
        }
        $since = $days === '' ? null : gmdate('Y-m-d H:i:s', $this->now - (int) $days * 86_400);
        $first = $this->messages->before(PHP_INT_MAX, $since, self::PART);
        $name  = 'feedback-' . ($days === '' ? 'all' : 'last-' . $days . '-days') . '-' . gmdate('Y-m-d', $this->now) . '.csv';

        return new Download(200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control'       => 'no-store',
        ] + self::HEADERS, function (Closure $write) use ($first, $since): void {
            $write(Csv::BOM . Csv::row(Csv::HEADINGS));
            for ($part = $first; $part !== [];) {
                $write(implode('', array_map(Csv::message(...), $part)));
                if (count($part) < self::PART) {
                    return;
                }
                try {
                    $part = $this->messages->before($part[count($part) - 1]->id, $since, self::PART);
                } catch (DatabaseFailure) {
                    $write(Csv::row(['', '', '', '', 'The download stopped here, because the database stopped answering. Download the file again.']));

                    return;
                }
            }
        });
    }

    private function notice(int $status, string $title, string $text): Response
    {
        return $this->shell->page($status, $title, 'result', new ResultView($title, $text, false, '', self::PATH))->with(self::HEADERS);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
