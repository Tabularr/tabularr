<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;

/** What a {@see RemovalLedger} says. */
final readonly class RemovalLedgerContents
{
    /**
     * @param list<string> $untold files removed that no server was asked about
     * @param list<string> $told files removed that every server was asked about
     * @param list<array{connectionId: string, key: string}> $held requests that wait for the end of the run
     * @param array<string, true> $sent the requests that left for the untold files, by {@see requestKey()}
     * @param list<array{from: string, to: string, arrived: bool, asksMediaManagers: bool, wholeFolder?: bool}> $untoldMoves
     *        the title folders files went from and to that no server was asked about, and whether the title folder
     *        itself was renamed, see {@see RemovalLedger::moving()}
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
     * The folders a look at what the run owed reads: each folder a title left or went to, the folder of each
     * file a batch wrote down, and the folder of each file the run removed, each once.
     *
     * @return list<string>
     */
    public function folders(): array
    {
        $folders = [];
        foreach ($this->untoldMoves as $move) {
            $folders[$move['from']] = true;
            $folders[$move['to']] = true;
        }
        foreach ($this->plannedFiles as $files) {
            foreach ($files as [$old, $new]) {
                $folders[dirname($old)] = true;
                $folders[dirname($new)] = true;
            }
        }
        foreach ([...$this->untold, ...$this->told] as $file) {
            $folders[dirname($file)] = true;
        }
        unset($folders['']);

        return array_map('strval', array_keys($folders));
    }

    /**
     * The same without the moves written down ahead of a batch that no file of went, because the run was
     * stopped before it reached them, so nothing is asked about a title it did not change. A file that left
     * its old path or is at its new one counts as gone, which a file that got another name at its new
     * folder does too.
     *
     * Each file is asked about through `$guard`, as a request asks a share, so the background runner that
     * asks this never waits on a share that does not answer. Null when one of them got no answer, so the
     * caller looks at the run again later rather than guess which titles it changed.
     */
    public function withMovesMade(UnreachableRootGuard $guard): ?self
    {
        if ($this->plannedFiles === []) {
            return $this;
        }
        $questions = [];
        foreach ($this->plannedFiles as $files) {
            foreach ($files as [$old, $new]) {
                $questions[] = [DiskOps::STAT, $old];
                $questions[] = [DiskOps::STAT, $new];
            }
        }
        $answers = $guard->ask($questions);
        if (count($answers) < count($questions)) {
            return null;
        }
        $there = [];
        foreach ($questions as $index => [, $path]) {
            $there[$path] = $answers[$index] !== false;
        }
        $made = array_values(array_filter($this->untoldMoves, function (array $move) use ($there): bool {
            $files = $this->plannedFiles[$move['from'] . "\0" . $move['to']] ?? null;

            return $files === null || array_any($files, static fn(array $file): bool => !$there[$file[0]] || $there[$file[1]]);
        }));

        return new self($this->untold, $this->told, $this->held, $this->sent, $made, $this->rescannedElsewhere, [], $this->untoldChanges);
    }

    public static function requestKey(string $connectionId, string $key): string
    {
        return $connectionId . "\0" . $key;
    }
}
