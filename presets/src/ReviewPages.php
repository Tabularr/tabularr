<?php

declare(strict_types=1);

namespace PresetSite;

use Closure;
use PresetSite\Accounts\Session;
use PresetSite\Accounts\SignIn;
use PresetSite\Accounts\Visitors;
use PresetSite\Catalog\Drawing;
use PresetSite\Collections\Collections;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Bursts;
use PresetSite\Ratings\Ratings;
use PresetSite\Releases\Redrawing;
use PresetSite\Releases\ReleaseNotes;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Releases\ShownRelease;
use PresetSite\Reports\Reports;
use PresetSite\Reviews\Author;
use PresetSite\Reviews\Blocks;
use PresetSite\Reviews\Decisions;
use PresetSite\Reviews\ReviewList;
use PresetSite\Reviews\ReviewQueue;
use PresetSite\Reviews\ReviewRefusal;
use PresetSite\Reviews\Reviews;
use PresetSite\Reviews\Verdict;
use PresetSite\Submissions\About;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;
use PresetSite\View\Pager;
use PresetSite\View\Pages;
use PresetSite\View\ReviewAskView;
use PresetSite\View\ReviewCollectionsView;
use PresetSite\View\ReviewListView;
use PresetSite\View\ReviewLogView;
use PresetSite\View\ReviewPeopleView;
use PresetSite\View\ReviewPersonView;
use PresetSite\View\ReviewRatingsView;
use PresetSite\View\ReviewReleaseView;
use PresetSite\View\ReviewReportsView;
use PresetSite\View\ReviewTabs;
use PresetSite\View\ReviewVersionView;
use Site\Http\Response;

/**
 * Answers the pages of the review, for the operator alone. To anyone else who is signed in there are none.
 *
 * Who the operator is stands in the config, so no change of the database makes a reviewer. Removing a
 * preset and blocking an account ask for a sign-in that is at most a quarter of an hour old.
 */
