<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\WatchHistory\RunWatchAccounts;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;

/**
 * Saves what people watched of a run's series before the first one changes, and puts it back by
 * file after each. One run uses one of these, and writes one save for each server.
 */
final class PlexmatchWatchHistory
{
    /** @var array<string, WatchHistorySave|Result<mixed>> by connection */
    private array $saves = [];

    /** @var array<string, array<array-key, WatchHistorySave>> the save a series is put back from where it is not the run's, by connection and series */
    private array $own = [];

    /** @var array<string, true> the connections whose accounts were named */
    private array $told = [];

    /** @var array<string, string> the server each connection reaches, '' where it did not answer */
    private array $servers = [];

    /**
     * What the run's restores share of each server, so a server that kept no mark through the wait
     * of one series' restore holds the run for that wait once, not once for each series.
     */
    private readonly RunWatchAccounts $listed;

    /** @param array<string, array<array-key, string>> $series The title of each series of the run, by connection and the server's id. */
    public function __construct(
        private readonly WatchHistorySaver $saver,
        private readonly WatchHistoryRestorer $restorer,
        private readonly WatchHistoryStore $store,
        private readonly ResultHandler $resultHandler,
        private readonly string $reason,
        private readonly array $series,
    ) {
        $this->listed = new RunWatchAccounts();
    }

    public static function allowed(Connection $connection): bool
    {
        return $connection->allows(ConnectionChange::WatchHistory);
    }

