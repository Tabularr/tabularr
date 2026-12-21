<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/** What a {@see RemovalLedger} says. */
final readonly class RemovalLedgerContents
{
    /**
     * @param list<string> $untold files removed that no server was asked about
     * @param list<string> $told files removed that every server was asked about
     * @param list<array{connectionId: string, key: string}> $held requests that wait for the end of the run
     * @param array<string, true> $sent the requests that left for the untold files, by {@see requestKey()}
     * @param list<array{from: string, to: string, arrived: bool, asksMediaManagers: bool}> $untoldMoves
     *        the title folders files went from and to that no server was asked about, see {@see RemovalLedger::moving()}
     * @param array<string, true> $rescannedElsewhere the title folders Finish Stopped Renames asks Sonarr and Radarr
     *        to rescan, see {@see RemovalLedger::recordsKept()}
     */
    public function __construct(
        public array $untold,
        public array $told,
        public array $held,
        public array $sent,
        public array $untoldMoves = [],
        public array $rescannedElsewhere = [],
    ) {}

    public static function requestKey(string $connectionId, string $key): string
    {
        return $connectionId . "\0" . $key;
    }
}
