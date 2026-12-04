<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\MissingConnections;
use App\Core\Utils\ResultHandler;

/**
 * What the connections table says about stored data: the connections whose data is still being
 * deleted, the ones that answer as another server than their data came from, and the ones missing
 * from config.json. A failed read shows no state rather than failing the page.
 */
class ConnectionDataStates
{
    public function __construct(
        private readonly ConnectionDataClearRepository $clears,
        private readonly ConnectionRepository $connections,
        private readonly MissingConnections $missing,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @return array{deleting: list<ConnectionDataClear>, clearing: array<string, ConnectionDataClear>, server_changed: list<string>, missing: list<MissingConnection>}
     */
    public function states(): array
    {
        $deleting = [];
        $clearing = [];
        $owed = $this->clears->owed()->log($this->resultHandler, __METHOD__);
        foreach ($owed->isSuccess() ? $owed->getValue() : [] as $clear) {
            if ($clear->deleted) {
                $deleting[] = $clear;
            } else {
                $clearing[$clear->configKey] = $clear;
            }
        }
        $changed = $this->connections->serverChangedKeys()->log($this->resultHandler, __METHOD__);

        $missing = $this->missing->list()->log($this->resultHandler, __METHOD__);

        return [
            'deleting'       => $deleting,
            'clearing'       => $clearing,
            'server_changed' => $changed->isSuccess() ? $changed->getValue() : [],
            'missing'        => $missing->isSuccess() ? $missing->getValue() : [],
        ];
    }
}
