<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MatchVerdict;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Matching\PortMatchLookup;
use App\MetadataProvider\Matching\TitleSimilarity;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchAttempt;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderMatchOutcome;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;

/**
 * The last step of a title's anchor: the matcher searches the provider by the folder's name and
 * year when no source names an id. See docs/METADATA_PROVIDERS.md "Matching by name".
 *
 * A title is searched only when its sources are ready ({@see MetadataProviderMatchReadiness}),
 * no person marked it as not on the provider under its current folder name, and what it would
 * be searched and scored by changed since its last attempt. A verdict past every threshold is
 * a `search` anchor; any other with candidates waits in Metadata Matches with its top three.
 * A title that waits on a source or gets no verdict is not answered, so the pass owes it.
 *
 * A title whose earlier search match stands on a record the provider answered it no longer
 * holds, as after the provider merged or deleted it, is searched again although its inputs hold,
 * and a candidate under such an id is left out, so the title moves to the record the provider
 * holds now or loses the match.
 *
 * A movie its media manager names by TMDB or IMDb id is decided by each candidate's own links
 * on a provider that does not stand on those ids, by {@see self::pickByLinks()}. With no pick
 * the title has no match, never a Review row, and an earlier `search` match is dropped. The
 * manager's ids, name and year are part of the attempt's hash, since the pick reads them.
 */
class MetadataProviderMatchStep
{
    /** How many candidates a title waiting in Metadata Matches keeps. */
    public const int REVIEW_CANDIDATES = 3;

