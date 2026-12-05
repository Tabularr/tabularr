<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Session;
use PresetSite\Accounts\Visitors;
use PresetSite\Catalog\Preset;
use PresetSite\Community\PublicPresets;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\RateRefusal;
use PresetSite\Ratings\Ratings;
use PresetSite\Reports\Report;
use PresetSite\Reports\ReportEnd;
use PresetSite\Reports\Reports;
use PresetSite\Reviews\Blocks;
use PresetSite\View\NoticeView;
use PresetSite\View\Pages;
use PresetSite\View\ReportView;
use Site\Http\Response;

/**
 * Answers what people do with a public preset: rating it, copying it, and reporting it.
 *
 * Rating needs an account and the token of its session. Copying and reporting need none, so a form of theirs
 * counts when a page of this site sent it. While accounts are closed, the paths are the operator's alone.
 */
final readonly class CommunityPages implements PageHandler
{
    public const string RATE = '/rate/';
    public const string COPIED = '/copied/';
    public const string REPORT = '/report/';

    /** I Use This in Tabularr: a person who saved it in the app says so, which lets them rate it. */
    public const string USED = '/used/';

    /** The field of a rating. Empty takes it back. */
    public const string STARS = 'stars';

    private const string PATH = '~^/(rate|copied|report|used)/([0-9a-f]{8})$~D';

    public function __construct(
        private Pages $pages,
        private Switches $switches,
        private Visitors $visitors,
        private PublicPresets $community,
        private Ratings $ratings,
        private Downloads $downloads,
        private Reports $reports,
        private Blocks $blocks,
        private Limits $limits,
    ) {}

    public function answers(string $path): bool
    {
        return preg_match(self::PATH, $path) === 1;
    }

    public function handle(WebRequest $request): Response
    {
        $methods = str_starts_with($request->path(), self::REPORT) ? ['GET', 'HEAD', 'POST'] : ['POST'];

        return $this->visitors->guarded($request, $methods, fn(): Response => $this->route($request));
    }

    private function route(WebRequest $request): Response
    {
        preg_match(self::PATH, $request->path(), $m);
        [, $what, $id] = $m + ['', '', ''];
        $session       = $this->visitors->sessionOrFail($request);
        $preset        = $this->visitors->isOpenTo($session) ? $this->pages->catalog->find($id) ?? $this->community->find($id) : null;
        if ($preset === null) {
            return $this->pages->notFound($this->visitors->bar($request, $session));
        }

        return match ($what) {
            'rate'   => $this->rate($request, $session, $preset),
            'copied' => $this->copied($request, $session, $preset),
            'used'   => $this->used($request, $session, $preset),
            default  => $this->report($request, $session, $preset),
        };
    }

    private function rate(WebRequest $request, ?Session $session, Preset $preset): Response
    {
        if ($session === null) {
            return $this->refused(403, 'You are not signed in.', $preset, $request, null);
        }
        $refusal = $this->visitors->refusal($request, $session);
        if ($refusal !== null) {
            return $refusal;
        }
        $stars = $request->field(self::STARS);
        if ($stars === '') {
            $this->ratings->takeBack($session->person->id, $preset->id);

            return Response::redirect(303, $preset->url());
        }
        if (preg_match('/^[1-5]$/D', $stars) !== 1) {
            return $this->refused(422, 'Choose one to five stars.', $preset, $request, $session);
        }
        $problem = $this->ratings->rate($session->person, $preset->id, (int) $stars);

        return $problem === null ? Response::redirect(303, $preset->url()) : $this->refused(422, $problem->sentence(), $preset, $request, $session);
    }

    /**
     * Takes a person's word that they use a preset they saved in Tabularr, as a download of theirs would say, so that
     * they can rate it. It counts no download, because the app counted the save, and the website learns nothing more.
     */
    private function used(WebRequest $request, ?Session $session, Preset $preset): Response
    {
        if ($session === null) {
            return $this->refused(403, 'You are not signed in.', $preset, $request, null);
        }
        $refusal = $this->visitors->refusal($request, $session);
        if ($refusal !== null) {
            return $refusal;
        }
        $problem = $this->ratings->refusal($session->person, $preset->id);
        if ($problem !== null && $problem !== RateRefusal::NotDownloaded) {
            return $this->refused(422, $problem->sentence(), $preset, $request, $session);
        }
        if ($problem === RateRefusal::NotDownloaded && !$this->downloads->used($session->person->id, $preset->id)) {
            return $this->refused(429, 'You said you use 60 presets today. Say it of this one tomorrow, after midnight UTC.', $preset, $request, $session);
        }

        return Response::redirect(303, $preset->url() . '#rating');
    }

    /** Counts a copy, which the page's script names when someone chose it. It answers nothing. */
    private function copied(WebRequest $request, ?Session $session, Preset $preset): Response
    {
        if (!$this->visitors->isOwnForm($request)) {
            return new Response(403, '', ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $this->downloads->count($preset->id, $request, $session);

        return new Response(204, '');
    }

    private function report(WebRequest $request, ?Session $session, Preset $preset): Response
    {
        if (!$request->isPost()) {
            return $this->reportPage($request, $session, $preset, new Report(null));
        }
        if ($session !== null) {
            $refusal = $this->visitors->refusal($request, $session);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($this->blocks->find($session->person->id) !== null) {
                return $this->refused(403, 'This account cannot report presets. Your account page says why.', $preset, $request, $session);
            }
        } elseif (!$this->visitors->isOwnForm($request)) {
            return $this->refused(403, 'The form did not come from a page of this website. Open the preset again and report it there.', $preset, $request, null);
        }
        if ($this->switches->readOnly) {
            return $this->refused(503, 'The website is read only at the moment. Try again later, or write to contact@tabularr.com.', $preset, $request, $session);
        }
        $report  = Report::fromRequest($request);
        $problem = $report->problem();
        if ($problem !== null) {
            return $this->reportPage($request, $session, $preset, $report, $problem);
        }
        $isWithin = $this->limits->allowsAddress(Limit::Report, $request->address);
        if (!$isWithin || ($session !== null && !$this->limits->allowsPerson(Limit::Report, $session->person->id))) {
            return $this->refused(429, 'Five reports a day are taken from one person. Report this one tomorrow, after midnight UTC, or write to contact@tabularr.com.', $preset, $request, $session);
        }
        $end  = $this->reports->add($preset->id, $report, $request->address);
        $said = match ($end) {
            ReportEnd::Taken => ['It was reported', 'A person from the project looks at it by hand. Thank you.'],
            ReportEnd::Again => ['It was reported before', 'A report of this preset came from your internet connection already, and nobody has looked at it yet.'],
            ReportEnd::Gone  => ['It is gone', 'The preset is not public any more.'],
        };

        return $this->pages->notice($end === ReportEnd::Gone ? 404 : 200, new NoticeView($said[0], $said[1]), $this->visitors->bar($request, $session));
    }

    private function reportPage(WebRequest $request, ?Session $session, Preset $preset, Report $report, string $problem = ''): Response
    {
        $view = new ReportView($preset->id, $preset->name, $report, $problem, $this->pages->privacyUrl(), $session, $this->switches->readOnly);

        return $this->pages->page($problem === '' ? 200 : 422, 'Report ' . $preset->name, 'report', $view, '', $this->visitors->bar($request, $session));
    }

    private function refused(int $status, string $sentence, Preset $preset, WebRequest $request, ?Session $session): Response
    {
        return $this->pages->notice($status, new NoticeView('Nothing was changed', $sentence, link: $preset->url(), label: 'Back to the preset'), $this->visitors->bar($request, $session));
    }
}
