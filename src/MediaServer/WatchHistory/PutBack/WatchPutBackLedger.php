<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\Config\AppDataRoot;
use App\Core\Files\TempDirectoryNames;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What a run that renames a series' files owes the accounts of its media servers, in a file that
 * outlives the run's process.
 *
 * It names the watch history saved before the first rename and, before each rename, the two paths.
 * The process that works with it holds the lock of a file beside it, and the operating system gives
 * the lock up when the process ends. So a ledger whose lock is free is one nobody works with,
 * whether its run finished, was canceled, or was killed. The lock is not the ledger's own, because
 * Windows lets no other process read a locked file. {@see WatchPutBackLedgers} makes and finds them.
 */
final class WatchPutBackLedger
{
    private const string TITLE = 'title';
    private const string SAVE = 'save';
    private const string AGAIN = 'again';
    private const string MOVE = 'move';
    private const string FOLDER = 'folder';
    private const string TRADE = 'trade';
    private const string TRADED = 'traded';
    private const string STAYED = 'stayed';
    private const string CHANGE = 'change';
    private const string TRIED = 'tried';
    private const string PARKED = 'parked';

    /** What the lock's file adds to the ledger's name. */
    public const string LOCK = AppDataRoot::LOCK_SUFFIX;

    /**
     * @param resource $handle open for reading and writing
     * @param resource $lock locked by this process
     */
    public function __construct(private $handle, private $lock, public readonly string $path) {}

    /** The run may rename files of this title folder. */
    public function title(string $titlePath): bool
    {
        return $this->append([self::TITLE, $titlePath]);
    }

    /**
     * A watch history was saved, which the renames after it are put back from.
     *
     * @param list<string> $shown The files the server listed then, as this app spells them.
     */
    public function saved(string $connectionKey, string $save, array $shown): bool
    {
        return $this->append([self::SAVE, $connectionKey, $save, $shown]);
    }

    /**
     * The marks of some titles were read again before their turn and are others than the run's save holds.
     *
     * @param list<string> $titlePaths The titles.
     * @param list<string> $seriesIds The server's ids of them.
     * @param list<string> $shown The files the server listed of them then, as this app spells them.
     * @param string $instead The save that holds their marks of before.
     */
    public function savedAgain(string $connectionKey, string $save, array $shown, string $instead, array $titlePaths, array $seriesIds): bool
    {
        return $this->append([self::AGAIN, $connectionKey, $save, $shown, $instead, $titlePaths, $seriesIds]);
    }

    /** A file is about to be renamed. */
    public function moving(string $from, string $to): bool
    {
        return $this->append([self::MOVE, $from, $to]);
    }

    /**
     * A title folder is about to be renamed, which takes every file in it to the new folder. Each
     * file the server listed under the folder when the history was saved is taken to have moved
     * with it.
     */
    public function movingFolder(string $from, string $to): bool
    {
        return $this->append([self::FOLDER, rtrim($from, '/'), rtrim($to, '/')]);
    }

    /**
     * Files are about to trade names, so each one's new path is the path of another one of them now.
     * The size, the time, and the number the disk gives each file go with it, because a run that ends
     * in between leaves a file at every path either way.
     *
     * @param list<array{0: string, 1: string}> $moves The two paths of each file.
     */
    public function trading(array $moves): bool
    {
        return $this->append([self::TRADE, array_map(static fn(array $move): array => [$move[0], $move[1], self::stampOf($move[0])], $moves)]);
    }

    /** Every file of the trade written down last has its new path. */
    public function traded(): bool
    {
        return $this->append([self::TRADED]);
    }

    /** The rename or the trade written down last did not happen. */
    public function stayed(): bool
    {
        return $this->append([self::STAYED]);
    }

    /** The server is about to be told something that moves marks, where no file is renamed. */
    public function changing(): bool
    {
        return $this->append([self::CHANGE]);
    }

    /** A task took the ledger up. */
    public function tried(int $jobId): bool
    {
        return $this->append([self::TRIED, $jobId]);
    }

    /**
     * What is left waits for servers that are not asked to read the change. Each such save is kept for
     * the files its server does not list, and every other save of the ledger is done.
     *
     * @param list<array{save: string, shown: list<string>, without: list<string>}> $waiting The saves that wait, the files
     *        of each as the server listed them when it was made, and its series that are put back.
     * @param list<string> $done The other saves.
     */
    public function parked(array $waiting, array $done): bool
    {
        return $this->append([self::PARKED, array_map(static fn(array $one): array => [$one['save'], $one['shown'], $one['without']], $waiting), $done]);
    }

    /** Takes over everything another ledger owes, before anything of this run's own. */
    public function takeOver(self $other): bool
    {
        foreach ($other->lines() as $line) {
            if (($line[0] ?? '') !== self::TRIED && !$this->append($line)) {
                return false;
            }
        }

        return true;
    }