    /**
     * The save that holds a series' marks of now. The run's save of a server is made the first time it
     * is asked for, and the marks of each series after that are read again, because a run over many
     * takes hours.
     *
     * @param string $seriesId The server's id of the title.
     * @return Result<WatchHistorySave>
     */
    public function save(Connection $connection, string $seriesId): Result
    {
        $first = !isset($this->saves[$connection->id]);
        $save = $this->runSave($connection);
        if ($first || $save->isFailure()) {
            return $save;
        }
        $again = $this->saver->saveAgain($connection, $save->getValue(), [$seriesId => $this->series[$connection->id][$seriesId] ?? ''])->log($this->resultHandler, __METHOD__);
        if ($again->isFailure()) {
            return Result::dependencyFailure('The watch history of ' . LogText::name($connection->name) . ' could not be read again, so the series is left as it is. ' . ReaderMessage::of($again), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($again);
        }
        if ($again->getValue() !== $save->getValue()) {
            $this->own[$connection->id][$seriesId] = $again->getValue();
        }

        return $again;
    }

    /** @return Result<WatchHistorySave> */
    private function runSave(Connection $connection): Result
    {
        $series = $this->series[$connection->id] ?? [];
        if ($series === []) {
            return Result::dependencyFailure('The watch history of ' . LogText::name($connection->name) . ' could not be saved, because it names none of these series.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if (!isset($this->saves[$connection->id])) {
            $saved = $this->saver->save($connection, $this->reason, [], $series, whole: true)->log($this->resultHandler, __METHOD__);
            $this->saves[$connection->id] = $saved->isFailure()
                ? Result::dependencyFailure('The watch history of ' . LogText::name($connection->name) . ' could not be saved. ' . ReaderMessage::of($saved), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($saved)
                : $saved->getValue();
            $this->dropOlder($connection);
        }
        $save = $this->saves[$connection->id];

        return $save instanceof WatchHistorySave ? Result::successWithObject($save, '', LogLevel::Debug) : $save;
    }

    /**
     * Has one series put back from the save an earlier run made before it changed the series' file,
     * and says whether there is one.
     *
     * @param string $seriesId The server's id of the title.
     * @param string $changedAt When the file was changed, as the database has it.
     */
    public function useSaveBefore(Connection $connection, string $seriesId, string $changedAt): bool
    {
        $at = DbClock::parse($changedAt) ?? 0;
        // Another server at the address has a series of the same id, and its marks are in no save of the first.
        $server = $this->server($connection);
        $save = $server === '' ? null : array_find($this->store->saves(), static fn(WatchHistorySave $save): bool => $save->connectionKey === $connection->id
            && $save->serverId === $server
            && $save->savedAt <= $at
            && $save->savedAt > $at - SettingsRegistry::PLEXMATCH_OWED_SAVE_SECONDS
            && in_array($seriesId, $save->seriesIds, true));
        if ($save === null) {
            return false;
        }
        $this->own[$connection->id][$seriesId] = $save;

        return true;
    }

    /**
     * Puts back what the save holds of one title, and clears what its files took over from others.
     *
     * @param string $seriesId The server's id of the title.
     * @return string What was done, in a sentence, '' when there was nothing to do.
     */
    public function putBack(Connection $connection, int $titleId, string $seriesId): string
    {
        $save = $this->own[$connection->id][$seriesId] ?? $this->saves[$connection->id] ?? null;
        if (!$save instanceof WatchHistorySave || $seriesId === '') {
            return '';
        }
        $restored = $this->restorer->restore($save->limitedTo([$seriesId]), $connection, new WatchRestoreRequest(titleIds: [$titleId], exact: true), listed: $this->listed)->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            return 'Watch history was saved and could not be put back. ' . ReaderMessage::of($restored) . NameMark::fromStars(' *Restore Watch History* puts it back.');
        }

        return self::sentence($restored->getValue());
    }

    private static function sentence(WatchRestoreReport $report): string
    {
        $sentences = [];
        if ($report->total('changed') > 0) {
            $sentences[] = sprintf('Watch history: %s put back.', CountFormatter::withNoun($report->total('changed'), 'mark was', 'marks were'));
        } elseif (array_sum(array_map($report->total(...), ['same', 'played_since'])) > 0) {
            $sentences[] = 'Watch history: every mark is as it was.';
        }
        $left = $report->total('failed') + $report->total('unseen') + $report->total('not_found') + $report->total('outside');
        if ($left > 0) {
            $sentences[] = sprintf('%s not put back. The save is listed in ' . NameMark::of(SettingsPath::Backups->value) . '.', CountFormatter::withNoun($left, 'mark was', 'marks were'));
        }
        foreach ($report->unread() as $account) {
            $sentences[] = $account->name . ' was left out. ' . $account->reason;
        }

        return implode(' ', $sentences);
    }

    /**
     * Whoever the save does not hold, in a sentence each. A run says it once for each server.
     *
     * @return list<string>
     */
    public function leftOut(Connection $connection): array
    {
        $save = $this->saves[$connection->id] ?? null;
        $told = isset($this->told[$connection->id]);
        $this->told[$connection->id] = true;

        return $save instanceof WatchHistorySave && !$told
            ? array_map(static fn(UnreadWatchAccount $account): string => sprintf('The watch history of %s is not in the save. %s', $account->name, $account->reason), $save->unread)
            : [];
    }

    /** The id of the server the connection reaches, asked once in a run. */
    private function server(Connection $connection): string
    {
        if (!isset($this->servers[$connection->id])) {
            $id = $this->saver->serverId($connection);
            $this->servers[$connection->id] = $id->isSuccess() ? $id->getValue() : '';
        }

        return $this->servers[$connection->id];
    }

    /** A run after each import makes many saves, so the oldest of them go. Another server's saves are its own. */
    private function dropOlder(Connection $connection): void
    {
        $run = $this->saves[$connection->id] ?? null;
        if (!$run instanceof WatchHistorySave) {
            return;
        }
        $kept = 0;
        foreach ($this->store->saves() as $save) {
            if ($save->connectionKey !== $connection->id || $save->serverId !== $run->serverId || !$save->isOfTitles() || !in_array($save->reason, [$this->reason, $this->reason . WatchHistorySaver::AGAIN], true)) {
                continue;
            }
            // A run counts once, and the saves of its later series go with it.
            $kept += $save->reason === $this->reason ? 1 : 0;
            if ($kept > SettingsRegistry::PLEXMATCH_SAVES_KEPT || ($kept === SettingsRegistry::PLEXMATCH_SAVES_KEPT && $save->reason !== $this->reason)) {
                $this->store->delete($save)->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
