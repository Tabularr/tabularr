<?php

declare(strict_types=1);

namespace App\MetadataProvider\NextEpisode;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\EpisodeCode;
use App\Library\Identity\ChangedRows;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;

/**
 * Keeps the next dated episode of each series, with how its number on disk stands in the order
 * Tabularr numbers the series by, TMDB's or TheTVDB's, which {@see MetadataProviderNumberingRow}
 * names.
 *
 * The number is the media manager's, because it names the file. Without one it is TheTVDB's where
 * the series' files stand at TheTVDB's numbers, and TMDB's where they stand at TMDB's. It runs in
 * the merge, sends no request, and takes up the series whose stored episode has aired.
 */
class NextEpisodeUpkeep
{
    public function __construct(
        private readonly NextEpisodeRepository $repository,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {}

    /**
     * The provider type a person's Hide for This Series of the warning is kept under, TMDB's, or ''
     * where none is installed.
     */
    public function service(): string
    {
        return $this->serviceOf(ExternalIdScheme::Tmdb);
    }

    /**
     * @param list<int> $titleIds
     * @param string|null $today As `YYYY-MM-DD`, the date now where none is given.
     * @param ChangedRows|null $changes Takes the series whose next episode changed.
     * @return Result<int> The series whose next episode changed.
     */
    public function refresh(array $titleIds, ?string $today = null, ?ChangedRows $changes = null): Result
    {
        $today ??= gmdate('Y-m-d');
        $aired = $this->repository->aired($today);
        if ($aired->isFailure()) {
            return $aired;
        }
        $titleIds = array_values(array_unique([...$titleIds, ...$aired->getValue()]));
        $tmdb = $this->service();
        $tvdb = $this->serviceOf(ExternalIdScheme::Tvdb);
        if ($titleIds === [] || ($tmdb === '' && $tvdb === '')) {
            return Result::successWithInt(0, 'No series to look at.', LogLevel::Debug);
        }
        $managed = $this->repository->managed($titleIds, $today);
        if ($managed->isFailure()) {
            return $managed;
        }
        $numberedBy = $this->repository->numberedBy($titleIds, $tmdb, $tvdb);
        if ($numberedBy->isFailure()) {
            return $numberedBy;
        }
        $lists = [];
        $matched = [];
        $entryIds = array_values(array_map(static fn(array $next): int => $next['entryId'], $managed->getValue()));
        foreach (array_filter([$tmdb, $tvdb], static fn(string $service): bool => $service !== '') as $service) {
            $listed = $this->repository->listed($titleIds, $service, $today);
            if ($listed->isFailure()) {
                return $listed;
            }
            $lists[$service] = $listed->getValue();
            $joined = $this->repository->matched($entryIds, $service);
            if ($joined->isFailure()) {
                return $joined;
            }
            $matched[$service] = $joined->getValue();
        }
        $found = [];
        foreach ($titleIds as $titleId) {
            $own = $managed->getValue()[$titleId] ?? null;
            $service = $numberedBy->getValue()[$titleId] ?? $tmdb;
            $found[$titleId] = self::next(
                $own,
                $own === null ? '' : $matched[$service][$own['entryId']] ?? '',
                $lists[$tmdb][$titleId] ?? null,
                $lists[$tvdb][$titleId] ?? null,
                $lists[$service][$titleId] ?? null,
                ConnectionTypes::find($service)->label ?? $service,
            );
        }

        return $this->repository->save($found, $changes);
    }

    /**
     * @param array{entryId: int, season: int, number: int, absolute: int|null, date: string}|null $managed
     * @param string $id The episode of the numbering provider that the map joins to the manager's, or ''.
     * @param array{fits: bool, newestFits: bool|null, absolute: bool, order: string, episodes: list<array{season: int, number: int, absolute: int|null, id: string, date: string}>}|null $tmdb
     * @param array{fits: bool, newestFits: bool|null, absolute: bool, order: string, episodes: list<array{season: int, number: int, absolute: int|null, id: string, date: string}>}|null $tvdb
     * @param array{fits: bool, newestFits: bool|null, absolute: bool, order: string, episodes: list<array{season: int, number: int, absolute: int|null, id: string, date: string}>}|null $numbered
     *        The list of the provider Tabularr numbers the series by, `$tmdb` or `$tvdb`.
     * @param string $label The name of that provider, such as TVDB.
     */
    private static function next(?array $managed, string $id, ?array $tmdb, ?array $tvdb, ?array $numbered, string $label): ?NextEpisode
    {
        $own = match (true) {
            $managed !== null => $managed,
            $tvdb !== null && $tvdb['fits'] => $tvdb['episodes'][0] ?? null,
            $tmdb !== null && $tmdb['newestFits'] === true => $tmdb['episodes'][0] ?? null,
            default => null,
        };
        if ($own === null) {
            return null;
        }
        $number = self::spelled($own['season'], $own['number']);
        if ($numbered === null) {
            return new NextEpisode($number, $own['date']);
        }
        $order = $label . ' ' . (EpisodeOrder::tryFrom($numbered['order'])?->label() ?? $numbered['order']);
        $there = self::counterpart($own, $id, $numbered['episodes']);
        if ($there === null) {
            return new NextEpisode($number, $own['date'], NextEpisodeFit::Missing, '', $order);
        }
        $same = $numbered['absolute']
            ? $there['absolute'] !== null && $there['absolute'] === ($own['absolute'] ?? ($own['season'] === 1 ? $own['number'] : null))
            : [$there['season'], $there['number']] === [$own['season'], $own['number']];

        return new NextEpisode(
            $number,
            $own['date'],
            $same ? NextEpisodeFit::Same : NextEpisodeFit::Other,
            $numbered['absolute'] && $there['absolute'] !== null ? '#' . $there['absolute'] : self::spelled($there['season'], $there['number']),
            $order,
        );
    }

    /**
     * The order's own row of the episode: the one the map joins, else the one that airs that day
     * alone. Two that air on one day are told apart by the number alone.
     *
     * @param array{season: int, number: int, absolute: int|null, date: string, ...} $own
     * @param list<array{season: int, number: int, absolute: int|null, id: string, date: string}> $episodes
     * @return array{season: int, number: int, absolute: int|null, id: string, date: string}|null
     */
    private static function counterpart(array $own, string $id, array $episodes): ?array
    {
        $joined = $id === '' ? null : array_find($episodes, static fn(array $episode): bool => $episode['id'] === $id);
        if ($joined !== null) {
            return $joined;
        }
        $sameDay = array_values(array_filter($episodes, static fn(array $episode): bool => $episode['date'] === $own['date']));

        return count($sameDay) === 1
            ? $sameDay[0]
            : array_find($sameDay, static fn(array $episode): bool => [$episode['season'], $episode['number']] === [$own['season'], $own['number']]);
    }

    private function serviceOf(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }

    private static function spelled(int $season, int $number): string
    {
        return EpisodeCode::episode($season, $number);
    }
}