    public function __construct(
        private readonly MetadataProviderMatcher $matcher,
        private readonly MetadataProviderMatchReadiness $readiness,
        private readonly MatchEvidenceRepository $evidence,
        private readonly MetadataProviderMatchRepository $matches,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The `search` anchor of each title the matcher accepted, and the titles it answered for.
     *
     * @param array<int, MetadataProviderTitleSources> $unanchored Titles no source names an id for.
     * @param array<int, array{sources: MetadataProviderTitleSources, anchor: MetadataProviderAnchor}> $searched
     *        Titles anchored by an earlier search, matched again only when their inputs changed.
     */
    public function match(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $unanchored, array $searched): MetadataProviderMatchOutcome
    {
        $ready = array_flip($this->readiness->ready($context, $unanchored));
        $context->stats->waiting += count($unanchored) - count($ready);
        $candidates = array_intersect_key($unanchored, $ready);
        foreach ($searched as $titleId => $held) {
            $candidates[$titleId] = $held['sources'];
        }
        if ($candidates === []) {
            return new MetadataProviderMatchOutcome();
        }

        $declined = $this->choices->notOnProvider($context->connection->type, array_keys($candidates))->log($this->resultHandler, __METHOD__);
        $evidence = $this->evidence->evidence(array_map(static fn(MetadataProviderTitleSources $sources) => $sources->kind, $candidates))->log($this->resultHandler, __METHOD__);
        $attempts = $this->matches->attemptsFor($context->connectionId, array_keys($candidates))->log($this->resultHandler, __METHOD__);
        if ($declined->isFailure() || $evidence->isFailure() || $attempts->isFailure()) {
            return new MetadataProviderMatchOutcome();
        }

        $anchors = [];
        $answered = [];
        $queries = [];
        $hashes = [];
        $recorded = [];
        $dropped = [];
        $witnessed = [];
        $gone = [];
        $own = $titles->idScheme();
        foreach ($candidates as $titleId => $sources) {
            if (self::declined($declined->getValue(), $sources)) {
                $context->stats->notOnProvider++;
                $answered[$titleId] = true;
                continue;
            }
            $query = MatchQuery::fromFolder($sources->kind, $sources->titlePath, $evidence->getValue()[$titleId] ?? new MatchEvidence());
            $hash = $query->inputsHash();
            $witnesses = self::witnesses($sources, $own);
            if ($witnesses !== []) {
                ksort($witnesses);
                $hash = hash('xxh128', $hash . (Json::encodeStored([$witnesses, TitleSimilarity::key($sources->managerTitle), $sources->managerYear]) ?? ''));
                $witnessed[$titleId] = $witnesses;
            }
            $attempt = $attempts->getValue()[$titleId] ?? null;
            $earlier = $searched[$titleId]['anchor'] ?? null;
            $earlierGone = $earlier !== null && self::isGone($context, $sources->kind, $own, $earlier->providerId);
            if ($earlierGone || ($attempt !== null && $attempt->state === MetadataProviderMatchState::Accepted && self::isGone($context, $sources->kind, $own, $attempt->providerId))) {
                // The record the earlier match stands on is gone, so the title is searched again.
                $queries[$titleId] = $query;
                $hashes[$titleId] = $hash;
                if ($earlierGone) {
                    $gone[$titleId] = true;
                }
                continue;
            }
            if ($attempt === null && $earlier !== null && !isset($witnessed[$titleId])) {
                // The runtime record was lost, and the stored search match stands for it. A movie
                // the candidates' links decide is searched again, so only the link rule keeps it.
                $recorded[] = new MetadataProviderMatchAttempt($titleId, $hash, MetadataProviderMatchState::Accepted, $earlier->providerId, $earlier->score);
                continue;
            }
            if ($attempt !== null && $attempt->inputsHash === $hash) {
                $answered[$titleId] = true;
                if ($attempt->state === MetadataProviderMatchState::Accepted && $earlier === null && $attempt->providerId !== '') {
                    $anchors[$titleId] = self::anchor($attempt->providerId, $attempt->score);
                }
                continue;
            }
            $queries[$titleId] = $query;
            $hashes[$titleId] = $hash;
        }

        if ($queries !== []) {
            $lookup = new PortMatchLookup($titles, $context->connection, $context->locale, $context->pass, $this->resultHandler);
            $verdicts = $this->matcher->matchMany($queries, $lookup);
            $context->stats->requests += $lookup->requests();
            foreach ($verdicts as $titleId => $verdict) {
                if (!$verdict->answered) {
                    continue;
                }
                $context->stats->searched++;
                $answered[$titleId] = true;
                $verdict = self::withoutGone($context, $own, $verdict);
                if (isset($gone[$titleId])) {
                    // Dropped unless this search accepts another record, which takes the title's anchor.
                    $dropped[$titleId] = true;
                }
                if (isset($witnessed[$titleId])) {
                    $linked = self::pickByLinks($verdict->candidates, $witnessed[$titleId], $candidates[$titleId]);
                    if ($linked !== null) {
                        $context->stats->accepted++;
                        $recorded[] = new MetadataProviderMatchAttempt($titleId, $hashes[$titleId], MetadataProviderMatchState::Accepted, $linked->providerId, $linked->score);
                        $anchors[$titleId] = self::anchor($linked->providerId, $linked->score);
                    } else {
                        $context->stats->notFound++;
                        $recorded[] = new MetadataProviderMatchAttempt($titleId, $hashes[$titleId], MetadataProviderMatchState::NotFound);
                        if (isset($searched[$titleId])) {
                            $dropped[$titleId] = true;
                        }
                    }
                    continue;
                }
                $top = $verdict->top();
                if ($top !== null && $verdict->accepts(
                    SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE,
                    SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN,
                    SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR,
                )) {
                    $context->stats->accepted++;
                    $recorded[] = new MetadataProviderMatchAttempt($titleId, $hashes[$titleId], MetadataProviderMatchState::Accepted, $top->providerId, $top->score);
                    $anchors[$titleId] = self::anchor($top->providerId, $top->score);
                    continue;
                }
                if ($top === null) {
                    $context->stats->notFound++;
                    $recorded[] = new MetadataProviderMatchAttempt($titleId, $hashes[$titleId], MetadataProviderMatchState::NotFound);
                    continue;
                }
                $context->stats->review++;
                $recorded[] = new MetadataProviderMatchAttempt(
                    $titleId,
                    $hashes[$titleId],
                    MetadataProviderMatchState::Review,
                    '',
                    $top->score,
                    array_slice($verdict->candidates, 0, self::REVIEW_CANDIDATES),
                );
            }
        }

        if ($recorded !== []) {
            $this->matches->record($context->connectionId, $recorded)->log($this->resultHandler, __METHOD__);
        }

        return new MetadataProviderMatchOutcome($anchors, $answered, array_diff_key($dropped, $anchors));
    }

    /**
     * Whether a person marked the title as not on the provider under its current folder name,
     * which holds against every id a source names until the person decides again or the folder
     * is renamed.
     *
     * @param array<int, string> $declinedFolders The folder name each title was marked under, keyed by title id.
     */
    public static function declined(array $declinedFolders, MetadataProviderTitleSources $sources): bool
    {
        return MetadataProviderDeclines::holds($declinedFolders[$sources->mediaTitleId] ?? null, $sources->titlePath);
    }

    /**
     * Whether the connection answered that it holds nothing under one of its own ids, which the
     * pass's conversions record with an empty answer.
     */
    private static function isGone(MetadataProviderSyncContext $context, MediaKind $kind, ExternalIdScheme $own, string $providerId): bool
    {
        return $providerId !== '' && ($context->conversions[MetadataProviderAnchors::conversionKey($kind, $own, $providerId)] ?? null) === '';
    }

    /** The verdict without the candidates whose record the connection answered it no longer holds. */
    private static function withoutGone(MetadataProviderSyncContext $context, ExternalIdScheme $own, MatchVerdict $verdict): MatchVerdict
    {
        $held = array_values(array_filter(
            $verdict->candidates,
            static fn(MatchCandidate $candidate): bool => !self::isGone($context, $verdict->query->kind, $own, $candidate->providerId),
        ));

        return count($held) === count($verdict->candidates)
            ? $verdict
            : new MatchVerdict($verdict->query, $held, $verdict->answered, $verdict->withoutYear, $verdict->form);
    }

    /**
     * The given titles whose every covering media manager and media server has answered, which
     * a scan's provider lane asks before it fetches a title only a source anchors.
     *
     * @param array<int, MetadataProviderTitleSources> $titles Keyed by title id.
     * @return list<int>
     */
    public function sourcesAnswered(MetadataProviderSyncContext $context, array $titles): array
    {
        return $this->readiness->ready($context, $titles);
    }

    /**
     * Forgets the attempts and candidates of titles a source anchors, so a title a source
     * identified since it went to review leaves Metadata Matches.
     *
     * @param list<int> $titleIds
     */
    public function forgetAnchored(MetadataProviderSyncContext $context, array $titleIds): void
    {
        if ($titleIds !== []) {
            $this->matches->forget($context->connectionId, $titleIds)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Records that these titles' search matches were refused after their fetch, so each reads
     * not found and is not accepted again while its inputs hold.
     *
     * @param list<int> $titleIds
     */
    public function markNotFound(MetadataProviderSyncContext $context, array $titleIds): void
    {
        if ($titleIds !== []) {
            $context->stats->notFound += count($titleIds);
            $this->matches->markNotFound($context->connectionId, $titleIds)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The media manager's ids a movie's candidates are decided by, empty when the provider
     * stands on the manager's own id or the title is not a movie.
     *
     * @return array<string, string>
     */
    private static function witnesses(MetadataProviderTitleSources $sources, ExternalIdScheme $own): array
    {
        return $sources->kind === MediaKind::Movie && MetadataProviderWitnesses::checks($sources->kind, $own)
            ? MetadataProviderWitnesses::of($sources, $own)
            : [];
    }

    /**
     * The candidate a movie the manager names by id is matched to: the highest scored whose links
     * agree with one of the manager's ids, else the highest scored whose details were read, whose
     * links name no other id in a scheme the manager holds, and whose name and year are the
     * manager's. A candidate whose links disagree is never picked.
     *
     * @param list<MatchCandidate> $candidates
     * @param array<string, string> $witnesses
     */
    public static function pickByLinks(array $candidates, array $witnesses, MetadataProviderTitleSources $sources): ?MatchCandidate
    {
        foreach ($candidates as $candidate) {
            if (MetadataProviderWitnesses::verdict($candidate->externalIds, $witnesses) === MetadataProviderIdVerdict::Confirmed) {
                return $candidate;
            }
        }
        $name = TitleSimilarity::key($sources->managerTitle);
        if ($name === '' || $sources->managerYear === null) {
            return null;
        }
        foreach ($candidates as $candidate) {
            if ($candidate->detailed
                && MetadataProviderWitnesses::verdict($candidate->externalIds, $witnesses) === MetadataProviderIdVerdict::Silent
                && $candidate->year === $sources->managerYear
                && (TitleSimilarity::key($candidate->title) === $name || TitleSimilarity::key($candidate->originalTitle) === $name)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function anchor(string $providerId, ?float $score): MetadataProviderAnchor
    {
        return new MetadataProviderAnchor($providerId, MetadataProviderMatchKind::Search, null, null, false, $score);
    }
}
