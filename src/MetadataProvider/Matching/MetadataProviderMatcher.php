<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\SettingsRegistry;
use App\MetadataProvider\Models\MetadataProviderCandidate;

/**
 * Finds a title on a metadata provider by name and year, and scores each candidate on the
 * signals of {@see MatchSignal}.
 *
 * A batch of queries is worked in steps, each one request per query sent together:
 *
 * 1. Search by name and year, then by name alone for a query whose year found nothing.
 * 2. For a query still without a candidate, search each retried {@see MatchQueryForm} of its
 *    name the lookup names the same way, until one finds something.
 * 3. Read the details of each query's best candidates on the signals a search result carries.
 * 4. Score every candidate again with its details, highest score first.
 * 5. While a candidate whose details were not read leads a query's list, read them and score
 *    again, because it may lead only for having no runtime or seasons held against it.
 *
 * A search the provider gave no answer to ends that query's steps, so its verdict says it was
 * not answered rather than that nothing was found. So does a detail read that got no answer,
 * because a candidate scored without its details loses the signals they carry. Deciding whether a verdict is accepted or
 * goes to a person is the caller's, through {@see MatchVerdict::accepts()}, so a calibration can
 * hold one verdict to many thresholds.
 */
final class MetadataProviderMatcher
{
    /**
     * The version of what the matcher searches and scores by, part of every query's inputs hash.
     * Raise it with any change to the signals, the weights or the retried forms, so the next pass
     * that searches tries again every title an earlier version left in review or not found.
     */
    public const int VERSION = 3;

    /**
     * The version for a series, which counts its own changes, so films are not searched again for
     * one that is about series alone. Version 4 compares a series' files with the usual length of
     * the candidate's episodes, where version 3 took the length of its last episode.
     */
    public const int SERIES_VERSION = 4;

    /**
     * The verdict of each query, keyed as the queries are.
     *
     * @param array<int, MatchQuery> $queries
     * @return array<int, MatchVerdict>
     */
    public function matchMany(array $queries, MatchLookup $lookup): array
    {
        $searched = $this->searchAll($queries, $lookup);
        $scoring = [];
        /** @var array<string, ?MatchDetail> $details The details read so far, keyed by {@see detailKey()}. */
        $details = [];
        $wanted = [];
        foreach ($searched as $key => $search) {
            $query = $queries[$key];
            $scoring[$key] = $search['form']->scoresAsSearched() ? $query->withName($search['name']) : $query;
            $wanted[$key] = self::detailPicks($scoring[$key], $search['list']);
        }

        // Each round reads the details the queries still want, then asks for those of every
        // candidate that leads its list unread, until each list is led by one that was read.
        $ranked = [];
        while ($wanted !== []) {
            $requests = [];
            foreach ($wanted as $picks) {
                foreach ($picks as $candidate) {
                    $requests[self::detailKey($candidate)] ??= ['kind' => $candidate->kind, 'id' => $candidate->providerId];
                }
            }
            $ids = array_keys($requests);
            $answers = $requests === [] ? [] : $lookup->details(array_values($requests));
            foreach ($ids as $index => $id) {
                if (array_key_exists($index, $answers)) {
                    $details[$id] = $answers[$index];
                }
            }

            $next = [];
            foreach ($wanted as $key => $picks) {
                if (array_any($picks, static fn(MetadataProviderCandidate $pick): bool => !array_key_exists(self::detailKey($pick), $details))) {
                    // A read that got no answer ends the query's steps, as a search that got none does.
                    unset($searched[$key], $ranked[$key]);
                    continue;
                }
                $list = $searched[$key]['list'];
                $candidates = [];
                foreach ($list as $rank => $candidate) {
                    $candidates[] = self::scored($scoring[$key], $candidate, $rank, $details[self::detailKey($candidate)] ?? null);
                }
                $ranked[$key] = self::ordered($candidates);
                $top = $ranked[$key][0] ?? null;
                if ($top !== null && !array_key_exists(self::detailKey($list[$top->rank]), $details)) {
                    $next[$key] = [$list[$top->rank]];
                }
            }
            $wanted = $next;
        }

        $verdicts = [];
        foreach ($queries as $key => $query) {
            $search = $searched[$key] ?? null;
            $verdicts[$key] = $search === null
                ? new MatchVerdict($query, [], false, false)
                : new MatchVerdict($query, $ranked[$key] ?? [], true, $search['withoutYear'], $search['form']);
        }

        return $verdicts;
    }

