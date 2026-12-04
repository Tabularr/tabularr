<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\Config;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Override;
use Tests\Support\FakeTempFileRegistry;

/**
 * A {@see FileTransfer} whose copy loop refuses every chunk while it moves a listed source.
 *
 * It is named rather than anonymous because its constructor types live in a docblock, and
 * PHPStan reads an anonymous class's docblocks as empty when its path-hash lookup misses.
 */
final class SourceRefusingFileTransfer extends FileTransfer
{
    /** The source of the move or copy in progress, which the chunk writer checks on every write. */
    private string $activeSource = '';

    /** @param list<string> $failSources Paths, or folders ending in `*`, whose copies refuse every chunk. */
    public function __construct(
        DeviceIdentity         $deviceIdentity,
        MonotonicClock         $clock,
        LoggerInterface        $logger,
        Config                 $config,
        private readonly array $failSources,
    ) {
        parent::__construct(
            $deviceIdentity,
            $clock,
            $logger,
            $config,
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            function ($handle, string $chunk): int|false {
                return $this->refuses($this->activeSource) ? false : fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );
    }

    /** A listed path refuses, and so does every path under a listed folder that ends in `*`. */
    private function refuses(string $source): bool
    {
        foreach ($this->failSources as $listed) {
            if ($listed === $source || (str_ends_with($listed, '*') && str_starts_with($source, substr($listed, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** The output's copy beside the original reads the output, before any hop sets another source. */
    #[Override]
    public function installNewVersion(
        string $original,
        string $tempFile,
        string $trashFile,
        string $newVersionPath,
        ?\Closure $progress = null,
        bool $keepOutput = false,
    ): Result {
        $this->activeSource = $tempFile;

        return parent::installNewVersion($original, $tempFile, $trashFile, $newVersionPath, $progress, $keepOutput);
    }

    #[Override]
    public function move(string $source, string $destination, TransferOptions $options): Result
    {
        $this->activeSource = $source;

        return parent::move($source, $destination, $options);
    }

    #[Override]
    public function copy(string $source, string $destination, TransferOptions $options): Result
    {
        $this->activeSource = $source;

        return parent::copy($source, $destination, $options);
    }
}
