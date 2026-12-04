<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

/**
 * The matcher's answer for one query: its candidates, highest score first, and how the
 * provider was asked.
 *
 * `$answered` is false when the provider gave no answer to the search, so an empty list there
 * means nothing was asked rather than nothing found. `$withoutYear` says the search that found
 * the candidates left the year out, and `$form` how it wrote the name, {@see MatchQueryForm}.
 */
final readonly class MatchVerdict
{
    /** @param list<MatchCandidate> $candidates */
    public function __construct(
        public MatchQuery $query,
        public array $candidates,
        public bool $answered,
        public bool $withoutYear,
        public MatchQueryForm $form = MatchQueryForm::AsWritten,
    ) {}

    public function top(): ?MatchCandidate
    {
        return $this->candidates[0] ?? null;
    }

    /** The top score's lead over the second candidate's, or the top score when it stands alone. */
    public function margin(): float
    {
        $top = $this->candidates[0] ?? null;
        if ($top === null) {
            return 0.0;
        }
        $second = $this->candidates[1] ?? null;

        return $top->score - ($second === null ? 0.0 : $second->score);
    }

    /**
     * Whether the top candidate is accepted without a person, by {@see passes()}.
     */
    public function accepts(float $acceptScore, float $margin, float $titleFloor): bool
    {
        $top = $this->top();

        return $top !== null && self::passes($top->score, $this->margin(), $top->signal(MatchSignal::Title) ?? 0.0, $this->form, $acceptScore, $margin, $titleFloor);
    }

    /**
     * Whether a top candidate is accepted without a person: its score and its lead over the
     * second reach the thresholds given, its title signal passes the title floor by
     * {@see TitleSimilarity::reaches()}, and the form of the name that found it allows that
     * title signal by {@see MatchQueryForm::acceptsTitle()}. Matcher Calibration grades a stored
     * result by this rule too, so its figures follow a live match.
     */
    public static function passes(float $topScore, float $margin, float $titleSignal, MatchQueryForm $form, float $acceptScore, float $marginFloor, float $titleFloor): bool
    {
        return $topScore >= $acceptScore && $margin >= $marginFloor
            && TitleSimilarity::reaches($titleSignal, $titleFloor) && $form->acceptsTitle($titleSignal);
    }
}
