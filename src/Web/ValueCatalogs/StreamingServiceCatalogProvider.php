<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Library\Release\MediaFileReleaseRepository;

/** The streaming service codes a release name carries, ranked by the files that carry each. */
final class StreamingServiceCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly MediaFileReleaseRepository $releases,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::StreamingService;
    }

    #[\Override]
    public function supplied(): array
    {
        return array_map(
            static fn(string $code): CatalogEntry => new CatalogEntry($code, SettingsRegistry::RELEASE_STREAMING_SERVICE_NAMES[$code]),
            SettingsRegistry::RELEASE_STREAMING_SERVICES,
        );
    }

    #[\Override]
    public function library(): Result
    {
        return $this->releases->streamingServices();
    }
}