    public function contents(): WatchPutBackContents
    {
        $titles = [];
        /** @var list<array{connection: string, save: string, shown: list<string>, since: int, changed: bool, without: list<string>, done: bool}> $parts */
        $parts = [];
        $moves = [];
        $tries = 0;
        $lastJobId = 0;
        $parked = false;
        foreach ($this->lines() as $line) {
            $text = static fn(int $at): string => is_string($line[$at] ?? null) ? $line[$at] : '';
            $texts = static fn(int $at): array => self::texts($line[$at] ?? null);
            if ($text(0) !== self::TRIED) {
                $parked = $text(0) === self::PARKED;
            }
            switch ($text(0)) {
                case self::TITLE:
                    $titles[$text(1)] = true;
                    break;
                case self::SAVE:
                    $parts[] = ['connection' => $text(1), 'save' => $text(2), 'shown' => $texts(3), 'since' => count($moves), 'changed' => false, 'without' => [], 'done' => false];
                    break;
                case self::AGAIN:
                    $isOfThem = static fn(string $path): bool => array_any($texts(5), static fn(string $titlePath): bool => str_starts_with($path, rtrim($titlePath, '/') . '/'));
                    foreach ($parts as $at => $part) {
                        if ($part['connection'] === $text(1) && $part['save'] === $text(4)) {
                            $parts[$at]['without'] = [...$part['without'], ...$texts(6)];
                            $parts[$at]['shown'] = array_values(array_filter($part['shown'], static fn(string $path): bool => !$isOfThem($path)));
                        }
                    }
                    $parts[] = ['connection' => $text(1), 'save' => $text(2), 'shown' => $texts(3), 'since' => count($moves), 'changed' => false, 'without' => [], 'done' => false];
                    break;
                case self::MOVE:
                    $moves[] = [$text(1), $text(2)];
                    break;
                case self::FOLDER:
                    $moves[] = [$text(1), $text(2), true];
                    break;
                case self::TRADE:
                    $moves[] = ['trade' => self::tradeOf($line[1] ?? null), 'made' => false];
                    break;
                case self::TRADED:
                    $trade = array_key_last($moves);
                    if ($trade !== null && isset($moves[$trade]['trade'])) {
                        $moves[$trade]['made'] = true;
                    }
                    break;
                case self::CHANGE:
                    // Any of the run's saves may hold the series.
                    $parts = array_map(static fn(array $part): array => ['changed' => true] + $part, $parts);
                    break;
                case self::STAYED:
                    // The place in the list stays, because a save counts the renames before it.
                    if ($moves !== []) {
                        $moves[count($moves) - 1] = null;
                    }
                    break;
                case self::PARKED:
                    // A wait for a server that is not asked is no try, so a server that is asked
                    // later gets its tries from then on.
                    $tries = 0;
                    $waiting = [];
                    foreach (is_array($line[1] ?? null) ? $line[1] : [] as $one) {
                        $one = Cast::toList($one);
                        $waiting[Cast::toString($one[0] ?? '')] = [self::texts($one[1] ?? null), self::texts($one[2] ?? null)];
                    }
                    foreach ($parts as $at => $part) {
                        if (isset($waiting[$part['save']])) {
                            $parts[$at]['shown'] = $waiting[$part['save']][0];
                            $parts[$at]['without'] = array_values(array_unique([...$part['without'], ...$waiting[$part['save']][1]]));
                        } elseif (in_array($part['save'], $texts(2), true)) {
                            $parts[$at]['done'] = true;
                        }
                    }
                    break;
                case self::TRIED:
                    $tries++;
                    $lastJobId = Cast::toInt($line[1] ?? 0);
                    break;
            }
        }
        // The process may have ended between the last line and its rename.
        $last = $moves === [] ? null : $moves[count($moves) - 1];
        $happened = match (true) {
            $last === null         => true,
            isset($last['trade'])  => $last['made'] || self::tradeHappened($last['trade']),
            isset($last[2])        => is_dir(WindowsLongPath::forPhp($last[1])),
            default                => file_exists(WindowsLongPath::forPhp($last[1])),
        };
        if (!$happened) {
            $moves[count($moves) - 1] = null;
        }

        return new WatchPutBackContents(
            array_map(strval(...), array_keys($titles)),
            array_map(static fn(array $part): WatchPutBackPart => new WatchPutBackPart(
                $part['connection'],
                $part['save'],
                $part['shown'],
                self::filesMoved(array_values(array_filter(array_slice($moves, $part['since']))), $part['shown']),
                $part['changed'],
                $part['without'],
                $part['done'],
            ), $parts),
            $tries,
            $lastJobId,
            $parked,
        );
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * The size, the time, and the number the disk gives the file, or an empty list where it is not there.
     *
     * @return list<int>
     */
    private static function stampOf(string $path): array
    {
        $stat = @stat(WindowsLongPath::forPhp($path));

        return $stat === false ? [] : [$stat['size'], $stat['mtime'], $stat['ino']];
    }

    /** @return list<array{0: string, 1: string, 2: list<int>}> */
    private static function tradeOf(mixed $value): array
    {
        $files = [];
        foreach (is_array($value) ? $value : [] as $one) {
            $one = Cast::toList($one);
            $files[] = [Cast::toString($one[0] ?? ''), Cast::toString($one[1] ?? ''), array_map(Cast::toInt(...), Cast::toList($one[2] ?? null))];
        }

        return $files;
    }

    /**
     * Whether the files of a trade whose run ended have each other's paths, or will have once Tabularr
     * finishes the trade, which goes on to its end as soon as one file was renamed. A file at the path
     * of another one is told apart by its size and its time, and by the number the disk gives it where
     * the two are alike. A disk that is away does not answer, and the trade then counts as made, because
     * history that waits for it is not given up.
     *
     * @param list<array{0: string, 1: string, 2: list<int>}> $files
     */
    private static function tradeHappened(array $files): bool
    {
        $before = array_column($files, 2, 0);
        $isSeen = false;
        foreach ($files as [$from, $to, $mine]) {
            $there = self::stampOf($to);
            $its = $before[$to] ?? [];
            if ($there === [] || $its === []) {
                continue;
            }
            $isSeen = true;
            $isAlike = array_slice($mine, 0, 2) === array_slice($its, 0, 2);
            if ($isAlike ? $there[2] !== $its[2] : array_slice($there, 0, 2) === array_slice($mine, 0, 2)) {
                return true;
            }
        }

        return !$isSeen;
    }

    /**
     * Each rename as the two paths of a file, with a renamed folder taken as the rename of each file
     * the server listed under it, where the file is by then. Files that traded names are given in an
     * order that can be followed one after another, with each of them at a path of its own meanwhile.
     *
     * @param list<array{0: string, 1: string, 2?: true}|array{trade: list<array{0: string, 1: string, 2: list<int>}>, made: bool}> $moves
     * @param list<string> $shown
     * @return list<array{0: string, 1: string}>
     */
    private static function filesMoved(array $moves, array $shown): array
    {
        $files = [];
        $now = $shown;
        $moves = array_merge(...array_map(static function (array $move): array {
            if (!isset($move['trade'])) {
                return [$move];
            }
            $waiting = static fn(string $path): string => $path . TempDirectoryNames::TRADING_NAMES_SUFFIX;

            return [
                ...array_map(static fn(array $file): array => [$file[0], $waiting($file[0])], $move['trade']),
                ...array_map(static fn(array $file): array => [$waiting($file[0]), $file[1]], $move['trade']),
            ];
        }, $moves));
        foreach ($moves as $move) {
            if (!isset($move[2])) {
                $files[] = [$move[0], $move[1]];
                $now = array_map(static fn(string $path): string => $path === $move[0] ? $move[1] : $path, $now);
                continue;
            }
            foreach ($now as $at => $path) {
                if (str_starts_with($path, $move[0] . '/')) {
                    $now[$at] = $move[1] . substr($path, strlen($move[0]));
                    $files[] = [$path, $now[$at]];
                }
            }
        }

        return $files;
    }

    /** Nothing is owed any more. The file goes, and one that cannot is empty. */
    public function finish(): void
    {
        ftruncate($this->handle, 0);
        @fclose($this->handle);
        @unlink($this->path);
        @flock($this->lock, LOCK_UN);
        @fclose($this->lock);
        @unlink($this->path . self::LOCK);
    }

    /** Gives the lock up and leaves the file, for the task that puts the history back. */
    public function release(): void
    {
        @fclose($this->handle);
        @flock($this->lock, LOCK_UN);
        @fclose($this->lock);
    }

    /** @return list<list<mixed>> */
    private function lines(): array
    {
        $lines = [];
        rewind($this->handle);
        while (($line = fgets($this->handle)) !== false) {
            // A line the process was stopped in the middle of says nothing.
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $lines[] = array_values(Json::decodeStoredArrayOrEmpty(rtrim($line, "\n")));
        }
        fseek($this->handle, 0, SEEK_END);

        return $lines;
    }

    /** @param list<mixed> $line */
    private function append(array $line): bool
    {
        $json = Json::encodeStored($line);

        return $json !== null && @fwrite($this->handle, $json . "\n") === strlen($json) + 1 && @fflush($this->handle);
    }
}
