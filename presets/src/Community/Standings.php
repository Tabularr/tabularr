<?php

declare(strict_types=1);

namespace PresetSite\Community;

use PresetSite\Accounts\Session;
use PresetSite\Accounts\SignIn;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Query;
use PresetSite\Catalog\Sort;
use PresetSite\Collections\Collections;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Scores;
use PresetSite\View\GalleryView;
use PresetSite\View\PersonView;
use PresetSite\View\StandingView;

/**
 * The presets people made, and what people do with any, as the list and a preset's page show them.
 * Without a database the list holds Tabularr's own alone.
 */
final readonly class Standings
{
    /** How many collections the list shows above it. */
    private const int COLLECTIONS = 3;

    public function __construct(
        private Catalog $catalog,
        private PublicPresets $community,
        private Scores $scores,
        private Ratings $ratings,
        private Downloads $downloads,
        private SignIn $signIn,
        private Switches $switches,
        private SiteLog $log,
        private ?Collections $collections = null,
    ) {}

    /** The list a visitor asked for, who is shown the presets people made. */
    public function gallery(Query $query, int $now): GalleryView
    {
        try {
            return new GalleryView(
                $this->catalog,
                $query,
                $this->community->entries($query),
                $this->community->count(),
                $this->community->cards(...),
                $query->sort === Sort::Rated ? $this->scores->mean() : 0.0,
                true,
                $this->community->release(),
                $now,
                $this->isPlain($query) ? $this->collections?->approved(self::COLLECTIONS) ?? [] : [],
            );
        } catch (DatabaseFailure $failure) {
            $this->log->write('The presets people made are not listed. ' . $failure->getMessage());

            // Without its database the website shows Tabularr's own alone, and no list that is empty for no reason.
            return new GalleryView($this->catalog, $query->withList(false), now: $now);
        }
    }

    /** Whether a list is people's as a visitor lands on it, which shows the newest collections above it. */
    private function isPlain(Query $query): bool
    {
        return $query->isPeople && $query->words === [] && $query->kind === null && $query->category === '' && $query->rating === '' && $query->updated === '' && !$query->works && $query->page === 1;
    }

    /**
     * The page of the author who holds a login, asked for in any case, with the login as GitHub writes it, or null
     * when nobody holds it or nothing of theirs is public.
     *
     * @throws DatabaseFailure
     */
    public function person(string $login, Sort $sort, int $now): ?PersonView
    {
        $holder  = $this->community->holder($login);
        $entries = $holder === null ? [] : $this->community->ofAuthor($holder);

        return $holder === null || $entries === [] ? null : new PersonView($holder, $entries, $this->community->cards(...), $sort, $sort === Sort::Rated ? $this->scores->mean() : 0.0, $now);
    }

    /** What people do with one a person made, or null for Tabularr's own, which have none, and when the database does not say. */
    public function of(Preset $preset, ?Session $session): ?StandingView
    {
        if ($preset->published === null) {
            return null;
        }
        try {
            return new StandingView(
                $preset->id,
                $this->scores->of($preset->id),
                $session,
                $session === null ? 0 : $this->ratings->stars($session->person->id, $preset->id),
                $session === null ? null : $this->ratings->refusal($session->person, $preset->id),
                $this->signIn->isOffered(),
                $this->switches->readOnly,
            );
        } catch (DatabaseFailure $failure) {
            $this->log->write('What people do with a preset is not shown. ' . $failure->getMessage());

            return null;
        }
    }

    public function downloaded(Preset $preset, WebRequest $request, ?Session $session): void
    {
        $this->downloads->count($preset->id, $request, $session);
    }
}
