<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * The files whose trade of names is not finished, which a library scan leaves as they are. During a
 * trade, and between a stop and {@see NameTrades::finish()}, a file can wait in a hidden folder or be
 * at the path of another one, so a scan that took the disk as it is then would mark a waiting file
 * missing, and nothing would list it again once it has its file name back. The run or the finisher
 * moves the records of these files itself.
 *
 * The rows are read for each question, because a trade can begin or end while a scan runs. There are
 * none in an ordinary scan, and the read is then one lookup in an index.
 */
class UnfinishedTradeFiles
{
    public function __construct(
        private readonly OwedNameTradeRepository $trades,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether the file at `$path` is part of an unfinished trade, or the database did not answer. */
    public function holds(string $path): bool
    {
        return $this->without([$path]) === [];
    }

    /**
     * The paths that are part of no unfinished trade, which are none when the database did not answer,
     * so the next scan asks again.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function without(array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $trades = $this->trades->all()->log($this->resultHandler, __METHOD__);
        if ($trades->isFailure()) {
            return [];
        }
        $held = array_merge([], ...array_map(static fn(OwedNameTrade $trade): array => $trade->paths(), $trades->getValue()));
        if ($held === []) {
            return $paths;
        }

        return array_values(array_filter(
            $paths,
            static fn(string $path): bool => !array_any($held, static fn(string $one): bool => PathNormalizer::isAncestorOrEqualOnDisk($one, $path)),
        ));
    }
}
