<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Process\WindowsLongPath;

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
     * @param array<string, list<array{string, string}>> $plannedFiles the files of each move that only
     *        {@see RemovalLedger::planned()} wrote down, by the move's folders, each by the path it had and the one it gets
     * @param list<array{folder: string, asksMediaManagers: bool}> $untoldChanges the title folders the run changed files of
     *        in place and did not ask about, see {@see RemovalLedger::changedInPlace()}
     */
    public function __construct(
        public array $untold,
        public array $told,
        public array $held,
        public array $sent,
        public array $untoldMoves = [],
        public array $rescannedElsewhere = [],
        public array $plannedFiles = [],
        public array $untoldChanges = [],
    ) {}

    /**
     * The same without the moves written down ahead of a batch that no file of went, because the run was
     * stopped before it reached them, so nothing is asked about a title it did not change. A file that left
     * its old path or is at its new one counts as gone, which a file that got another name at its new
     * folder does too.
     */
    public function withMovesMade(): self
    {
        if ($this->plannedFiles === []) {
            return $this;
        }
        $made = array_values(array_filter($this->untoldMoves, function (array $move): bool {
            $files = $this->plannedFiles[$move['from'] . "\0" . $move['to']] ?? null;

            return $files === null || array_any($files, static function (array $file): bool {
                $old = WindowsLongPath::forPhp($file[0]);
                $new = WindowsLongPath::forPhp($file[1]);
                clearstatcache(true, $old);
                clearstatcache(true, $new);

                return !file_exists($old) || file_exists($new);
            });
        }));

        return new self($this->untold, $this->told, $this->held, $this->sent, $made, $this->rescannedElsewhere, [], $this->untoldChanges);
    }

    public static function requestKey(string $connectionId, string $key): string
    {
        return $connectionId . "\0" . $key;
    }
}
