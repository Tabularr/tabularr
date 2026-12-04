<?php

declare(strict_types=1);

namespace FeedbackSite;

use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Inbox\Download;
use FeedbackSite\Inbox\InboxPages;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Store\MessageStore;
use FeedbackSite\View\FormView;
use FeedbackSite\View\ResultView;
use Site\Http\Response;

/**
 * The feedback website: the form, and the receiver that keeps what it sends.
 *
 * A message is in the request, in the store, the page that shows a refused form again, and the Inbox.
 * Without a store, as on a host with no config, the form says that it is not working. Without the
 * Inbox, every address under `/inbox` is not found.
 */
final readonly class FeedbackApp
{
    private const string SENT = '/sent';

    public function __construct(
        private Shell $shell,
        private Ledger $ledger,
        private ?MessageStore $store,
        private int $now,
        private ?InboxPages $inbox = null,
    ) {}

    public function handle(FormRequest $request): Response|Download
    {
        // Every request opens the ledger, so the first visit on a later day deletes the day before's.
        $secret = $this->ledger->secret($this->now);
        if (InboxPages::owns($request->path)) {
            $answer = $this->inbox?->handle($request) ?? $this->notFound();

            return $request->method === 'HEAD' ? $answer->withoutBody() : $answer;
        }
        if ($request->method === 'POST' && $request->path === '/') {
            return $this->receive($request, $secret);
        }
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return new Response(405, "Method not allowed\n", [
                'Allow'        => $request->path === '/' ? 'GET, HEAD, POST' : 'GET, HEAD',
                'Content-Type' => 'text/plain; charset=utf-8',
            ]);
        }
        $response = match ($request->path) {
            '/'        => $this->emptyForm($secret),
            self::SENT => $this->result(200, 'Message sent', 'Your message is kept on this website. Only Tabularr’s maintainer reads it, and it is deleted 12 months after it arrived. A reply can come only if you left an address.'),
            default    => $this->notFound(),
        };

        return $request->method === 'HEAD' ? $response->withoutBody() : $response;
    }

    /** The one answer to an address this website does not have, the Inbox's to anyone else included. */
    private function notFound(): Response
    {
        return $this->result(404, 'Page not found', 'This website holds the feedback form and nothing else.');
    }

    private function emptyForm(?string $secret): Response
    {
        return $secret === null || $this->store === null
            ? $this->form(new Submission(), '', Refusal::Unavailable)
            : $this->form(new Submission(), FormToken::issue($secret, $this->now)->text);
    }

    private function receive(FormRequest $request, ?string $secret): Response
    {
        $whole = match (true) {
            $request->isTooLarge() => Refusal::TooLarge,
            !$request->isForm()    => Refusal::NotAForm,
            default                => null,
        };
        if ($whole !== null) {
            return $this->result($whole->status(), 'The message was not sent', $whole->sentence('') . '.', false);
        }

        $sent = Submission::fromRequest($request);
        if ($secret === null) {
            return $this->form($sent, '', Refusal::Unavailable);
        }
        $token   = FormToken::read($request->field(Submission::TOKEN), $secret, $this->now);
        $refusal = match (true) {
            $request->isFromElsewhere()   => Refusal::Elsewhere,
            $token === null               => Refusal::OldForm,
            $sent->trap !== ''            => Refusal::Trap,
            $token->isTooFast($this->now) => Refusal::TooFast,
            default                       => $sent->refusal() ?? $this->deliver($sent, $token, $request->address),
        };
        if ($refusal === null) {
            return Response::redirect(303, self::SENT);
        }

        // A form that can still be sent keeps its proof, so sending it again needs no wait.
        $next = $token === null || $refusal === Refusal::SentBefore ? FormToken::issue($secret, $this->now) : $token;

        return $this->form($sent, $next->text, $refusal);
    }

    /** Keeps a message, and answers why it could not be, or null once it is kept. */
    private function deliver(Submission $sent, FormToken $token, string $address): ?Refusal
    {
        if ($this->store === null) {
            return Refusal::Unavailable;
        }
        $place = $this->ledger->reserve($address, $token, $this->now);
        if ($place instanceof Refusal) {
            return $place;
        }
        $refused = $this->store->keep($sent, $token->id, $this->now);
        if ($refused === null) {
            $this->ledger->confirm($place, $this->now);

            return null;
        }
        $this->ledger->giveBack($place, $this->now);

        return $refused;
    }

    /** How many seconds until a limit takes a message again. A sender's count starts again at midnight UTC. */
    private function wait(?Refusal $refusal): int
    {
        return $refusal === Refusal::SenderLimit ? 86_400 - $this->now % 86_400 : 0;
    }

    private function form(Submission $values, string $token, ?Refusal $refusal = null): Response
    {
        return $this->shell->page($refusal?->status() ?? 200, 'Send feedback', 'form', new FormView($values, $token, $this->wait($refusal), $refusal));
    }

    private function result(int $status, string $title, string $text, bool $isEnd = true): Response
    {
        return $this->shell->page($status, $title, 'result', new ResultView($title, $text, $isEnd, $this->shell->urls->main('/')));
    }
}
