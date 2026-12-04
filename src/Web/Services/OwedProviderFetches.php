<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Models\Result;
use App\Library\ValueObjects\ScanGates;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;

/**
 * Owes a metadata provider's usable connections the titles a save of metadata choices changes, and queues
 * the pass that fetches what is owed and nothing else. The provider's next pass that covers them fetches
 * them too, so a task that is refused, or that stops, loses none.
 */
readonly class OwedProviderFetches
{
    public function __construct(
        private ProviderAvailability $availability,
        private ConnectionRepository $connections,
        private MetadataProviderOwedFetchRepository $owed,
        private LibraryScanService $scans,
    ) {}

    /**
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function owe(string $service, array $titleIds): Result
    {
        $ids = [];
        foreach ($this->availability->usableConnections($service) as $connection) {
            $id = $this->connections->getIdByConfigKey($connection->id);
            if ($id->isFailure()) {
                return $id;
            }
            $ids[] = $id->getValue();
        }

        return $this->owed->owe($ids, $titleIds);
    }

    /**
     * Owes the titles and queues the pass.
     *
     * @param list<int> $titleIds
     * @return Result<mixed>
     */
    public function ask(string $service, array $titleIds): Result
    {
        $owed = $this->owe($service, $titleIds);

        return $owed->isFailure() ? $owed : $this->scans->launchForLibraries(null, ScanGates::fetchOwedMetadataProvider($service), null, 'manual');
    }
}
