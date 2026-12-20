<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * What one run of Get Recent Changes from Managers and Servers did, which its closing sentence reports.
 *
 * A connection that was not read, or that its limit stopped, keeps the sentence that says why
 * and what the next run does, because "Not read: Jellyfin." left the user to guess both. The
 * connections that did not answer, and those the connection monitor holds unavailable, are named
 * together in the sentence that opens the message, through {@see ConnectionsNotRead}.
 */
final class RecentChangesOutcome
{
    /** What the run does about one connection it could not read, and about several. */
    public const string NOT_READ_ONE = 'the next run asks it again';
    public const string NOT_READ_MANY = 'the next run asks them again';

    /** What the run does about connections it could not read once each is owed a read, which a run makes as soon as it answers again. */
    public const string NOT_READ_OWED_ONE = 'Tabularr reads it again once it answers';
    public const string NOT_READ_OWED_MANY = 'Tabularr reads them again once they answer';

    /**
     * What the run does about connections it could not read while the schedule of the task is off, when no
     * run comes after it and the next Library Scan reads their changes.
     */
    public const string NOT_READ_BY_SCAN_ONE = 'the next ' . NameMark::OPEN . 'Library Scan' . NameMark::CLOSE . ' reads it again';
    public const string NOT_READ_BY_SCAN_MANY = 'the next ' . NameMark::OPEN . 'Library Scan' . NameMark::CLOSE . ' reads them again';

    /** Whether every connection the run could not read is owed a read, see {@see \App\Library\RecentChanges\OwedRecentChangesReads}. */
    public bool $notReadOwed = false;

    /** Whether the schedule of the task is off, so no run follows this one and the next Library Scan reads what it could not. */
    public bool $scheduleOff = false;

    public int $connections = 0;
    public int $changes = 0;
    public int $titlesRead = 0;
    public int $scannedFolders = 0;
    public int $scanJobId = 0;
    public int $owedReads = 0;

    /** The titles read again because a media server scanned the library their waiting files are in. */
    public int $serverWaitsRead = 0;

    /**
     * @var array<string, array{name: string, requests: int}> the media servers that did not answer
     *      some of the requests for the titles the run read by themselves after the last connection,
     *      by config key, each with the number of those requests, whose titles the next run reads again
     */
    public array $unansweredTitleReads = [];

    /** @var array<string, string> the connections whose changes could not be read, by name, each with the sentence that says why */
    public array $failed = [];
    /** @var list<string> the names of the media server connections that answer as another server, which nothing reads until a person answers */
    public array $paused = [];
    /** @var array<string, string> the connections whose read reached its limit for one run before it finished, by name, each with the sentence that says so */
    public array $partial = [];
    /** @var array<string, string> the media servers that saved most of what they hold again and whose libraries were read once, by name, each with the sentence that says so */
    public array $librariesRead = [];
    /**
     * @var array<string, array{0: int, 1: int, 2: array<string, true>}> the media servers whose
     *      later parts named titles in a library this run walked already, by name, each with the
     *      titles that walk answered, the titles changed after the walk began, which the next run
     *      reads, and the folders of those walked libraries
     */
    public array $answeredByWalks = [];
    /** Whether the run stopped before it finished, at its time limit or at a Stop. */
    public bool $stopped = false;

    /** @param ConnectionsNotRead $notRead the connections that did not answer or were left out */
    public function __construct(
        public readonly ConnectionsNotRead $notRead = new ConnectionsNotRead(new DateFormatter()),
    ) {}

    /** Puts a connection whose changes could not be read in the outcome, with the sentence that says why. */
    public function notRead(string $connection, string $why): void
    {
        $this->failed[$connection] = $why;
    }

    /** Puts a connection whose read reached its limit in the outcome, with the sentence that says so. */
    public function readInPart(string $connection, string $sentence): void
    {
        $this->partial[$connection] = $sentence;
    }

    /** Puts a media server whose libraries were read once in place of its changes in the outcome, with the sentence that says so. */
    public function readLibraries(string $connection, string $sentence): void
    {
        $this->librariesRead[$connection] = $sentence;
    }

    /**
     * Adds to a media server's count of the titles a walk earlier in the run answered, `$answered`,
     * and of those changed after the walk began, `$left`, which the next run reads, in the walked
     * libraries whose folders are `$folders`.
     *
     * @param list<string> $folders
     */
    public function answeredByWalk(string $connection, int $answered, int $left, array $folders): void
    {
        if ($answered === 0 && $left === 0) {
            return;
        }
        [$before, $leftBefore, $foldersBefore] = $this->answeredByWalks[$connection] ?? [0, 0, []];
        $this->answeredByWalks[$connection] = [$before + $answered, $leftBefore + $left, $foldersBefore + array_fill_keys($folders, true)];
    }