    /** What tells one candidate's details from another's in a batch. */
    private static function detailKey(MetadataProviderCandidate $candidate): string
    {
        return $candidate->kind->value . ':' . $candidate->providerId;
    }

    /**
     * Each query's last answered search: its candidates, the name and form it searched and
     * whether it left the year out. A query whose search got no answer is left out.
     *
     * @param array<int, MatchQuery> $queries
     * @return array<int, array{list: list<MetadataProviderCandidate>, name: string, form: MatchQueryForm, withoutYear: bool}>
     */
    private function searchAll(array $queries, MatchLookup $lookup): array
    {
        $steps = [];
        foreach ([MatchQueryForm::AsWritten, ...$lookup->retries()] as $form) {
            $steps[] = [$form, true];
            $steps[] = [$form, false];
        }

        $searched = [];
        $open = $queries;
        foreach ($steps as [$form, $withYear]) {
            $requests = [];
            foreach ($open as $key => $query) {
                $name = $form->apply($query->name);
                if ($name !== null && ($withYear || $query->year !== null)) {
                    $requests[$key] = ['kind' => $query->kind, 'name' => $name, 'year' => $withYear ? $query->year : null];
                }
            }
            if ($requests === []) {
                continue;
            }
            $found = $lookup->search($requests);
            foreach ($requests as $key => $request) {
                $list = $found[$key] ?? null;
                if ($list === null) {
                    unset($searched[$key], $open[$key]);
                    continue;
                }
                $searched[$key] = ['list' => $list, 'name' => $request['name'], 'form' => $form, 'withoutYear' => !$withYear];
                if ($list !== []) {
                    unset($open[$key]);
                }
            }
        }

        return $searched;
    }

    /**
     * Candidates ordered by score, the provider's order breaking a tie.
     *
     * @param list<MatchCandidate> $candidates
     * @return list<MatchCandidate>
     */
    public static function ordered(array $candidates): array
    {
        usort($candidates, static fn(MatchCandidate $a, MatchCandidate $b): int => [$b->score, $a->rank] <=> [$a->score, $b->rank]);

        return $candidates;
    }

    /**
     * The candidates whose details are read: the best on what a search result carries.
     *
     * @param list<MetadataProviderCandidate> $list
     * @return list<MetadataProviderCandidate>
     */
    private static function detailPicks(MatchQuery $query, array $list): array
    {
        $scored = [];
        foreach ($list as $rank => $candidate) {
            $scored[] = self::scored($query, $candidate, $rank, null);
        }
        $picks = array_slice(self::ordered($scored), 0, SettingsRegistry::METADATA_PROVIDER_MATCH_DETAIL_READS);

        return array_map(static fn(MatchCandidate $pick): MetadataProviderCandidate => $list[$pick->rank], $picks);
    }

    private static function scored(MatchQuery $query, MetadataProviderCandidate $candidate, int $rank, ?MatchDetail $detail): MatchCandidate
    {
        $signals = MatchScorer::signals($query, $candidate, $rank, $detail);

        return new MatchCandidate(
            $candidate->providerId,
            $candidate->title,
            $detail->year ?? $candidate->year,
            $detail->originalLanguageCode ?? $candidate->originalLanguageCode,
            $rank,
            $signals,
            MatchScorer::score($signals),
            $detail !== null,
            $candidate->originalTitle,
            $candidate->posterPath,
            $candidate->overview,
            $detail->externalIds ?? [],
            MatchCandidateFacts::of($query, $candidate->title, $candidate->originalTitle, $candidate->slug, $detail),
        );
    }
}
