<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * Checks each record a pass fetched against the title it was fetched for, and tries the title's
 * other anchors when the record does not hold. See docs/METADATA_PROVIDERS.md "Which ID wins".
 *
 * | The fetch | What follows |
 * |---|---|
 * | The provider holds nothing under a source's id | The id is recorded as gone and the next anchor is tried |
 * | A converted record does not link the id it was converted from | The conversion is recorded as a miss and the next anchor is tried |
 * | {@see MetadataProviderWitnesses::refuses()} refuses the record as another work | The refusal is recorded for the title and the next anchor is tried |
 * | The record's links confirm the media manager's ids | The record wins, with no conflict flag |
 * | The record's links contradict them, or say nothing | The next anchors are tried, and the first record they confirm wins |
 *
 * When no record confirms the title, the first usable record stays, which is the media
 * manager's id before a media server's, and it carries the conflict flag when its links
 * contradict the manager or the sources disagree. A person's match is never checked, and a
 * search match whose links contradict the manager is refused. Of titles the manager tells apart
 * that hold one record, each one a stronger anchor outranks is refused
 * ({@see MetadataProviderAnchor::rank()}), and when two of them each confirm the record by a
 * link, every holder is refused ({@see refusedHolders()}).
 *
 * @phpstan-type Held array{sources: MetadataProviderTitleSources, anchor: MetadataProviderAnchor, externalId: ?string, answer: Result<MetadataProviderTitle>}
 * @phpstan-type Fallback array{held: Held, verdict: ?MetadataProviderIdVerdict}
 * @phpstan-type Assessed array{verdict: ?MetadataProviderIdVerdict, usable: bool, retry: bool, refused: bool}
 * @phpstan-type Holder array{titleId: int, rank: int, managerKey: string, managerIds: array<string, string>, confirmed: bool, row: ?MetadataProviderTitleRow}
 */
class MetadataProviderAnchorCheck
{
    /** The most other anchors fetched for one title in one pass. */
    private const int MAX_ALTERNATIVES = 3;

