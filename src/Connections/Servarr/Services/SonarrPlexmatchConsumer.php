<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrMetadataClient;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaManager\PlexmatchConsumer;
use Override;

/** Reads Sonarr's metadata settings. Sonarr 4 and 5 hold the same two of Plex's, off by default. */
final class SonarrPlexmatchConsumer implements PlexmatchConsumer
{
    /** Sonarr's own name of the consumer, and its field that writes the file. */
    private const string CONSUMER = 'PlexMetadata';
    private const string FIELD = 'seriesPlexMatchFile';

    public function __construct(
        private readonly ServarrMetadataClient $client,
        private readonly ServarrConnectionContextFactory $contexts,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['sonarr'];
    }

    #[Override]
    public function writesPlexmatch(Connection $connection): Result
    {
        $context = $this->contexts->fromConnection($connection);
        if ($context === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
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
                if (is_array($field) && Cast::toString($field['name'] ?? '') === self::FIELD) {
                    return Result::successWithBool(Cast::toBool($field['value'] ?? false), '', LogLevel::Debug);
                }
            }
        }

        return Result::successWithBool(false, '', LogLevel::Debug);
    }
}
