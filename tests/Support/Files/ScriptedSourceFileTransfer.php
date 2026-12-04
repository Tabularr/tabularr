<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\Config;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MonotonicClock;
use Override;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\FileTransferFactory;

/**
 * A {@see FileTransfer} on the copy rung whose last two steps of a move a test scripts: the
 * sync of the placed copy, and the delete of the source.
 *
 * A development host answers both truthfully every time, so a delete whose answer is lost and
 * a sync that fails are unreachable without saying otherwise. Each script gets the path and
 * returns what the step answers. Null leaves the step real.
 */
final class ScriptedSourceFileTransfer extends FileTransfer
{
    /** @var list<string> The steps in the order they ran, as `sync:<path>` and `remove:<path>`. */
    public array $steps = [];

    /**
     * Built by {@see FileTransferFactory::scriptedSource()}.
     *
     * @param (\Closure(string): bool)|null $removeSource Answers the source's delete.
     * @param (\Closure(string): ?string)|null $syncPlaced Answers the placed copy's sync, null when it held.
     * @param (callable(resource, string): (int|false))|null $chunkWriter
     */
    public function __construct(
        DeviceIdentity $deviceIdentity,
        MonotonicClock $clock,
        LoggerInterface $logger,
        Config $config,
        FakeTempFileRegistry $ledger,
        private readonly ?\Closure $removeSource = null,
        private readonly ?\Closure $syncPlaced = null,
        ?callable $chunkWriter = null,
    ) {
        parent::__construct(
            $deviceIdentity,
            $clock,
            $logger,
            $config,
            $ledger,
            FixedWritePolicy::readAndWrite(),
            FileTransferFactory::inheritedPermissions(),
            new DirectoryMaker(),
            $chunkWriter,
            static function (int $seconds): void {},
        );
    }

    #[Override]
    protected function removeSource(string $source): bool
    {
        $this->steps[] = 'remove:' . basename($source);

        return $this->removeSource === null ? parent::removeSource($source) : ($this->removeSource)($source);
    }

    #[Override]
    protected function syncPlaced(string $destination): ?string
    {
        $this->steps[] = 'sync:' . basename($destination);

        return $this->syncPlaced === null ? parent::syncPlaced($destination) : ($this->syncPlaced)($destination);
    }
}
