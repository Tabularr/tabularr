<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\MediaManager\MediaManagerChangeSink;
use FilesystemIterator;
use Override;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

/**
 * Sends what a stopped run still owed a media server, Sonarr, or Radarr: the library scans of what a
 * run of Move to Trash or Delete Title removed, and of the title folders a run that moves or renames
 * files moved them out of and into, with the rescan by Sonarr or Radarr of each title the files left
 * or went to where the run moved them itself.
 *
 * A canceled run is ended with its process, so it cannot send anything itself. Its
 * {@see RemovalLedger} says what it removed and moved. A pass sends one request at most and waits
 * for neither the gap between two of them nor another process's request, so it blocks for as long
 * as one request takes. It reads no library folder for a removal. A run stopped with the whole
 * machine is looked at before the media server is up again, so a server that does not answer is
 * asked again for an hour. Sonarr and Radarr are asked once, because a rescan that does not reach
 * them leaves the title as their own next rescan finds it.
 */
final class OwedScanDuty implements BackgroundDuty, DutyWithBacklog
{
    private const int TICK_SECONDS = 15;

    /** How long a server that did not answer is left alone, and how long it is asked at all. */
    private const int AGAIN_SECONDS = 300;
    private const int GIVE_UP_SECONDS = 3600;

    /** The name Sonarr and Radarr's rescans are written down under in the ledger, and paced by. */
    private const string MEDIA_MANAGERS = 'media-managers';

    private ?float $lastLook = null;

    /** @var array<string, array{first: float, last: float}> By ledger, when a server of it did not answer. */
    private array $unanswered = [];

    /** @var list<array{ledger: RemovalLedger, requests: list<OwedRequest>}> */
    private array $owed = [];

    public function __construct(
        private readonly RemovalLedgers $ledgers,
        private readonly MediaServerNotifier $notifier,
        private readonly RequestPacer $pacer,
        private readonly Config $config,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly MediaManagerChangeSink $mediaManagers,
    ) {}

    /** Whether a media server scan is still owed, which the next passes ask for. */
    #[Override]
    public function hasBacklog(): bool
    {
        return $this->owed !== [];
    }

