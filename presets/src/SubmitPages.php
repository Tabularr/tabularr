<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Session;
use PresetSite\Accounts\SignIn;
use PresetSite\Accounts\Visitors;
use PresetSite\Catalog\Drawing;
use PresetSite\Drawings\DrawClient;
use PresetSite\Drawings\DrawnPreset;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Releases\ReleaseNotes;
use PresetSite\Reviews\Blocks;
use PresetSite\Submissions\About;
use PresetSite\Submissions\Drafts;
use PresetSite\Submissions\SendRefusal;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;
use PresetSite\View\Pages;
use PresetSite\View\RulesView;
use PresetSite\View\SubmitView;
use PresetSite\View\YourPresetsView;
use PresetSite\View\YourPresetView;
use Site\Http\Response;

/**
 * Answers the pages of submitting: pasting a preset, its checks and preview, sending it, what a person
 * sent, and the rules.
 */
final readonly class SubmitPages implements PageHandler
{
    public const string SUBMIT = '/submit';

    public const string SEND = '/submit/send';

    public const string DISCARD = '/submit/discard';

    public const string YOURS = '/yours';

    public const string RULES = '/rules';

    /** The field of the pasted preset. */
    public const string JSON = 'preset';

    /** The field of the draft's mark. */
    public const string DRAFT = 'draft';

    /** The paths that are whole, with the methods each answers. */
    private const array METHODS = [
        self::SUBMIT  => ['GET', 'HEAD', 'POST'],
        self::SEND    => ['POST'],
        self::DISCARD => ['POST'],
        self::YOURS   => ['GET', 'HEAD'],
        self::RULES   => ['GET', 'HEAD'],
    ];

    /** The paths with a part that varies: a drawing of the draft, and a preset of one's own with its parts. */
    private const string DRAFT_DRAWING = '~^/draft/([a-z]+)$~D';
    private const string YOUR_PRESET = '~^/yours/([0-9a-f]{8})(?:/(\d{1,5})(?=/|$))?(?:/([A-Za-z0-9.-]+))?$~D';

    private const string WITHDRAW = 'withdraw';
    private const string DELETE = 'delete';

    /** The query string key and the field of the preset a new version replaces. */
    public const string REPLACES = 'replaces';

    /** The field of the version that is withdrawn. */
    public const string NUMBER = 'number';
    public const string SURE = 'sure';

    /**
     * @param list<string> $banned The operator's own list of words no text may hold.
     */
    public function __construct(
        private Pages $pages,
        private Switches $switches,
        private Visitors $visitors,
        private Limits $limits,
        private DrawClient $drawings,
        private Drafts $drafts,
        private Submissions $submissions,
        private Blocks $blocks,
        private ReleaseNotes $notes,
        private array $banned,
    ) {}

    public function answers(string $path): bool
    {
        return isset(self::METHODS[$path]) || preg_match(self::DRAFT_DRAWING, $path) === 1 || preg_match(self::YOUR_PRESET, $path) === 1;
    }

    public function handle(WebRequest $request): Response
    {
        $methods = self::METHODS[$request->path()] ?? match (basename($request->path())) {
            self::WITHDRAW => ['POST'],
            self::DELETE   => ['GET', 'HEAD', 'POST'],
            default        => ['GET', 'HEAD'],
        };

        return $this->visitors->guarded($request, $methods, fn(): Response => $this->route($request));
    }

    private function route(WebRequest $request): Response
    {
        $session = $this->visitors->sessionOrFail($request);
        if ($request->path() === self::RULES) {
            return $this->pages->page(200, 'Rules for presets', 'rules', new RulesView(), 'What a preset on this website may hold.', $this->visitors->bar($request, $session));
        }
        if ($session === null) {
            return Response::redirect(303, AccountPages::SIGN_IN . '?' . SignIn::TO . '=' . rawurlencode(SignIn::leadsTo($request->path())));
        }
        $refusal = $request->isPost() ? $this->visitors->refusal($request, $session) : null;
        if ($refusal !== null) {
            return $refusal;
        }

        return match (true) {
            $request->path() === self::SUBMIT                                     => $request->isPost() ? $this->check($request, $session) : $this->submitPage($request, $session),
            $request->path() === self::SEND                                       => $this->send($request, $session),
            $request->path() === self::DISCARD                                    => $this->discard($session),
            $request->path() === self::YOURS                                      => $this->pages->page(200, 'Your presets', 'yours', new YourPresetsView($this->submissions->of($session->person->id), $this->notes->of($session->person->id)), '', $this->visitors->bar($request, $session)),
            preg_match(self::DRAFT_DRAWING, $request->path(), $m) === 1           => $this->drawing($request, $session, $m[1], fn(Drawing $drawing): ?string => $this->drafts->drawing($session->person->id, $drawing)),
            preg_match(self::YOUR_PRESET, $request->path(), $m) === 1             => $this->yourPreset($request, $session, $m[1], (int) ($m[2] ?? 0), $m[3] ?? ''),
            default                                                               => $this->notFound($request, $session),
        };
    }

    /** Checks and draws a pasted preset. One that is taken becomes the person's draft. */
    private function check(WebRequest $request, Session $session): Response
    {
        $text     = $request->field(self::JSON);
        $replaces = self::replaces($request);
        if (trim($text) === '') {
            return $this->submitPage($request, $session, $text, ['Paste a preset first.']);
        }
        if ($this->blocks->find($session->person->id) !== null) {
            return $this->submitPage($request, $session, $text, refusal: SendRefusal::Blocked, status: 403);
        }
        if (!$this->limits->allowsPerson(Limit::Preview, $session->person->id)) {
            return $this->submitPage($request, $session, $text, ['You had 30 presets checked in the last hour. Try again in an hour.'], status: 429);
        }
        $drawn = $this->drawings->drawFor($session->person->id, $text);
        if (!$drawn instanceof DrawnPreset) {
            // A preset that could not be drawn says nothing against the draft before it.
            if ($drawn->fault === null) {
                $this->drafts->delete($session->person->id);
            }

            return $this->submitPage($request, $session, $text, $drawn->sentences);
        }
        $this->drafts->keep($session->person->id, $drawn, $this->pages->catalog->version);

        return Response::redirect(303, self::SUBMIT . ($replaces === '' ? '' : '?' . self::REPLACES . '=' . $replaces));
    }

    private function send(WebRequest $request, Session $session): Response
    {
        $about    = About::fromRequest($request);
        $draft    = $this->drafts->find($session->person->id);
        $problems = $draft === null ? [] : $about->problems($this->pages->catalog->categories($draft->kind), $this->banned);
        if ($problems !== []) {
            return $this->submitPage($request, $session, about: $about, aboutProblems: $problems, status: 422);
        }
        $sent = $this->submissions->send($session->person, $about, $request->field(self::DRAFT), self::replaces($request));

        return $sent instanceof SendRefusal
            ? $this->submitPage($request, $session, about: $about, refusal: $sent, status: 422)
            : Response::redirect(303, self::YOURS . '/' . $sent);
    }

    private function discard(Session $session): Response
    {
        $this->drafts->delete($session->person->id);

        return Response::redirect(303, self::SUBMIT);
    }

    /**
     * @param string                $text     The pasted text to show again, when it was not taken.
     * @param list<string>          $problems Why it was not taken.
     * @param array<string, string> $aboutProblems
     */
    private function submitPage(WebRequest $request, Session $session, string $text = '', array $problems = [], ?About $about = null, array $aboutProblems = [], ?SendRefusal $refusal = null, int $status = 0): Response
    {
        $draft = $problems === [] ? $this->drafts->find($session->person->id) : null;
        $view  = new SubmitView(
            $session,
            $draft,
            $draft === null ? [] : $this->pages->catalog->categories($draft->kind),
            $draft === null ? [] : $this->submissions->replaceable($session->person->id, $draft->kind),
            self::replaces($request),
            $this->pages->catalog->files,
            $text,
            $problems,
            $about,
            $aboutProblems,
            $refusal,
            $this->switches->readOnly,
            $draft === null ? 0 : $this->submissions->sentToday($session->person),
            $this->submissions->isNewAccount($session->person),
        );

        return $this->pages->page($status !== 0 ? $status : ($problems === [] ? 200 : 422), 'Submit a preset', 'submit', $view, '', $this->visitors->bar($request, $session));
    }

    private function yourPreset(WebRequest $request, Session $session, string $id, int $number, string $part): Response
    {
        $versions = $this->submissions->versions($session->person->id, $id);
        $version  = $number === 0 ? $versions[0] ?? null : array_find($versions, static fn(Submission $version): bool => $version->number === $number);
        if ($version === null) {
            return $this->notFound($request, $session);
        }

        return match ($part) {
            ''               => $this->pages->page(200, $version->name, 'your-preset', new YourPresetView($version, $versions, $this->notes->of($session->person->id)[$id] ?? null, $session, $this->pages->catalog, $this->switches->readOnly), '', $this->visitors->bar($request, $session)),
            self::WITHDRAW   => $this->withdraw($request, $session, $id),
            self::DELETE     => $this->deletePreset($request, $session, $version),
            $version->file() => self::file($version),
            default          => $this->drawing($request, $session, $part, fn(Drawing $drawing): ?string => $this->submissions->drawing($session->person->id, $id, $version->number, $drawing)),
        };
    }

    private function withdraw(WebRequest $request, Session $session, string $id): Response
    {
        $this->submissions->withdraw($session->person->id, $id, (int) $request->field(self::NUMBER));

        return Response::redirect(303, self::YOURS);
    }

    private function deletePreset(WebRequest $request, Session $session, Submission $version): Response
    {
        if ($request->isPost() && $request->field(self::SURE) === '1') {
            $this->submissions->delete($session->person->id, $version->id);

            return Response::redirect(303, self::YOURS);
        }

        return $this->pages->page(200, 'Delete ' . $version->name, 'your-preset-delete', new YourPresetView($version, [$version], null, $session, $this->pages->catalog, $this->switches->readOnly), '', $this->visitors->bar($request, $session));
    }

    /** The preset a form or an address names as the one to replace, or empty. */
    private static function replaces(WebRequest $request): string
    {
        $id = $request->isPost() ? $request->field(self::REPLACES) : $request->query(self::REPLACES);

        return preg_match('/^[0-9a-f]{8}$/D', $id) === 1 ? $id : '';
    }

    private static function file(Submission $preset): Response
    {
        return new Response(200, $preset->json, ['Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $preset->file() . '"']);
    }

    /**
     * @param \Closure(Drawing): ?string $read
     */
    private function drawing(WebRequest $request, Session $session, string $name, \Closure $read): Response
    {
        $drawing = Drawing::tryFrom($name);
        $html    = $drawing === null ? null : $read($drawing);

        return $html === null
            ? $this->notFound($request, $session)
            : $this->pages->drawing($html, $request->query('theme'));
    }

    private function notFound(WebRequest $request, Session $session): Response
    {
        return $this->pages->notFound($this->visitors->bar($request, $session));
    }
}