final readonly class ReviewPages implements PageHandler
{
    public const string REVIEW = '/review';

    /** The fields of the forms. */
    public const string MARK = 'mark';
    public const string REMOVES = 'removes';
    public const string UP_TO = 'up_to';
    public const string FINE = 'fine';

    /** How old the sign-in may be that removes and blocks. */
    private const int FRESH_SECONDS = 900;

    private const int MOST_CHANGED = 200;

    private const string VERSION = '~^/review/([0-9a-f]{8})/(\d{1,5})(?:/([a-z]+))?$~D';
    private const string REMOVE = '~^/review/([0-9a-f]{8})/remove$~D';
    private const string PERSON = '~^/review/people/(\d{1,15})(?:/(block|unblock|void|unvoid))?$~D';
    private const string REPORTED = '~^/review/reports/([0-9a-f]{8})/(dismiss|not-fine)$~D';
    private const string COLLECTION = '~^/review/collections/([0-9a-f]{8})/(approve|refuse|remove)$~D';

    /**
     * @param list<string> $banned The operator's own list of words no text may hold.
     */
    public function __construct(
        private Pages $pages,
        private Switches $switches,
        private Visitors $visitors,
        private Reviews $reviews,
        private ReviewQueue $queue,
        private Decisions $decisions,
        private Blocks $blocks,
        private Submissions $submissions,
        private ShownRelease $release,
        private Redrawing $redrawing,
        private ReleaseNotes $notes,
        private Reports $reports,
        private Ratings $ratings,
        private Bursts $bursts,
        private array $banned,
        private int $now,
        private Collections $collections,
    ) {}

    public function answers(string $path): bool
    {
        return $path === self::REVIEW || str_starts_with($path, self::REVIEW . '/');
    }

    public function handle(WebRequest $request): Response
    {
        $methods = match (true) {
            preg_match('~/(?:approve|refuse|unblock|void|unvoid|dismiss|not-fine)$~D', $request->path()) === 1,
            preg_match(self::COLLECTION, $request->path()) === 1                       => ['POST'],
            preg_match('~/(?:remove|block|release)$~D', $request->path()) === 1 => ['GET', 'HEAD', 'POST'],
            default                                                                     => ['GET', 'HEAD'],
        };

        return $this->visitors->guarded($request, $methods, fn(): Response => $this->route($request));
    }

    private function route(WebRequest $request): Response
    {
        $session = $this->visitors->sessionOrFail($request);
        if ($session === null) {
            return Response::redirect(303, AccountPages::SIGN_IN . '?' . SignIn::TO . '=' . rawurlencode(SignIn::leadsTo($request->path())));
        }
        if (!$session->isOperator) {
            return $this->notFound($request, $session);
        }
        $refusal = $request->isPost() ? $this->visitors->refusal($request, $session) : null;
        if ($refusal !== null) {
            return $refusal;
        }
        $path = $request->path();
        $list = array_find(ReviewList::cases(), static fn(ReviewList $list): bool => ReviewTabs::url($list) === $path);

        return match (true) {
            $list !== null                                => $this->listPage($request, $session, $list),
            $path === ReviewTabs::PEOPLE                  => $this->peoplePage($request, $session),
            $path === ReviewTabs::REPORTS                 => $this->reportsPage($request, $session),
            $path === ReviewTabs::COLLECTIONS             => $this->collectionsPage($request, $session),
            preg_match(self::COLLECTION, $path, $m) === 1 => $this->decideCollection($request, $session, $m[1], $m[2]),
            $path === ReviewTabs::RATINGS                 => $this->page($request, $session, 200, 'Ratings', 'review-ratings', new ReviewRatingsView($this->tabs($request), $this->bursts->listed())),
            preg_match(self::REPORTED, $path, $m) === 1   => $this->decideReports($request, $session, $m[1], $m[2]),
            $path === ReviewTabs::LOG                     => $this->logPage($request, $session),
            $path === ReviewTabs::RELEASE                 => $request->isPost() ? $this->switchRelease($request, $session) : $this->releasePage($request, $session),
            preg_match(self::PERSON, $path, $m) === 1     => $this->person($request, $session, (int) $m[1], $m[2] ?? ''),
            preg_match(self::REMOVE, $path, $m) === 1     => $this->remove($request, $session, $m[1]),
            preg_match(self::VERSION, $path, $m) === 1    => $this->version($request, $session, $m[1], (int) $m[2], $m[3] ?? ''),
            default                                       => $this->notFound($request, $session),
        };
    }

    private function listPage(WebRequest $request, Session $session, ReviewList $list): Response
    {
        $page = self::pageOf($request);

        return $this->page($request, $session, 200, $list === ReviewList::Waiting ? 'Review' : $list->label(), 'review-list', new ReviewListView(
            $this->tabs($request),
            $list,
            $this->queue->page($list, $page),
            new Pager($request->path(), $page, $this->queue->count($list), ReviewQueue::PER_PAGE),
        ));
    }

    private function peoplePage(WebRequest $request, Session $session): Response
    {
        $page = self::pageOf($request);

        return $this->page($request, $session, 200, 'People', 'review-people', new ReviewPeopleView($this->tabs($request), $this->queue->people($page), new Pager($request->path(), $page, $this->queue->countPeople(), ReviewQueue::PER_PAGE)));
    }

    private function reportsPage(WebRequest $request, Session $session, ?ReviewRefusal $refusal = null): Response
    {
        return $this->page($request, $session, $refusal === null ? 200 : 422, 'Reports', 'review-reports', new ReviewReportsView($this->tabs($request), $session, $this->reports->queue(), $this->reports->fine(), $refusal, $this->switches->readOnly));
    }

    private function collectionsPage(WebRequest $request, Session $session, string $problem = ''): Response
    {
        $waiting = $this->collections->waiting();
        $view    = new ReviewCollectionsView($this->tabs($request), $session, $waiting, $this->collections->approved(), $problem, $this->switches->readOnly, $this->collections->namesOf($waiting));

        return $this->page($request, $session, $problem === '' ? 200 : 422, 'Collections', 'review-collections', $view);
    }

    /** Approves, refuses, or takes down a collection. A refusal and a removal need a reason its author reads. */
    private function decideCollection(WebRequest $request, Session $session, string $id, string $what): Response
    {
        $verdict = Verdict::fromRequest($request);
        if ($what !== 'approve' && $verdict->problem() !== null) {
            return $this->collectionsPage($request, $session, (string) $verdict->problem());
        }
        $done = match ($what) {
            'approve' => $this->collections->approve($id),
            'refuse'  => $this->collections->refuse($id, $verdict),
            default   => $this->collections->remove($id, $verdict),
        };

        return $done ? Response::redirect(303, ReviewTabs::COLLECTIONS) : $this->collectionsPage($request, $session, 'That collection was decided already.');
    }

    private function decideReports(WebRequest $request, Session $session, string $id, string $part): Response
    {
        $refusal = $part === 'dismiss'
            ? $this->reviews->dismiss($id, (int) $request->field(self::UP_TO), $request->field(self::FINE) === '1', $this->pages->catalog->find($id)->name ?? '')
            : $this->reviews->endFine($id);

        return $refusal === null ? Response::redirect(303, ReviewTabs::REPORTS) : $this->reportsPage($request, $session, $refusal);
    }

    private function logPage(WebRequest $request, Session $session): Response
    {
        $page = self::pageOf($request);

        return $this->page($request, $session, 200, 'Log', 'review-log', new ReviewLogView(
            $this->tabs($request),
            $this->decisions->newest(ReviewQueue::PER_PAGE, ($page - 1) * ReviewQueue::PER_PAGE),
            new Pager($request->path(), $page, $this->decisions->count(), ReviewQueue::PER_PAGE),
        ));
    }

    private function releasePage(WebRequest $request, Session $session, ?ReviewRefusal $refusal = null): Response
    {
        return $this->page($request, $session, $refusal === null ? 200 : 422, 'New release', 'review-release', new ReviewReleaseView(
            $this->tabs($request),
            $session,
            $this->release->name(),
            $this->release->uploaded(),
            $this->redrawing->left(),
            $this->redrawing->counts(),
            $this->redrawing->changed(self::MOST_CHANGED),
            $refusal,
            $this->switches->readOnly,
        ));
    }

    private function switchRelease(WebRequest $request, Session $session): Response
    {
        $refusal = $this->reviews->switchRelease();

        return $refusal === null ? Response::redirect(303, ReviewTabs::RELEASE) : $this->releasePage($request, $session, $refusal);
    }

    private function version(WebRequest $request, Session $session, string $id, int $number, string $part): Response
    {
        $version = $this->reviews->find($id, $number);
        $drawing = Drawing::tryFrom($part);

        return match (true) {
            $version === null   => $this->notFound($request, $session),
            $part === ''        => $this->versionPage($request, $session, $version),
            $part === 'approve' => $this->approve($request, $session, $version),
            $part === 'refuse'  => $this->refuse($request, $session, $version),
            $drawing !== null   => $this->drawing($request, $session, $version, $drawing),
            default             => $this->notFound($request, $session),
        };
    }

    private function approve(WebRequest $request, Session $session, Submission $version): Response
    {
        $about    = About::ofReviewer($request, $version);
        $problems = $about->problems($this->pages->catalog->categories($version->kind), $this->banned);
        if ($problems !== []) {
            return $this->versionPage($request, $session, $version, $about, $problems);
        }
        $refusal = $this->reviews->approve($version->id, $version->number, $request->field(self::MARK), $about);

        return $refusal === null ? Response::redirect(303, self::REVIEW) : $this->versionPage($request, $session, $version, refusal: $refusal);
    }

    private function refuse(WebRequest $request, Session $session, Submission $version): Response
    {
        $verdict = Verdict::fromRequest($request);
        $problem = $verdict->problem();
        if ($problem !== null) {
            return $this->versionPage($request, $session, $version, verdict: $verdict, problem: $problem);
        }
        $refusal = $this->reviews->refuse($version->id, $version->number, $request->field(self::MARK), $verdict);

        return $refusal === null ? Response::redirect(303, self::REVIEW) : $this->versionPage($request, $session, $version, refusal: $refusal);
    }

    /**
     * @param array<string, string> $aboutProblems
     */
    private function versionPage(WebRequest $request, Session $session, Submission $version, ?About $about = null, array $aboutProblems = [], Verdict $verdict = new Verdict(null), string $problem = '', ?ReviewRefusal $refusal = null): Response
    {
        $public = array_find($this->reviews->versions($version->id), static fn(Submission $other): bool => $other->isPublic && $other->number !== $version->number);

        return $this->page($request, $session, $aboutProblems === [] && $problem === '' && $refusal === null ? 200 : 422, $version->name, 'review-version', new ReviewVersionView(
            $this->tabs($request),
            $session,
            $version,
            $public,
            $version->author === null ? null : $this->queue->person($version->author),
            $this->pages->catalog->categories($version->kind),
            $this->pages->catalog->files,
            $this->release->uploaded(),
            $this->notes->in($this->release->uploaded(), $version->id, $version->number),
            $this->switches->readOnly,
            $about,
            $aboutProblems,
            $verdict,
            $problem,
            $refusal,
        ));
    }

    private function drawing(WebRequest $request, Session $session, Submission $version, Drawing $drawing): Response
    {
        $html = $this->queue->drawing($version->id, $version->number, $drawing);

        return $html === null ? $this->notFound($request, $session) : $this->pages->drawing($html, $request->query('theme'));
    }

    private function remove(WebRequest $request, Session $session, string $id): Response
    {
        $version = array_find($this->reviews->versions($id), static fn(Submission $version): bool => $version->isPublic);
        if ($version === null) {
            return $this->notFound($request, $session);
        }

        return $this->ask(
            $request,
            $session,
            'Remove ' . $version->name,
            'Every version of it goes: the public one, the older ones, and one that waits, with its ratings and its count of downloads. Its author reads the reason and the note. Copies people have stay theirs.' . $this->aboutReports($version),
            'Remove it',
            $version->reviewUrl(),
            false,
            fn(Verdict $verdict): ?ReviewRefusal => $this->reviews->remove($id, $verdict),
            ReviewTabs::url(ReviewList::Removed),
        );
    }

    /** What removing a preset does to its reports, and to its author with them. */
    private function aboutReports(Submission $version): string
    {
        $open = $this->reports->open($version->id);

        return match (true) {
            $open === 0                                                                                 => '',
            $version->author !== null && $this->reviews->endsWithBlock($version->author, 1) => ' Its ' . ($open === 1 ? 'open report is' : number_format($open) . ' open reports are') . ' upheld with it. It is the third preset of this author that reports take down, so the account is blocked.',
            default                                                                                     => ' Its ' . ($open === 1 ? 'open report is' : number_format($open) . ' open reports are') . ' upheld with it. Three presets taken down so block their author’s account.',
        };
    }

    private function person(WebRequest $request, Session $session, int $id, string $part): Response
    {
        $author = $this->queue->person($id);
        if ($author === null) {
            return $this->notFound($request, $session);
        }

        return match ($part) {
            'block'   => $this->block($request, $session, $author),
            'unblock' => $this->unblock($id),
            'void'    => $this->void($id, true),
            'unvoid'  => $this->void($id, false),
            default   => $this->page($request, $session, 200, $author->person->login, 'review-person', new ReviewPersonView($this->tabs($request), $session, $author, $this->submissions->of($id), $this->decisions->of($id), $this->blocks->find($id), $this->switches->readOnly, $this->ratings->of($id))),
        };
    }

    private function block(WebRequest $request, Session $session, Author $author): Response
    {
        $person = $author->person;

        return $this->ask(
            $request,
            $session,
            'Block ' . $person->login,
            'The account can send nothing more, and what it has waiting is refused. The person can still sign in, read the reason and the note, download their copy, and delete the account. The block outlives the account.',
            'Block the account',
            ReviewTabs::PEOPLE . '/' . $person->id,
            true,
            fn(Verdict $verdict): ?ReviewRefusal => $this->reviews->block($person->id, $verdict, $request->field(self::REMOVES) === '1'),
            ReviewTabs::PEOPLE . '/' . $person->id,
        );
    }

    private function void(int $person, bool $isVoid): Response
    {
        $this->reviews->void($person, $isVoid);

        return Response::redirect(303, ReviewTabs::PEOPLE . '/' . $person);
    }

    private function unblock(int $person): Response
    {
        $this->reviews->unblock($person);

        return Response::redirect(303, ReviewTabs::PEOPLE . '/' . $person);
    }

    /**
     * Asks for the reason, the note, and a sign-in that is new, and then decides.
     *
     * @param Closure(Verdict): ?ReviewRefusal $decide
     */
    private function ask(WebRequest $request, Session $session, string $title, string $text, string $label, string $back, bool $offersAll, Closure $decide, string $done): Response
    {
        $isFresh = $this->now - $session->signedInAt <= self::FRESH_SECONDS;
        $verdict = $request->isPost() ? Verdict::fromRequest($request) : new Verdict(null);
        $problem = $request->isPost() ? $verdict->problem() : null;
        $refusal = null;
        if ($request->isPost() && $isFresh && $problem === null) {
            $refusal = $decide($verdict);
            if ($refusal === null) {
                return Response::redirect(303, $done);
            }
        }
        $view     = new ReviewAskView($session, $title, $text, $label, $request->path(), $back, $offersAll, $isFresh, $verdict, (string) $problem, $refusal);
        $response = $this->page($request, $session, $request->isPost() ? 422 : 200, $title, 'review-ask', $view);

        return $isFresh ? $response : Visitors::toGitHub($response);
    }

    private function tabs(WebRequest $request): ReviewTabs
    {
        $counts = $this->redrawing->counts();
        $behind = $this->release->isBehind() ? $this->redrawing->left() + array_sum($counts) - ($counts[ReleaseResult::Same->value] ?? 0) : 0;

        return new ReviewTabs($request->path(), $this->queue->count(ReviewList::Waiting), $behind, $this->reports->count(), $this->bursts->count(), $this->collections->countWaiting());
    }

    private function page(WebRequest $request, Session $session, int $status, string $title, string $template, object $view): Response
    {
        return $this->pages->page($status, $title, $template, $view, '', $this->visitors->bar($request, $session));
    }

    private function notFound(WebRequest $request, Session $session): Response
    {
        return $this->pages->notFound($this->visitors->bar($request, $session));
    }

    private static function pageOf(WebRequest $request): int
    {
        return min(10_000, max(1, (int) $request->query('page')));
    }
}
