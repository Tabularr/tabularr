<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleRepository;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MatchScorer;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Matching\PortMatchLookup;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * A person's match decisions for a title on one metadata provider type: confirming a candidate,
 * marking the title as not on the provider, clearing either, and searching by name or id for a
 * candidate to confirm. See docs/METADATA_PROVIDERS.md "Matching by name".
 *
 * A decision is recorded per provider type in the main database. Each connection of the type
 * forgets its match attempts, so Metadata Matches drops the title, and the caller queues the
 * folder's Get Latest from the provider to fetch the confirmed title or clear the old one.
 */
class MetadataProviderMatchDecisions
{
    /** How many candidates a Search Match search shows. */
    public const int SEARCH_CANDIDATES = 10;

    public function __construct(
        private readonly ProviderAvailability $availability,
        private readonly ConnectionRepository $connectionRepository,
        private readonly MetadataProviderTitlesRegistry $titlesRegistry,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly MetadataProviderMatchRepository $matches,
        private readonly MetadataProviderTitleRepository $rows,
        private readonly PeopleRepository $people,
        private readonly MatchEvidenceRepository $evidence,
        private readonly MetadataProviderMatcher $matcher,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Records a person's confirmed match, which every later pass anchors the title to. A title
     * already confirmed to the same record answers a no-op and keeps what later passes wrote, so
     * the caller queues no fetch and no media server refresh for it.
     *
     * @return Result<null>
     */
    public function confirm(int $mediaTitleId, string $service, string $providerId): Result
    {
        if (!$this->isProvider($service)) {
            return self::invalid('No metadata provider of that name.');
        }
        $providerId = trim($providerId);
        if (preg_match('/^[1-9]\d*$/', $providerId) !== 1) {
            return self::invalid('A provider ID is a number.');
        }
        $confirmed = $this->choices->confirm($mediaTitleId, $service, $providerId);
        if ($confirmed->isFailureOrNoOp()) {
            return $confirmed;
        }

        return $this->forgetAttempts($mediaTitleId, $service);
    }

    /**
     * Records that the provider does not hold the title under its current folder name, and
     * deletes what the provider wrote for it, so its fields come from the other sources again.
     *
     * @return Result<null>
     */
    public function markNotOnProvider(int $mediaTitleId, string $service): Result
    {
        if (!$this->isProvider($service)) {
            return self::invalid('No metadata provider of that name.');
        }
        $title = $this->title($mediaTitleId);
        if ($title->isFailure()) {
            return $title;
        }
        $marked = $this->choices->markNotOnProvider($mediaTitleId, $service, basename(PathNormalizer::normalize($title->getValue()->titlePath)));
        if ($marked->isFailure()) {
            return $marked;
        }
        $holding = $this->rows->connectionIdsHolding($mediaTitleId, $service);
        if ($holding->isFailure()) {
            return $holding;
        }
        // Every connection's rows go, enabled or not, so no merge reads a decided title's data.
        $connectionIds = array_values(array_unique([...$this->connectionIds($service), ...$holding->getValue()]));
        foreach ($connectionIds as $connectionId) {
            $deleted = $this->rows->deleteTitle($mediaTitleId, $connectionId);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $credits = $this->people->deleteTitleProviderCredits($mediaTitleId, $connectionId);
            if ($credits->isFailure()) {
                return $credits;
            }
        }

        return $this->forgetAttempts($mediaTitleId, $service);
    }

    /**
     * Clears a confirmed match or a decision that the title is not on the provider, so the next
     * Scan & Update matches the title again.
     *
     * @return Result<null>
     */
    public function clear(int $mediaTitleId, string $service): Result
    {
        if (!$this->isProvider($service)) {
            return self::invalid('No metadata provider of that name.');
        }
        $cleared = $this->choices->clearMatch($mediaTitleId, $service);
        if ($cleared->isFailure()) {
            return $cleared;
        }

        return $this->forgetAttempts($mediaTitleId, $service);
    }

    /**
     * The candidates a search finds for a title, best first, scored against its files. A query
     * that is a provider id, or one of the provider's own title addresses, reads that title
     * alone. An empty query searches the folder's own name and year. A search or a read the
     * provider gave no answer to is a failure that says why, never an empty list, because an empty
     * list tells the person that the provider holds no such title.
     *
     * @return Result<list<MatchCandidate>>
     */
    public function search(int $mediaTitleId, string $service, string $query): Result
    {
        $title = $this->title($mediaTitleId);
        if ($title->isFailure()) {
            return $title;
        }
        $sources = $title->getValue();
        $connection = $this->availability->usableConnections($service)[0] ?? null;
        $titles = $this->titlesRegistry->forType($service);
        if ($connection === null || $titles === null) {
            return self::invalid('No usable connection of that provider.');
        }
        $evidence = $this->evidence->evidence([$mediaTitleId => $sources->kind]);
        if ($evidence->isFailure()) {
            return $evidence;
        }
        $folder = MatchQuery::fromFolder($sources->kind, $sources->titlePath, $evidence->getValue()[$mediaTitleId] ?? new MatchEvidence());
        $pass = new MetadataProviderPass();
        $locale = $this->locale();

        $providerId = self::bareId($query);
        if ($providerId === null && self::isAddress($query)) {
            $resolved = $titles->addressId($connection, $sources->kind, trim($query), $pass);
            if ($resolved->isFailure()) {
                return $resolved;
            }
            $providerId = $resolved->getValue();
            if ($providerId === '') {
                return Result::successWithArray([], 'The address names no title the provider holds.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($providerId !== null) {
            $answer = $titles->titles($connection, [['kind' => $sources->kind, 'id' => $providerId, 'locale' => $locale, 'episodeLengths' => true]], $pass)[0] ?? null;
            if ($answer === null || $answer->isFailure()) {
                $answer?->log($this->resultHandler, __METHOD__);
                $reason = $answer?->getFailureReason();
                if ($reason !== MetadataProviderFailure::NotFound) {
                    return self::unanswered($connection, $reason instanceof MetadataProviderFailure ? $reason : MetadataProviderFailure::Unreachable);
                }

                return Result::successWithArray([], 'The provider holds no such title.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $found = $answer->getValue();
            $candidate = new MetadataProviderCandidate($found->providerId, $found->kind, $found->title, $found->originalTitle, $found->year, $found->originalLanguageCode, $found->posterPath);
            $detail = MatchDetail::fromTitle($found);
            $signals = MatchScorer::signals($folder, $candidate, 0, $detail);
            $facts = MatchCandidateFacts::of($folder, $found->title, $found->originalTitle, $found->slug, $detail);

            return Result::successWithArray(
                [new MatchCandidate($found->providerId, $found->title, $found->year, $found->originalLanguageCode, 0, $signals, MatchScorer::score($signals), true, $found->originalTitle, $found->posterPath, '', $found->externalIds, $facts)],
                'Title read by ID.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $searched = $folder;
        if (trim($query) !== '') {
            ['title' => $name, 'year' => $year] = TitleMetadataParser::folderTitleAndYear(trim($query));
            $searched = MatchQuery::named($sources->kind, $name, $year, $folder->evidence);
        }
        $lookup = new PortMatchLookup($titles, $connection, $locale, $pass, $this->resultHandler);
        $verdict = $this->matcher->matchMany([$searched], $lookup)[0] ?? null;
        if ($verdict === null || !$verdict->answered) {
            return self::unanswered($connection, $lookup->failure() ?? MetadataProviderFailure::Unreachable);
        }

        return Result::successWithArray(
            array_slice($verdict->candidates, 0, self::SEARCH_CANDIDATES),
            'Titles searched.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** The provider id a query is when it is a number alone. */
    public static function bareId(string $query): ?string
    {
        $query = trim($query);

        return preg_match('/^[1-9]\d*$/', $query) === 1 ? $query : null;
    }

    /** Whether a query is a web address, a host with a path, which the provider reads rather than searches. */
    public static function isAddress(string $query): bool
    {
        return preg_match('~^(?:https?://)?(?:[a-z0-9-]+\.)+[a-z]{2,}/\S~i', trim($query)) === 1;
    }

    /** @return Result<MetadataProviderTitleSources> */
    private function title(int $mediaTitleId): Result
    {
        $sources = $this->sourceIds->sourcesFor([$mediaTitleId], []);
        if ($sources->isFailure()) {
            return $sources;
        }
        $title = $sources->getValue()[$mediaTitleId] ?? null;

        return $title === null
            ? self::invalid('The title is not a movie or a series.')
            : Result::successWithObject($title, 'Title read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private function forgetAttempts(int $mediaTitleId, string $service): Result
    {
        foreach ($this->connectionIds($service) as $connectionId) {
            $forgotten = $this->matches->forget($connectionId, [$mediaTitleId]);
            if ($forgotten->isFailure()) {
                return $forgotten;
            }
        }

        /** @var Result<null> */
        return Result::success('Match decision recorded.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The database ids of the provider type's connections.
     *
     * @return list<int>
     */
    private function connectionIds(string $service): array
    {
        return array_values(array_filter(array_map(
            function (Connection $connection): int {
                $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);

                return $id->isSuccess() ? $id->getValue() : 0;
            },
            $this->availability->usableConnections($service),
        ), static fn(int $id): bool => $id > 0));
    }

    private function locale(): MetadataProviderLocale
    {
        return new MetadataProviderLocale(
            $this->config->settingString('metadata.provider_language'),
            $this->config->settingString('metadata.certification_country'),
        );
    }

    /** Whether the name is a metadata provider type with a title service, as a decision needs. */
    private function isProvider(string $service): bool
    {
        return in_array($service, ConnectionRole::MetadataProvider->types(), true) && $this->titlesRegistry->forType($service) !== null;
    }

    /**
     * The failure a search answers with when the provider gave it no answer, in words a person reads.
     * It carries the reason, so Metadata Matches can say under a Confirm why the provider's record
     * could not be compared.
     *
     * @return Result<never>
     */
    private static function unanswered(Connection $connection, MetadataProviderFailure $reason): Result
    {
        $next = $reason === MetadataProviderFailure::KeyRefused ? 'Enter a key of your own on the connection.' : 'Search again in a moment.';

        return Result::runtimeFailure(ucfirst($reason->reason($connection->name)) . '. ' . $next, LogLevel::Notice)
            ->withFailureReason($reason)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function invalid(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
