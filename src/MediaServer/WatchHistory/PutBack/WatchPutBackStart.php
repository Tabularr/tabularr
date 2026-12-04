<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\MediaServer\WatchHistory\WatchHistorySave;

/** The ledger a run writes its renames to, and the servers whose history is saved and not put back. */
final readonly class WatchPutBackStart
{
    /**
     * @param list<string> $saved The servers whose history was saved, by name.
     * @param list<string> $notPermitted Those of them whose permission is off.
     * @param WatchPutBackLedger|null $ledger Null where no server's history is put back.
     * @param list<string> $unsaved The accounts no run can read, such as "Kim on Plex".
     * @param array<string, WatchHistorySave> $saves What was saved, by connection.
     */
    public function __construct(public array $saved = [], public array $notPermitted = [], public ?WatchPutBackLedger $ledger = null, public array $unsaved = [], public array $saves = []) {}
}
