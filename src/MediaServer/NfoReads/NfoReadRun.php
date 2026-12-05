<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Config\Model\MediaKind;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\Notify\RescanConnections;

/**
 * What a run of Write NFO Files leaves the media servers to read. The run only writes it down, and
 * {@see NfoReadDuty} asks once the run is over, so no request holds the run.
 */
class NfoReadRun
{
    private ?NfoReadLedger $ledger = null;

    private bool $refused = false;

    /** @var array<string, true> by title folder */
    private array $titles = [];

    public function __construct(
        private readonly NfoReadLedgers $ledgers,
        private readonly NfoReadServers $servers,
    ) {}

    /** Starts a run, and lets go of what a run that ended without {@see end()} held. */
    public function begin(): void
    {
        $this->ledger?->release();
        $this->ledger = null;
        $this->refused = false;
        $this->titles = [];
    }

    /** A file of the title was written. */
    public function wrote(int $titleId, MediaKind $kind, string $titlePath, string $folder, string $file): void
    {
        if ($this->ledger === null && !$this->refused) {
            $this->ledger = $this->ledgers->start();
            $this->refused = $this->ledger === null;
        }
        $this->ledger?->wrote($titleId, $kind->value, $titlePath, $folder, $file);
        $this->titles[$titlePath] = true;
    }

    /**
     * Hands what the run wrote to the media servers, and says what becomes of it, or '' where it
     * wrote nothing. The sentence names at most three media servers and counts the rest.
     */
    public function end(): string
    {
        $ledger = $this->ledger;
        $this->ledger = null;
        $ledger?->release();
        if ($this->titles === []) {
            return '';
        }
        $names = [];
        foreach (array_keys($this->titles) as $titlePath) {
            foreach ($this->servers->covering((string) $titlePath) as $connection) {
                $names[RescanConnections::nameOf($connection)] = true;
            }
        }
        $titles = CountFormatter::withNoun(count($this->titles), 'title', 'titles');
        $this->titles = [];
        if ($this->refused) {
            return 'No media server is asked to read the files of ' . $titles . ', because the data folder took no note of them.';
        }

        return $names === []
            ? 'No media server that takes Tabularr\'s changes holds the ' . $titles . ' written for.'
            : ListWords::bounded(array_map(strval(...), array_keys($names))) . ' ' . (count($names) === 1 ? 'is' : 'are') . ' asked to read the files of ' . $titles . ' now that the run is over.';
    }
}