    /**
     * Puts a media server that did not answer `$requests` of the requests for the titles the run
     * read by themselves in the outcome, by its config key and the name the sentence gives it.
     */
    public function titleReadsNotAnswered(string $key, string $name, int $requests): void
    {
        $this->unansweredTitleReads[$key] = ['name' => $name, 'requests' => ($this->unansweredTitleReads[$key]['requests'] ?? 0) + $requests];
    }

    /**
     * Whether some connection's changes were not read, or a media server did not answer some of
     * the requests for the titles the run read by themselves, so the run ends with errors.
     */
    public function hasErrors(): bool
    {
        return $this->failed !== [] || $this->unansweredTitleReads !== [] || !$this->notRead->isEmpty();
    }

    /** Whether the run read, queued or owed anything. */
    public function didWork(): bool
    {
        return $this->changes > 0 || $this->titlesRead > 0 || $this->scannedFolders > 0 || $this->owedReads > 0 || $this->serverWaitsRead > 0 || $this->librariesRead !== [];
    }

    /**
     * The run's line under the task's name, which leaves out the count the results bar shows,
     * {@see \App\Tasks\System\RecentChangesSyncSystemTask::countOf()}. The changes it found and
     * what they led to, the titles read again and the folders queued for a scan, stay here, because
     * they count other things than the connections the bar counts.
     */
    public function sentence(): string
    {
        $parts = [];
        $notRead = match (true) {
            $this->notReadOwed => $this->notRead->sentences(self::NOT_READ_OWED_ONE, self::NOT_READ_OWED_MANY),
            $this->scheduleOff => $this->notRead->sentences(self::NOT_READ_BY_SCAN_ONE, self::NOT_READ_BY_SCAN_MANY),
            default            => $this->notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY),
        };
        if ($notRead !== '') {
            $parts[] = $notRead;
        }
        if ($this->changes === 0 && $this->librariesRead === [] && $this->connections === 0) {
            $parts[] = 'No connection was read.';
        } elseif ($this->changes > 0) {
            $parts[] = sprintf(
                'Found %s, so Tabularr looked again at %s and queued %s for a scan.',
                CountFormatter::withNoun($this->changes, 'change', 'changes'),
                CountFormatter::withNoun($this->titlesRead, 'title', 'titles'),
                CountFormatter::withNoun($this->scannedFolders, 'folder', 'folders'),
            );
        }
        if ($this->owedReads > 0) {
            $parts[] = sprintf('Read %s owed a media manager read.', CountFormatter::withNoun($this->owedReads, 'title', 'titles'));
        }
        if ($this->serverWaitsRead > 0) {
            $parts[] = sprintf(
                'Read %s again, because a media server that had not listed %s files has scanned the library that holds them.',
                CountFormatter::withNoun($this->serverWaitsRead, 'title', 'titles'),
                $this->serverWaitsRead === 1 ? 'its' : 'their',
            );
        }
        foreach ($this->unansweredTitleReads as ['name' => $connection, 'requests' => $requests]) {
            $parts[] = sprintf(
                '%s did not answer %s of the requests for the titles it read by themselves, so the next run reads those titles again.',
                $connection,
                CountFormatter::format($requests),
            );
        }
        foreach ($this->answeredByWalks as $connection => [$answered, $left, $folders]) {
            $where = count($folders) === 1 ? 'a library' : 'libraries';
            $parts[] = $left === 0
                ? sprintf(
                    '%s named %s in %s that Tabularr had already walked in this run, so that walk answered %s and Tabularr did not walk %s again.',
                    $connection,
                    CountFormatter::withNoun($answered, 'more title', 'more titles'),
                    $where,
                    $answered === 1 ? 'it' : 'them',
                    count($folders) === 1 ? 'the library' : 'those libraries',
                )
                : sprintf(
                    '%s named %s in %s that Tabularr had already walked in this run, so Tabularr did not walk %s again: the walk answered %s, and the next run reads the %s that %s changed after the walk began.',
                    $connection,
                    CountFormatter::withNoun($answered + $left, 'more title', 'more titles'),
                    $where,
                    count($folders) === 1 ? 'the library' : 'those libraries',
                    CountFormatter::format($answered),
                    CountFormatter::format($left),
                    $connection,
                );
        }
        array_push($parts, ...array_values($this->librariesRead), ...array_values($this->failed), ...array_values($this->partial));
        if ($this->paused !== []) {
            $parts[] = sprintf("Paused until you clear or keep the earlier server's data in " . NameMark::of(SettingsPath::Connections->value) . ": %s.", implode(', ', $this->paused));
        }

        if ($this->stopped) {
            $parts[] = 'It stopped before it finished, so the next run reads again what this one did not finish.';
        }

        return implode(' ', $parts);
    }
}
