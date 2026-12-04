<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\CommunityPages;
use PresetSite\Ratings\RateRefusal;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Score;

/**
 * What a preset's page shows of what people do with it: its downloads, its rating, the visitor's own
 * rating, and the way to report it.
 */
final readonly class StandingView
{
    /**
     * @param string           $id          The preset's id.
     * @param int              $stars       The stars the visitor gave it, or 0.
     * @param RateRefusal|null $refusal     Why the visitor cannot rate it, or null.
     * @param bool             $isSignInOffered Whether a visitor who is not signed in can be.
     */
    public function __construct(
        private string $id,
        public Score $score,
        private ?Session $session,
        public int $stars,
        private ?RateRefusal $refusal,
        private bool $isSignInOffered,
        private bool $isReadOnly,
    ) {}

    /** Its rating, such as "4.6 of 5, from 12 ratings", or what stands in its place. */
    public function ratingText(): string
    {
        return match (true) {
            $this->score->isShown()      => $this->score->average() . ' of 5, from ' . number_format($this->score->ratings) . ' ratings',
            $this->score->ratings === 0  => 'No ratings yet',
            default                      => 'Fewer than ' . Score::LEAST . ' ratings, so none shows',
        };
    }

    /** Whether the visitor may say they use it in Tabularr, which is what keeps them from rating it. */
    public function canSayUsed(): bool
    {
        return $this->session !== null && $this->refusal === RateRefusal::NotDownloaded && !$this->isReadOnly;
    }

    public function usedUrl(): string
    {
        return CommunityPages::USED . $this->id;
    }

    public function canRate(): bool
    {
        return $this->session !== null && $this->refusal === null && !$this->isReadOnly;
    }

    /** Whether the visitor can take their rating back, which they can whatever keeps them from another. */
    public function canTakeBack(): bool
    {
        return $this->session !== null && $this->stars > 0 && !$this->isReadOnly;
    }

    /** Why the visitor cannot rate it, or empty. */
    public function whyNot(): string
    {
        return $this->isReadOnly ? 'The website is read only at the moment.' : $this->refusal?->sentence() ?? '';
    }

    public function offersSignIn(): bool
    {
        return $this->session === null && $this->isSignInOffered;
    }

    public function formToken(): string
    {
        return $this->session === null ? '' : $this->session->formToken();
    }

    public function isSignedIn(): bool
    {
        return $this->session !== null;
    }

    /**
     * @return list<int>
     */
    public function choices(): array
    {
        return range(1, Ratings::MOST_STARS);
    }

    public function rateUrl(): string
    {
        return CommunityPages::RATE . $this->id;
    }

    public function copiedUrl(): string
    {
        return CommunityPages::COPIED . $this->id;
    }

    public function reportUrl(): string
    {
        return CommunityPages::REPORT . $this->id;
    }

    public function signInUrl(): string
    {
        return '/sign-in?to=' . rawurlencode('/p/' . $this->id);
    }
}
