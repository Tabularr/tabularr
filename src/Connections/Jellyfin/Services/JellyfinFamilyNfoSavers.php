<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

use App\Config\Model\PathMapper;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Nfo\OtherWriters\NfoOtherWriter;
use App\Nfo\OtherWriters\NfoOtherWriting;
use Override;

/** Reads which libraries of Jellyfin and Emby save NFO files, from each library's own options. */
final readonly class JellyfinFamilyNfoSavers implements NfoOtherWriter
{
    private const string SAVER = 'nfo';

    /** The library types whose files Tabularr may write. One without a type mixes movies and series. */
    private const array TYPES = ['', 'movies', 'tvshows', 'mixed'];

    public function __construct(
        private JellyfinFamilyApiClient $client,
        private ConnectionRegistry $connections,
        private ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    #[Override]
    public function writings(Connection $connection): Result
    {
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        $libraries = $this->client->getLibraries($baseUrl, trim($connection->apiKey));
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $writings = [];
        foreach ($libraries->getValue() as $library) {
            if (!in_array(strtolower(Cast::toString($library['CollectionType'] ?? '')), self::TYPES, true) || !self::saves($library['LibraryOptions'] ?? null)) {
                continue;
            }
            $folders = [];
            foreach (Cast::toNonEmptyStringList($library['Locations'] ?? []) as $location) {
                foreach ($mapper->toLocalCandidates($location) as $folder) {
                    $folders[] = PathNormalizer::normalize($folder);
                }
            }
            if ($folders !== []) {
                $writings[] = new NfoOtherWriting(Cast::toString($library['Name'] ?? ''), array_values(array_unique($folders)));
            }
        }

        return Result::successWithArray($writings, '', LogLevel::Debug);
    }

    /** A library without a list of savers saves as Save Local Metadata says. */
    private static function saves(mixed $options): bool
    {
        if (!is_array($options)) {
            return false;
        }
        $savers = $options['MetadataSavers'] ?? null;

        return is_array($savers)
            ? in_array(self::SAVER, array_map(static fn(mixed $saver): string => strtolower(Cast::toString($saver)), $savers), true)
            : Cast::toBool($options['SaveLocalMetadata'] ?? false);
    }
}
