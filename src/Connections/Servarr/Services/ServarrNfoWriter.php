<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrMetadataClient;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Nfo\OtherWriters\NfoOtherWriter;
use App\Nfo\OtherWriters\NfoOtherWriting;
use Override;

/**
 * Reads the metadata settings of Sonarr, Radarr, and Lidarr, where one consumer writes Kodi's NFO files.
 * Lidarr's `artist.nfo` is no file Tabularr writes, so its album files alone count.
 */
final class ServarrNfoWriter implements NfoOtherWriter
{
    /** Their own name of the consumer, and its fields that write NFO files. */
    private const string CONSUMER = 'XbmcMetadata';
    private const array FIELDS = ['seriesMetadata', 'episodeMetadata', 'movieMetadata', 'albumMetadata'];

    public function __construct(
        private readonly ServarrMetadataClient $client,
        private readonly ServarrConnectionContextFactory $contexts,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['sonarr', 'radarr', 'lidarr'];
    }

    #[Override]
    public function writings(Connection $connection): Result
    {
        $context = $this->contexts->fromConnection($connection);
        if ($context === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $consumers = $this->client->getConsumers($context);
        if ($consumers->isFailure()) {
            return $consumers;
        }
        foreach ($consumers->getValue() as $consumer) {
            if (Cast::toString($consumer['implementation'] ?? '') !== self::CONSUMER || !Cast::toBool($consumer['enable'] ?? false)) {
                continue;
            }
            foreach (Cast::toList($consumer['fields'] ?? null) as $field) {
                if (is_array($field) && in_array(Cast::toString($field['name'] ?? ''), self::FIELDS, true) && Cast::toBool($field['value'] ?? false)) {
                    return Result::successWithArray([new NfoOtherWriting()], '', LogLevel::Debug);
                }
            }
        }

        return Result::successWithArray([], '', LogLevel::Debug);
    }
}
