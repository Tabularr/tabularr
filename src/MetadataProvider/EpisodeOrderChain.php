<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Nfo\Scan\NfoReadingPaths;

/**
 * Resolves the episode order a metadata provider fetches each series in, first answer wins. See
 * docs/METADATA_PROVIDERS.md "Episode orders".
 *
 * | Step | Answer |
 * |---|---|
 * | 1 | The order a person chose for the title in the detail panel |
 * | 2 | On TMDB, the episode group a media server sets for the show, because it names that group by its id |
 * | 3 | The media manager's order, because Sonarr names the files on disk in it |
 * | 4 | The order a media server sets for the show itself |
 * | 5 | The active episode group of the title's NFO file |
 * | 6 | The order chosen for the title's library path |
 * | 7 | Aired |
 *
 * A step whose order the provider holds and has counted the files in, with none of them at its own
 * episode number, does not answer, and the steps after it do, so no source moves a series to an
 * order that fits none of its files. A person's choice always answers, and so does Aired, which
 * the chain ends with anyway, so only the step that answers changes there and not the order. An
 * order not counted yet answers, as for a series the first pass has not fetched the orders of.
 *
 * Each provider fetches the series in the order resolved for it, so the media manager's kind of
 * order, such as Aired, gives TheTVDB its own Aired and TMDB its Aired. Which of the two stored
 * orders Tabularr numbers the series by is {@see \App\MetadataProvider\Support\MetadataProviderNumberingRow}'s
 * rule, which takes TheTVDB's for an order that came from Sonarr, because Sonarr numbers the files
 * in TheTVDB's order.
 */
class EpisodeOrderChain
{
    public function __construct(
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly MetadataProviderSourceIdRepository $sources,
        private readonly LibraryRegistry $libraries,
        private readonly MetadataProviderTitlesRegistry $titleServices,
        private readonly EpisodeOrderRepository $orders,
    ) {}

