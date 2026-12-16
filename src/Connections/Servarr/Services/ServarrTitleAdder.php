<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTitleAddClient;
use App\Connections\Servarr\Models\ServarrAddDestination;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerTitleAdder;
use App\MediaManager\Models\MediaManagerAddDestination;
use App\MediaManager\Models\MediaManagerTitleAddition;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Adds a series to Sonarr, a movie to Radarr or an artist to Lidarr, from the record the
 * app's own lookup answers for the title's id.
 *
 * The root folder is the parent of the title's folder, translated through the connection's
 * path mappings, and must be one of the app's root folders. The folder keeps its name. The
 * quality profile is matched by name. Radarr gets the minimum availability its Add dialog
 * defaults to, because the app keeps none. Lidarr gives the artist the root folder's metadata
 * profile and monitors only the albums the addition names. Lidarr unmonitors the artist when
 * `monitor` is `none`, and named albums replace `monitor`, so it is `all` beside them.
 */
final readonly class ServarrTitleAdder implements MediaManagerTitleAdder
{
    public function __construct(
        private ConnectionRegistry $connectionRegistry,
        private ServarrConnectionContextFactory $contextFactory,
        private MediaManagerSatelliteRepository $satelliteRepository,
        private ServarrTitleAddClient $addClient,
        private ServarrQualityProfileClient $qualityProfileClient,
        private ResultHandler $resultHandler,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    /** @return Result<MediaManagerAddDestination> */
    public function destination(int $connectionId): Result
    {
        $connection = $this->connectionFor($connectionId);
        if ($connection === null) {
            return $this->failure('The connection that held the title is gone from Tabularr.');
        }
        if (!$connection->enabled) {
            return $this->failure($connection->name . ' is turned off.');
        }
        $context = $this->contextFactory->fromConnection($connection, $connectionId);
        if ($context === null) {
            return $this->failure($connection->name . ' has no address.');
        }

        $roots = $this->addClient->rootFolders($context)->log($this->resultHandler, __METHOD__);
        if ($roots->isFailure()) {
            return $roots;
        }
        $profiles = $this->qualityProfileClient->listProfileNames($context)->log($this->resultHandler, __METHOD__);
        if ($profiles->isFailure()) {
            return $profiles;
        }
        $metadataProfiles = [];
        if ($context->isLidarr()) {
            $read = $this->addClient->metadataProfileIds($context)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $metadataProfiles = $read->getValue();
        }

        return Result::successWithObject(
            new ServarrAddDestination($context, $roots->getValue(), $profiles->getValue(), $metadataProfiles),
            'Read where ' . LogText::name($connection->name) . ' adds titles.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    public function add(MediaManagerAddDestination $destination, MediaManagerTitleAddition $addition, bool $dryRun): Result
    {
        if (!$destination instanceof ServarrAddDestination) {
            return Result::logicFailure('A destination another adapter made reached the Servarr adder.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $context = $destination->context;
        $name = $destination->connectionName();

        $wanted = self::lookupTerm($context, $addition);
        if ($wanted === null) {
            return $this->failure(sprintf('%s has no %s ID, which %s adds by.', $addition->title, self::idName($context), $name));
        }
        [$term, $idField, $id] = $wanted;
        $found = $this->addClient->lookup($context, $term)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $record = null;
        foreach ($found->getValue() as $candidate) {
            if (strcasecmp(Cast::toString($candidate[$idField] ?? ''), $id) === 0) {
                $record = $candidate;
                break;
            }
        }
        if ($record === null) {
            return $this->failure(sprintf('%s found nothing with %s ID %s.', $name, self::idName($context), $id));
        }
        if (Cast::toInt($record['id'] ?? 0) > 0) {
            return Result::noOp(sprintf('%s holds %s already.', LogText::name($name), Cast::toString($record[$context->isLidarr() ? 'artistName' : 'title'] ?? $addition->title)), LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $profileId = self::profileId($destination->qualityProfiles, $addition->qualityProfile);
        if ($profileId === null) {
            return $this->failure(sprintf('%s has no quality profile named %s.', $name, $addition->qualityProfile));
        }
        $root = self::rootFolder($destination, $addition->folder);
        if ($root === null) {
            $wantedRoot = (new PathMapper($context->getPathMappings()))->toNormalizedRemoteCandidates(dirname($addition->folder))[0];
            return $this->failure(sprintf('%s has no root folder at %s.', $name, $wantedRoot));
        }
        $metadataProfileId = $root['metadataProfileId'] > 0 ? $root['metadataProfileId'] : ($destination->metadataProfileIds[0] ?? 0);
        if ($context->isLidarr() && $metadataProfileId < 1) {
            return $this->failure($name . ' has no metadata profile.');
        }

        $record = self::recordToAdd($context, $record, $addition, $profileId, $root['path'], $metadataProfileId);
        if ($dryRun) {
            return Result::successWithInt(0, sprintf('%s would add %s under %s.', LogText::name($name), LogText::name($addition->title), LogText::path($root['path'])), LogLevel::Info);
        }

        $added = $this->addClient->create($context, $record)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $added;
        }

        return Result::successWithInt($added->getValue(), sprintf('%s added %s under %s.', LogText::name($name), LogText::name($addition->title), LogText::path($root['path'])), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The configured connection the `connections` row names, or null when it is gone. */
    private function connectionFor(int $connectionId): ?Connection
    {
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if (!in_array(strtolower($connection->type), $this->types(), true)) {
                continue;
            }
            $id = $this->satelliteRepository->getConnectionIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($id->isSuccess() && $id->getValue() === $connectionId) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * The lookup term, the record key holding the id and the id, or null when the title has
     * no id this type adds by.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function lookupTerm(ServarrContext $context, MediaManagerTitleAddition $addition): ?array
    {
        return match (true) {
            $context->isSonarr() => $addition->tvdbId === null ? null : ['tvdb:' . $addition->tvdbId, 'tvdbId', (string) $addition->tvdbId],
            $context->isRadarr() => $addition->tmdbId === null ? null : ['tmdb:' . $addition->tmdbId, 'tmdbId', (string) $addition->tmdbId],
            $addition->musicbrainzArtistId === null || $addition->musicbrainzArtistId === '' => null,
            default => ['lidarr:' . strtolower($addition->musicbrainzArtistId), 'foreignArtistId', strtolower($addition->musicbrainzArtistId)],
        };
    }

    private static function idName(ServarrContext $context): string
    {
        return match (true) {
            $context->isSonarr() => 'TVDB',
            $context->isRadarr() => 'TMDB',
            default => 'MusicBrainz artist',
        };
    }

    /** @param array<int, string> $profiles */
    private static function profileId(array $profiles, string $name): ?int
    {
        foreach ($profiles as $id => $profile) {
            if (strcasecmp($profile, trim($name)) === 0) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The app's root folder that the parent of `$folder` translates to, or null when none does.
     *
     * @return array{path: string, metadataProfileId: int}|null
     */
    private static function rootFolder(ServarrAddDestination $destination, string $folder): ?array
    {
        $candidates = (new PathMapper($destination->context->getPathMappings()))->toNormalizedRemoteCandidates(dirname($folder));
        foreach ([false, true] as $ignoreCase) {
            foreach ($destination->rootFolders as $root) {
                $rootPath = PathNormalizer::normalize($root['path']);
                foreach ($candidates as $candidate) {
                    if ($ignoreCase ? strcasecmp($rootPath, $candidate) === 0 : $rootPath === $candidate) {
                        return $root;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The lookup record with what the add sets: profile, root folder, folder, monitoring and
     * the add options, search included.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function recordToAdd(ServarrContext $context, array $record, MediaManagerTitleAddition $addition, int $profileId, string $rootPath, int $metadataProfileId): array
    {
        $separator = str_contains($rootPath, '\\') && !str_contains($rootPath, '/') ? '\\' : '/';
        $record['qualityProfileId'] = $profileId;
        $record['rootFolderPath'] = $rootPath;
        $record['path'] = rtrim($rootPath, '/\\') . $separator . basename($addition->folder);

        if ($context->isSonarr()) {
            $record['monitored'] = $addition->monitored;
            $record['seasonFolder'] = $addition->seasonFolders;
            if ($addition->seriesType !== null) {
                $record['seriesType'] = $addition->seriesType->value;
            }
            $record['addOptions'] = [
                'monitor'                      => $addition->monitored ? 'all' : 'none',
                'searchForMissingEpisodes'     => $addition->search,
                'searchForCutoffUnmetEpisodes' => false,
            ];
        } elseif ($context->isRadarr()) {
            $record['monitored'] = $addition->monitored;
            $record['minimumAvailability'] = 'released';
            $record['addOptions'] = [
                'monitor'        => $addition->monitored ? 'movieOnly' : 'none',
                'searchForMovie' => $addition->search,
            ];
        } else {
            $record['metadataProfileId'] = $metadataProfileId;
            $record['monitored'] = $addition->albumsToMonitor !== [];
            $record['addOptions'] = [
                'monitor'                => $addition->albumsToMonitor !== [] ? 'all' : 'none',
                'albumsToMonitor'        => $addition->albumsToMonitor,
                'searchForMissingAlbums' => $addition->search,
            ];
        }

        return $record;
    }

    /** @return Result<never> */
    private function failure(string $message): Result
    {
        return Result::runtimeFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
