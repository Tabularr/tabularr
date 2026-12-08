<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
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

        $readsTmdbGroups = $this->titleServices->forType($service)?->idScheme() === ExternalIdScheme::Tmdb;
        $out = [];
        foreach ($sources->getValue() as $titleId => $source) {
            $out[$titleId] = $chosen->getValue()[$titleId] ?? self::fromSources($source, $libraryOrder ?? $this->libraries->getEpisodeOrderForPath($source['path']), $readsTmdbGroups);
        }

        return Result::successWithArray($out, 'Episode orders resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A media server's named orders are TMDB's episode groups and TheTVDB's alternates, and neither
     * means anything to the other provider, so there the media server does not answer. A group the
     * provider does not offer leaves the rest of the chain to answer, and so does an alternate of an
     * NFO file, which names no provider.
     *
     * @param array{path: string, mediaManager: string, mediaManagerName: string, mediaServer: string, mediaServerName: string, mediaServerGroup: string, nfoGroup: string, nfoGroupName: string} $source
     */
    private static function fromSources(array $source, string $libraryOrder, bool $readsTmdbGroups): ResolvedEpisodeOrder
    {
        $group = $source['mediaServerGroup'];
        $servedName = self::arrangementName($source['mediaServerName']);
        if ($group !== '' && $readsTmdbGroups) {
            $rest = self::fromSources(['mediaServer' => '', 'mediaServerGroup' => ''] + $source, $libraryOrder, true);

            return new ResolvedEpisodeOrder(EpisodeOrder::Alternate, EpisodeOrderSource::MediaServer, $servedName, $group, $rest);
        }
        $managed = EpisodeOrder::fromMediaManager($source['mediaManager']);
        if ($managed !== null) {
            return new ResolvedEpisodeOrder($managed, EpisodeOrderSource::MediaManager, $managed === EpisodeOrder::Alternate ? $source['mediaManagerName'] : '');
        }
        $served = $group === '' ? EpisodeOrder::tryFrom($source['mediaServer']) : null;
        if ($served === EpisodeOrder::Alternate && $servedName !== '' && !$readsTmdbGroups) {
            return new ResolvedEpisodeOrder($served, EpisodeOrderSource::MediaServer, $servedName);
        }
        if ($served !== null && $served !== EpisodeOrder::Alternate) {
            return new ResolvedEpisodeOrder($served, EpisodeOrderSource::MediaServer);
        }
        $named = EpisodeOrder::fromNfoGroup($source['nfoGroup']);
        if ($named === EpisodeOrder::Alternate && $source['nfoGroupName'] !== '') {
            return new ResolvedEpisodeOrder($named, EpisodeOrderSource::NfoFile, $source['nfoGroupName'], '', self::fromSources(['nfoGroup' => ''] + $source, $libraryOrder, $readsTmdbGroups));
        }
        if ($named !== null && $named !== EpisodeOrder::Alternate) {
            return new ResolvedEpisodeOrder($named, EpisodeOrderSource::NfoFile);
        }
        $library = EpisodeOrder::tryFrom($libraryOrder);
        if ($library !== null && $library->isLibraryChoice()) {
            return new ResolvedEpisodeOrder($library, EpisodeOrderSource::Library);
        }

        return new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default);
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
