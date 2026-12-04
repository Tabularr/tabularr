<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * Answers which of a provider's episodes another provider's episode id names. A metadata provider
 * type that can convert episode ids implements it.
 *
 * Each call takes the caller's {@see MetadataProviderPass}, which a refused key or a run of
 * network failures ends.
 */
interface MetadataProviderEpisodeIds extends ConnectionPort
{
    /** The scheme of the ids it converts. */
    public function convertsFrom(): ExternalIdScheme;

    /**
     * The provider's episode id for each requested one, keyed as the requests are, and '' where it
     * names no episode of that series.
     *
     * @param array<int, array{seriesId: string, episodeId: string}> $requests
     * @return array<int, Result<string>>
     */
    public function episodeIds(Connection $connection, array $requests, MetadataProviderPass $pass): array;
}