    public function __construct(
        private readonly MetadataProviderAnchors $anchors,
        private readonly MetadataProviderTitleRepository $rows,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Each title's answer after the check, keyed as given. A refused search match is answered
     * with a failure and named in the context's `refusedSearches`, and another title's stored
     * row that a stronger anchor outranks is named in its `displaced`.
     *
     * @param array<int, Held> $results
     * @param array<int, true> $wanting The titles whose fetch asks for credits.
     * @return array<int, Held>
     */
    public function settle(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $results, array $wanting): array
    {
        $fetched = [];
        foreach ($results as $held) {
            $fetched[self::fetchKey($context, $held['sources'], $held['anchor'])] = $held['answer'];
        }
        foreach ($results as $titleId => $held) {
            $assessed = $this->assess($context, $titles, $held);
            if ($assessed['refused']) {
                $context->stats->refused++;
            }
            if ($assessed['refused'] && $held['anchor']->matchKind === MetadataProviderMatchKind::Search) {
                $context->refusedSearches[$titleId] = true;
                $results[$titleId] = self::refusal($held);
                continue;
            }
            if (!$assessed['retry']) {
                if ($assessed['verdict'] === MetadataProviderIdVerdict::Confirmed) {
                    $results[$titleId]['anchor'] = $held['anchor']->withConflict(false);
                }
                continue;
            }
            $fallback = $assessed['usable'] ? ['held' => $held, 'verdict' => $assessed['verdict']] : null;
            $answered = $context->pass->answeredRequests();
            $results[$titleId] = $context->pass->isOver()
                ? self::fallenBack($held, $fallback, $assessed['refused'])
                : $this->tryAlternatives($context, $titles, $held, $fallback, $assessed['refused'], isset($wanting[$titleId]), $fetched);
            // The conversions and fetches the alternatives sent.
            $context->stats->requests += $context->pass->answeredRequests() - $answered;
        }

        return $this->shared($context, $titles->idScheme(), $results);
    }

    /** What tells one fetched record from another, the locale it was asked in included. */
    private static function fetchKey(MetadataProviderSyncContext $context, MetadataProviderTitleSources $sources, MetadataProviderAnchor $anchor): string
    {
        return $sources->kind->value . ':' . $anchor->providerId . ':' . $context->localeFor($sources->mediaTitleId)->key();
    }

    /**
     * The first alternative whose record confirms the title, else the first usable record.
     *
     * @param Held $held
     * @param Fallback|null $fallback
     * @param array<string, Result<MetadataProviderTitle>> $fetched
     * @return Held
     */
    private function tryAlternatives(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $held, ?array $fallback, bool $refused, bool $credits, array &$fetched): array
    {
        $tries = 0;
        // A record that does not link the folder's token may still be the one the NFO file names.
        $tried = $fallback === null && $held['anchor']->source === MetadataProviderAnchor::FOLDER_SOURCE ? [] : [$held['anchor']->providerId];
        foreach ($this->anchors->alternatives($titles, $context, $held['sources'], $tried) as $alternative) {
            if ($tries++ >= self::MAX_ALTERNATIVES || $context->pass->isOver()) {
                break;
            }
            $key = self::fetchKey($context, $held['sources'], $alternative['anchor']);
            if (!isset($fetched[$key])) {
                $answer = $titles->titles($context->connection, [[
                    'kind'    => $held['sources']->kind,
                    'id'      => $alternative['anchor']->providerId,
                    'locale'  => $context->localeFor($held['sources']->mediaTitleId),
                    'credits' => $credits,
                ]], $context->pass)[0] ?? null;
                if ($answer === null || ($answer->getFailureReason() instanceof MetadataProviderFailure && $answer->getFailureReason()->saysNothingOfTheTitle())) {
                    break;
                }
                $fetched[$key] = MetadataProviderFailure::quietForOneTitle($answer)->log($this->resultHandler, __METHOD__);
            }
            $candidate = ['sources' => $held['sources'], 'anchor' => $alternative['anchor'], 'externalId' => $alternative['externalId'], 'answer' => $fetched[$key]];
            $assessed = $this->assess($context, $titles, $candidate);
            if ($assessed['refused']) {
                $context->stats->refused++;
            }
            if ($assessed['verdict'] === MetadataProviderIdVerdict::Confirmed && $assessed['usable']) {
                $candidate['anchor'] = $candidate['anchor']->withConflict(false);

                return $candidate;
            }
            if ($assessed['usable'] && $fallback === null) {
                $fallback = ['held' => $candidate, 'verdict' => $assessed['verdict']];
            }
        }

        return self::fallenBack($held, $fallback, $refused);
    }

    /**
     * The record a title keeps when none confirms it, flagged when its links contradict the
     * manager or the sources disagree. With no usable record the given answer stands, and a
     * record that does not link the id it was converted from, or that was refused, becomes a
     * failure.
     *
     * @param Held $held
     * @param Fallback|null $fallback
     * @return Held
     */
    private static function fallenBack(array $held, ?array $fallback, bool $refused): array
    {
        if ($fallback === null) {
            if ($refused) {
                return self::refusal($held);
            }
            if ($held['answer']->isSuccess()) {
                $held['answer'] = Result::invalidArgumentFailure(
                    sprintf('The record %s does not link the %s ID %s it was converted from.', $held['anchor']->providerId, $held['anchor']->scheme->value ?? '', (string) $held['externalId']),
                    LogLevel::Debug,
                    MetadataProviderFailure::NotFound,
                )->withCategory(LogCategory::forClass(self::class));
            }

            return $held;
        }
        // A folder's token that leads nowhere disagrees no longer with the NFO file that stands in its place.
        $passedBy = $held['anchor']->source === MetadataProviderAnchor::FOLDER_SOURCE && $fallback['held']['anchor']->source === MetadataProviderAnchor::NFO_SOURCE;
        $flag = ($held['anchor']->idConflict && !$passedBy) || $fallback['held']['anchor']->idConflict || $fallback['verdict'] === MetadataProviderIdVerdict::Contradicted;
        $fallback['held']['anchor'] = $fallback['held']['anchor']->withConflict($flag);

        return $fallback['held'];
    }

    /**
     * The held answer turned into a not found failure that says the record names another work.
     *
     * @param Held $held
     * @return Held
     */
    private static function refusal(array $held): array
    {
        $held['answer'] = Result::invalidArgumentFailure(
            sprintf('The record %s names another title than the media manager does.', $held['anchor']->providerId),
            LogLevel::Debug,
            MetadataProviderFailure::NotFound,
        )->withCategory(LogCategory::forClass(self::class));

        return $held;
    }

    /**
     * What a fetched record says of the title: its verdict, whether the record may stand for the
     * title, whether the title's other anchors are tried, and whether the record was refused as
     * another work. A person's match stands unchecked, and is noted as gone when the provider
     * answers that it holds nothing under its id. A search match is refused when its
     * links contradict the manager. An id the provider holds nothing under, a search match's included, a converted record
     * that does not link the id it was converted from, and a refused record are recorded so the
     * next pass passes them by.
     *
     * @param Held $held
     * @return Assessed
     */
    private function assess(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $held): array
    {
        $anchor = $held['anchor'];
        $sources = $held['sources'];
        $kind = $sources->kind;
        $own = $titles->idScheme();
        $answer = $held['answer'];
        if ($anchor->matchKind === MetadataProviderMatchKind::Search) {
            $verdict = $answer->isSuccess() ? MetadataProviderWitnesses::verdict($answer->getValue()->externalIds, MetadataProviderWitnesses::of($sources, $own)) : null;
            $refused = $verdict === MetadataProviderIdVerdict::Contradicted;
            if ($answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                // The record is gone, so the match step passes the id by when it searches the title again.
                $context->conversions[MetadataProviderAnchors::conversionKey($kind, $own, $anchor->providerId)] = '';
            }

            return ['verdict' => $verdict, 'usable' => !$refused, 'retry' => false, 'refused' => $refused];
        }
        if ($anchor->matchKind === MetadataProviderMatchKind::User || $anchor->scheme === null) {
            if ($anchor->matchKind === MetadataProviderMatchKind::User && $answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                // The person's match stands, and the record is noted as gone so the page can say so.
                $context->conversions[MetadataProviderAnchors::conversionKey($kind, $own, $anchor->providerId)] = '';
            }

            return ['verdict' => null, 'usable' => true, 'retry' => false, 'refused' => false];
        }
        $converted = $anchor->scheme !== $own;
        $externalId = (string) $held['externalId'];
        if ($answer->isFailure()) {
            $gone = $answer->getFailureReason() === MetadataProviderFailure::NotFound;
            if ($gone) {
                $context->conversions[MetadataProviderAnchors::conversionKey($kind, $converted ? $anchor->scheme : $own, $converted ? $externalId : $anchor->providerId)] = '';
            }

            return ['verdict' => null, 'usable' => false, 'retry' => $gone, 'refused' => false];
        }
        $record = $answer->getValue();
        if ($converted && strcasecmp($record->externalIds[$anchor->scheme->value] ?? '', $externalId) !== 0) {
            $context->conversions[MetadataProviderAnchors::conversionKey($kind, $anchor->scheme, $externalId)] = '';

            return ['verdict' => null, 'usable' => false, 'retry' => true, 'refused' => false];
        }
        if (!MetadataProviderWitnesses::checksAnchor($kind, $own, $anchor)) {
            return ['verdict' => MetadataProviderIdVerdict::Unwitnessed, 'usable' => true, 'retry' => false, 'refused' => false];
        }
        if (MetadataProviderWitnesses::refuses($sources, $own, $anchor, $record->externalIds, $record->title, $record->originalTitle, $record->year)
            && !$this->namedInTheInstallsLanguage($context, $titles, $held, $record)) {
            $context->conversions[MetadataProviderAnchors::refusalKey($kind, $anchor->scheme, $converted ? $externalId : $anchor->providerId, $sources->mediaTitleId)] = '';

            return ['verdict' => MetadataProviderIdVerdict::Contradicted, 'usable' => false, 'retry' => true, 'refused' => true];
        }
        $verdict = MetadataProviderWitnesses::verdict($record->externalIds, MetadataProviderWitnesses::against($sources, $own, $anchor));

        return ['verdict' => $verdict, 'usable' => true, 'retry' => $verdict === MetadataProviderIdVerdict::Contradicted || $verdict === MetadataProviderIdVerdict::Silent, 'refused' => false];
    }

    /**
     * Whether a record refused by the name it has in a language a person chose for the title stands by
     * the name it has in the install's. So a choice never changes which record a title is on. A record
     * that cannot be read in the install's language stands, and the next fetch judges it.
     *
     * @param Held $held
     */
    private function namedInTheInstallsLanguage(MetadataProviderSyncContext $context, MetadataProviderTitles $titles, array $held, MetadataProviderTitle $record): bool
    {
        if ($held['anchor']->scheme === null || $context->localeFor($held['sources']->mediaTitleId)->language === $context->locale->language) {
            return false;
        }
        $answer = $titles->titles($context->connection, [['kind' => $record->kind, 'id' => $record->providerId, 'locale' => $context->locale]], $context->pass)[0] ?? null;
        $context->stats->requests++;
        if ($answer === null || $answer->log($this->resultHandler, __METHOD__)->isFailure()) {
            return $answer?->getFailureReason() !== MetadataProviderFailure::NotFound;
        }
        $named = $answer->getValue();

        return !MetadataProviderWitnesses::refuses($held['sources'], $titles->idScheme(), $held['anchor'], $named->externalIds, $named->title, $named->originalTitle, $named->year);
    }

    /**
     * Refuses each title whose record another title the manager tells apart holds on a stronger
     * anchor, or every holder when two such titles each confirm it. A title of this chunk is
     * answered with a refusal, and another title's stored row is named in the context's
     * `displaced` for the pass to work again.
     *
     * @param array<int, Held> $results
     * @return array<int, Held>
     */
    private function shared(MetadataProviderSyncContext $context, ExternalIdScheme $own, array $results): array
    {
        /** @var array<string, array<string, list<Holder>>> $byKind */
        $byKind = [];
        foreach ($results as $titleId => $held) {
            if ($held['answer']->isFailure() || $held['sources']->managerKey === '') {
                continue;
            }
            $managerIds = $held['sources']->idsBySource[MetadataSource::SERVARR] ?? [];
            $byKind[$held['sources']->kind->value][$held['anchor']->providerId][] = [
                'titleId'    => $titleId,
                'rank'       => $held['anchor']->rank(),
                'managerKey' => $held['sources']->managerKey,
                'managerIds' => $managerIds,
                'confirmed'  => self::confirms($held['answer']->getValue()->externalIds, $managerIds, $own),
                'row'        => null,
            ];
        }
        foreach ($byKind as $kindValue => $byId) {
            $holders = $this->rows->holders($context->connectionId, MediaKind::from($kindValue), array_map(strval(...), array_keys($byId)))->log($this->resultHandler, __METHOD__);
            if ($holders->isFailure()) {
                continue;
            }
            foreach ($holders->getValue() as ['row' => $row, 'managerKey' => $managerKey, 'managerIds' => $managerIds]) {
                if (!isset($results[$row->mediaTitleId]) && $managerKey !== '') {
                    $anchor = new MetadataProviderAnchor($row->providerId, $row->matchKind, $row->matchSource, $row->matchScheme, $row->idConflict);
                    $byId[$row->providerId][] = [
                        'titleId'    => $row->mediaTitleId,
                        'rank'       => $anchor->rank(),
                        'managerKey' => $managerKey,
                        'managerIds' => $managerIds,
                        'confirmed'  => self::confirms($row->links, $managerIds, $own),
                        'row'        => $row,
                    ];
                }
            }
            foreach ($byId as $members) {
                $refused = self::refusedHolders($members);
                foreach ($members as $member) {
                    if (!isset($refused[$member['titleId']])) {
                        continue;
                    }
                    $context->stats->refused++;
                    if ($member['row'] !== null) {
                        $context->displaced[$member['titleId']] = ['row' => $member['row'], 'kind' => MediaKind::from($kindValue)];
                        continue;
                    }
                    $results[$member['titleId']] = $this->refuseShared($context, $results[$member['titleId']]);
                }
            }
        }

        return $results;
    }

    /**
     * The holders of one record that are refused, keyed by title id. When two titles the manager
     * tells apart each confirm the record by a link, the record names neither alone and every
     * holder but a person's match is refused. Otherwise each holder that another title outranks
     * is refused. Titles that hold it by an NFO file refuse each other alone, because a file takes
     * no record from a title another source named.
     *
     * @param list<Holder> $members
     * @return array<int, true>
     */
    public static function refusedHolders(array $members): array
    {
        $refused = [];
        foreach ([false, true] as $byFile) {
            $confirming = array_values(array_filter($members, static fn(array $member): bool => $member['confirmed'] && ($member['rank'] === MetadataProviderAnchor::NFO_RANK) === $byFile));
            if (self::anyToldApart($confirming)) {
                $below = $byFile ? MetadataProviderAnchor::NFO_RANK + 1 : MetadataProviderAnchor::PERSON_RANK;
                $refused += array_fill_keys(array_column(array_filter($members, static fn(array $holder): bool => $holder['rank'] < $below), 'titleId'), true);
            }
        }
        foreach ($members as $member) {
            foreach ($members as $other) {
                if ($other['rank'] > $member['rank'] && self::toldApart($member, $other)) {
                    $refused[$member['titleId']] = true;
                    break;
                }
            }
        }

        return $refused;
    }

    /**
     * Whether any two of these holders are told apart.
     *
     * @param list<Holder> $members
     */
    private static function anyToldApart(array $members): bool
    {
        foreach ($members as $i => $member) {
            foreach (array_slice($members, $i + 1) as $other) {
                if (self::toldApart($member, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the media manager holds two holders as two works: two entries that share no id.
     * The same work held by two manager instances is one work.
     *
     * @param Holder $a
     * @param Holder $b
     */
    private static function toldApart(array $a, array $b): bool
    {
        if ($a['managerKey'] === $b['managerKey']) {
            return false;
        }
        foreach ($a['managerIds'] as $scheme => $id) {
            if (strcasecmp($id, $b['managerIds'][$scheme] ?? '') === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a record's links confirm a holder's media manager ids outside the provider's own
     * scheme.
     *
     * @param array<string, string> $links
     * @param array<string, string> $managerIds
     */
    private static function confirms(array $links, array $managerIds, ExternalIdScheme $own): bool
    {
        unset($managerIds[$own->value]);

        return MetadataProviderWitnesses::verdict($links, $managerIds) === MetadataProviderIdVerdict::Confirmed;
    }

    /**
     * A refusal of a title's record that a stronger anchor holds for another title, recorded so
     * the next pass passes the anchor by. A search match is named in `refusedSearches` instead.
     *
     * @param Held $held
     * @return Held
     */
    private function refuseShared(MetadataProviderSyncContext $context, array $held): array
    {
        $anchor = $held['anchor'];
        if ($anchor->matchKind === MetadataProviderMatchKind::Search) {
            $context->refusedSearches[$held['sources']->mediaTitleId] = true;
        } elseif ($anchor->scheme !== null) {
            $context->conversions[MetadataProviderAnchors::refusalKey($held['sources']->kind, $anchor->scheme, $held['externalId'] ?? $anchor->providerId, $held['sources']->mediaTitleId)] = '';
        }

        return self::refusal($held);
    }
}