    /**
     * Each given series' resolved order for one provider type, keyed by title id. Without the
     * person's choices it answers what Automatic resolves to. `$libraryOrder` stands in for the
     * order of every title's library path, so a save of one can be told before it.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, ResolvedEpisodeOrder>>
     */
    public function resolve(string $service, array $titleIds, bool $withChoices = true, ?string $libraryOrder = null): Result
    {
        $chosen = $withChoices ? $this->choices->chosenOrders($service, $titleIds) : Result::successWithArray([], '', LogLevel::Debug);
        if ($chosen->isFailure()) {
            return $chosen;
        }
        $sources = $this->sources->episodeOrderSources($titleIds, new NfoReadingPaths($this->libraries->getLibraries())->reads(...));
        if ($sources->isFailure()) {
            return $sources;
        }

        $unchosen = array_keys(array_diff_key($sources->getValue(), $chosen->getValue()));
        $counted = $this->orders->countedOf($unchosen, $service);
        if ($counted->isFailure()) {
            return $counted;
        }
        $stored = [];
        foreach ($counted->getValue() as $order) {
            $stored[$order->mediaTitleId][] = $order;
        }

        $readsTmdbGroups = $this->titleServices->forType($service)?->idScheme() === ExternalIdScheme::Tmdb;
        $out = [];
        foreach ($sources->getValue() as $titleId => $source) {
            $holdsNone = static fn(ResolvedEpisodeOrder $order): bool => self::holdsNoFile($stored[$titleId] ?? [], $order);
            $out[$titleId] = $chosen->getValue()[$titleId] ?? self::fromSources($source, $libraryOrder ?? $this->libraries->getEpisodeOrderForPath($source['path']), $readsTmdbGroups, $holdsNone);
        }

        return Result::successWithArray($out, 'Episode orders resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A media server's named orders are TMDB's episode groups and TheTVDB's alternates, and neither
     * means anything to the other provider, so there the media server does not answer. A group the
     * provider does not offer leaves the rest of the chain to answer, and so does an alternate of an
     * NFO file, which names no provider. A step whose order `$holdsNone` says has no file at its own
     * number leaves the rest of the chain to answer too.
     *
     * @param array{path: string, mediaManager: string, mediaManagerName: string, mediaServer: string, mediaServerName: string, mediaServerGroup: string, nfoGroup: string, nfoGroupName: string} $source
     * @param \Closure(ResolvedEpisodeOrder): bool $holdsNone
     */
    private static function fromSources(array $source, string $libraryOrder, bool $readsTmdbGroups, \Closure $holdsNone): ResolvedEpisodeOrder
    {
        $group = $source['mediaServerGroup'];
        $servedName = self::arrangementName($source['mediaServerName']);
        if ($group !== '' && $readsTmdbGroups) {
            $rest = self::fromSources(['mediaServer' => '', 'mediaServerGroup' => ''] + $source, $libraryOrder, true, $holdsNone);
            $grouped = new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaServer, $servedName, $group, $rest);

            return $holdsNone($grouped) ? $rest : $grouped;
        }
        $managed = EpisodeOrder::fromMediaManager($source['mediaManager']);
        $answer = $managed === null ? null : new ResolvedEpisodeOrder($managed, EpisodeOrderSource::MediaManager, $managed === EpisodeOrder::Alternate ? $source['mediaManagerName'] : '');
        if ($answer !== null && !$holdsNone($answer)) {
            return $answer;
        }
        $served = $group === '' ? EpisodeOrder::tryFrom($source['mediaServer']) : null;
        $answer = match (true) {
            $served === EpisodeOrder::Alternate && $servedName !== '' && !$readsTmdbGroups => new ResolvedEpisodeOrder($served, EpisodeOrderSource::MediaServer, $servedName),
            $served !== null && $served !== EpisodeOrder::Alternate                         => new ResolvedEpisodeOrder($served, EpisodeOrderSource::MediaServer),
            default                                                                        => null,
        };
        if ($answer !== null && !$holdsNone($answer)) {
            return $answer;
        }
        $named = EpisodeOrder::fromNfoGroup($source['nfoGroup']);
        if ($named === EpisodeOrder::Alternate && $source['nfoGroupName'] !== '') {
            $rest = self::fromSources(['nfoGroup' => ''] + $source, $libraryOrder, $readsTmdbGroups, $holdsNone);
            $answer = new ResolvedEpisodeOrder($named, EpisodeOrderSource::NfoFile, $source['nfoGroupName'], '', $rest);

            return $holdsNone($answer) ? $rest : $answer;
        }
        $answer = $named !== null && $named !== EpisodeOrder::Alternate ? new ResolvedEpisodeOrder($named, EpisodeOrderSource::NfoFile) : null;
        if ($answer !== null && !$holdsNone($answer)) {
            return $answer;
        }
        $library = EpisodeOrder::tryFrom($libraryOrder);
        $answer = $library !== null && $library->isLibraryChoice() ? new ResolvedEpisodeOrder($library, EpisodeOrderSource::Library) : null;
        if ($answer !== null && !$holdsNone($answer)) {
            return $answer;
        }

        return new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default);
    }

    /**
     * Whether the provider's stored order that a resolution asks for has its files counted with none
     * of them at their own episode number. It finds the order as
     * {@see \App\MetadataProvider\Models\MetadataProviderEpisodeOrder::select()} finds the offered
     * one: by its id for one named by id, by its name for an alternate, and else the provider's own
     * numbering of the kind, or the first order of the kind. Aired is never passed over, because
     * the chain ends with it anyway, and an order Tabularr does not hold or has not counted is not.
     *
     * @param list<StoredEpisodeOrder> $stored The provider's stored orders of the series.
     */
    private static function holdsNoFile(array $stored, ResolvedEpisodeOrder $order): bool
    {
        if ($order->order === EpisodeOrder::Aired && $order->providerOrderId === '') {
            return false;
        }
        $kind = array_values(array_filter($stored, static fn(StoredEpisodeOrder $one): bool => match (true) {
            $order->providerOrderId !== ''            => $one->orderId === $order->providerOrderId,
            $order->order === EpisodeOrder::Alternate => $one->order === EpisodeOrder::Alternate && strcasecmp(trim($one->name), trim($order->name)) === 0,
            default                                   => $one->order === $order->order,
        }));
        $held = array_find($kind, static fn(StoredEpisodeOrder $one): bool => $one->orderId === '') ?? $kind[0] ?? null;
        $score = $held?->score;

        return $score !== null && $score->same === 0 && $score->other + $score->review + $score->missing > 0;
    }

    /**
     * The order's name on its own provider, which a media server puts in brackets after the
     * provider's, as in `TheTVDB (Netflix)`.
     */
    private static function arrangementName(string $served): string
    {
        return preg_match('/^[^(]+\((.+)\)$/', trim($served), $matches) === 1 ? trim($matches[1]) : trim($served);
    }
}