    #[Override]
    public function name(): string
    {
        return 'owed-media-server-scans';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        if ($this->owed !== []) {
            return 1;
        }

        return $this->lastLook === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastLook)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->owed === []) {
            if ($this->secondsUntilNextTick() > 0) {
                return Result::noOp();
            }
            $this->lastLook = $this->clock->now();
            $this->look();
        }

        return $this->sendOne() ? Result::success() : Result::noOp();
    }

    /** The files stay, so the next runner sends what this one did not. */
    #[Override]
    public function shutdown(): void
    {
        foreach ($this->owed as $owed) {
            $owed['ledger']->release();
        }
        $this->owed = [];
    }

    private function look(): void
    {
        $now = $this->clock->now();
        foreach ($this->ledgers->abandoned() as $ledger) {
            $asked = $this->unanswered[$ledger->path()] ?? null;
            if ($asked !== null && $now - $asked['last'] < self::AGAIN_SECONDS) {
                $ledger->release();
                continue;
            }
            try {
                $contents = $ledger->contents()->withMovesMade();
                $owed = $this->notifier->requestsOwedBy($contents);
                $owed = new OwedRequests([...$owed->requests, ...$this->rescansOwedBy($contents)], $owed->isComplete);
            } catch (Throwable $e) {
                // A ledger that cannot be read once cannot be read later either.
                $this->logger->error('What a stopped run owed a media server was not sent: ' . $e->getMessage(), LogCategory::forClass(self::class));
                $owed = new OwedRequests([]);
            }
            if (!$owed->isComplete && ($asked === null || $now - $asked['first'] < self::GIVE_UP_SECONDS)) {
                $this->unanswered[$ledger->path()] = ['first' => $asked['first'] ?? $now, 'last' => $now];
                $ledger->release();
                continue;
            }
            unset($this->unanswered[$ledger->path()]);
            $requests = $owed->requests;
            if ($requests === []) {
                $ledger->finish();
                continue;
            }
            $this->logger->info(sprintf(
                'A run was stopped with %s to a media server left to send.',
                CountFormatter::withNoun(count($requests), 'request', 'requests'),
            ), LogCategory::forClass(self::class));
            $this->owed[] = ['ledger' => $ledger, 'requests' => $requests];
        }
    }

    /**
     * The rescan by Sonarr or Radarr of each title a stopped run moved part of, without the ones
     * that left already. A title moved in part keeps its old path in Sonarr or Radarr, so the folder
     * its files left is rescanned there and sees them gone, and the folder they went to is the one
     * the finished run would have asked for. A folder whose file records the run kept is rescanned by
     * Finish Stopped Renames before it gives them back. A title whose files the run changed in place and did
     * not ask about is rescanned in its folder, as the finished run asks for it. A title moved whole is told through its new folder, as
     * {@see \App\Tasks\System\StoppedMoveTitles} tells it, and a rescan of the folder it left would
     * find it empty. A move the run told Sonarr and Radarr of itself, and a folder that no title of
     * theirs holds, send nothing.
     *
     * @return list<OwedRequest>
     */
    private function rescansOwedBy(RemovalLedgerContents $contents): array
    {
        $rescans = [];
        foreach ($contents->untoldMoves as $move) {
            if (!$move['asksMediaManagers'] || !$this->holdsAFile($move['from'])) {
                continue;
            }
            foreach ([$move['from'], $move['to']] as $folder) {
                if ($folder === '' || isset($rescans[$folder]) || isset($contents->rescannedElsewhere[$folder])
                    || isset($contents->sent[RemovalLedgerContents::requestKey(self::MEDIA_MANAGERS, $folder)])) {
                    continue;
                }
                $rescans[$folder] = new OwedRequest(self::MEDIA_MANAGERS, self::MEDIA_MANAGERS, $folder, function () use ($folder): null {
                    $this->mediaManagers->afterInPlaceChange([$folder]);

                    return null;
                });
            }
        }

        foreach ($contents->untoldChanges as $change) {
            $folder = $change['folder'];
            if (!$change['asksMediaManagers'] || $folder === '' || isset($rescans[$folder]) || isset($contents->rescannedElsewhere[$folder])
                || isset($contents->sent[RemovalLedgerContents::requestKey(self::MEDIA_MANAGERS, $folder)])) {
                continue;
            }
            $rescans[$folder] = new OwedRequest(self::MEDIA_MANAGERS, self::MEDIA_MANAGERS, $folder, function () use ($folder): null {
                $this->mediaManagers->afterInPlaceChange([$folder]);

                return null;
            });
        }

        return array_values($rescans);
    }

    /** Whether a file is anywhere in the folder, which it stops at the first of. */
    private function holdsAFile(string $folder): bool
    {
        if ($folder === '' || !is_dir(WindowsLongPath::forPhp($folder))) {
            return false;
        }
        try {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(WindowsLongPath::forPhp($folder), FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof SplFileInfo && $entry->isFile()) {
                    return true;
                }
            }
        } catch (UnexpectedValueException $e) {
            $this->logger->verbose('Taken as a title moved in part, because its folder cannot be read: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return true;
        }

        return false;
    }

    /** Whether a request left. */
    private function sendOne(): bool
    {
        $owed = $this->owed[0] ?? null;
        if ($owed === null) {
            return false;
        }
        $request = $owed['requests'][0] ?? null;
        $sent = $request !== null && $this->pacer->paceNow(
            $request->server,
            $this->config->settingInt('library.media_server_notify_gap_ms'),
            function () use ($owed, $request): void {
                try {
                    ($request->send)();
                } catch (Throwable $e) {
                    $this->logger->error('Notification failed for ' . $request->server . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
                }
                $owed['ledger']->sent($request->connectionId, $request->key);
            },
        );
        if ($sent) {
            array_shift($owed['requests']);
            $this->owed[0] = $owed;
        }
        if ($owed['requests'] === []) {
            $owed['ledger']->finish();
            array_shift($this->owed);
        }

        return $sent;
    }
}
