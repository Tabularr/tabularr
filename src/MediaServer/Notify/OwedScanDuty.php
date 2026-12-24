<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredService;
use App\Core\Background\DutyWithBacklog;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\MediaManager\MediaManagerChangeSink;
use Override;
use Throwable;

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
 *
 * Every folder and file a look reads is asked through {@see UnreachableRootGuard} first, as a request
 * asks a share, because a run that moves files into a share is the kind a person stops when the share
 * stops answering, and a read of a hard NFS mount waits until the share answers, which would hold the
 * runner and every schedule and folder watch with it. A run whose share gives no answer is left for
 * the next look, as long as its share stays silent.
 */
final class OwedScanDuty implements BackgroundDuty, DutyWithBacklog
{
    private const int TICK_SECONDS = 15;

    /** How long a count of a folder's files, which asks whether a title moved in part, may take. */
    private const int COUNT_MILLISECONDS = 2_000;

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

    /** @var array<string, true> The runs whose share gave no answer, by ledger, which are said once. */
    private array $silent = [];

    public function __construct(
        private readonly RemovalLedgers $ledgers,
        private readonly MediaServerNotifier $notifier,
        private readonly RequestPacer $pacer,
        private readonly Config $config,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly MediaManagerChangeSink $mediaManagers,
        private readonly UnreachableRootGuard $guard,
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
        $abandoned = $this->ledgers->abandoned();
        if ($abandoned !== []) {
            $this->makeSenders($abandoned);
        }
        foreach ($abandoned as $ledger) {
            $asked = $this->unanswered[$ledger->path()] ?? null;
            if ($asked !== null && $now - $asked['last'] < self::AGAIN_SECONDS) {
                $ledger->release();
                continue;
            }
            try {
                $read = $ledger->contents();
                $contents = $this->answers($read->folders()) ? $read->withMovesMade($this->guard) : null;
                $rescans = $contents === null ? null : $this->rescansOwedBy($contents);
                if ($contents === null || $rescans === null) {
                    $this->waitsForItsShare($ledger);
                    continue;
                }
                unset($this->silent[$ledger->path()]);
                $owed = $this->notifier->requestsOwedBy($contents);
                $owed = new OwedRequests([...$owed->requests, ...$rescans], $owed->isComplete);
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
     * Makes the services that send what the ledgers owe. A failure lets every ledger go, so what it
     * owes is not taken for sent and a later look finds it again.
     *
     * @param list<RemovalLedger> $ledgers
     */
    private function makeSenders(array $ledgers): void
    {
        $made = false;
        try {
            DeferredService::make($this->notifier, $this->mediaManagers);
            $made = true;
        } finally {
            foreach ($made ? [] : $ledgers as $ledger) {
                $ledger->release();
            }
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
     * theirs holds, send nothing. Null when a folder's share gave no answer.
     *
     * @return list<OwedRequest>|null
     */
    private function rescansOwedBy(RemovalLedgerContents $contents): ?array
    {
        $rescans = [];
        foreach ($contents->untoldMoves as $move) {
            if (!$move['asksMediaManagers']) {
                continue;
            }
            $holds = $this->holdsAFile($move['from']);
            if ($holds === null) {
                return null;
            }
            if (!$holds) {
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

    /**
     * Whether a file is anywhere in the folder, asked through the guard: null when its share gave no
     * answer. A folder that cannot be read, or whose files were not all counted in the time a count may
     * take, is taken as one that holds a file, so its title counts as moved in part.
     */
    private function holdsAFile(string $folder): ?bool
    {
        if ($folder === '') {
            return false;
        }
        $isFolder = $this->guard->ask([[DiskOps::IS_DIR, $folder]]);
        if (!array_key_exists(0, $isFolder)) {
            return null;
        }
        if ($isFolder[0] !== true) {
            return false;
        }
        $count = $this->guard->ask([[DiskOps::COUNT, $folder, self::COUNT_MILLISECONDS]]);
        if (!array_key_exists(0, $count)) {
            return null;
        }
        $counted = $count[0];
        if (!is_array($counted)) {
            $this->logger->verbose('Taken as a title moved in part, because its folder cannot be read: ' . LogText::path($folder), LogCategory::forClass(self::class));

            return true;
        }

        return ($counted['files'] ?? 0) > 0 || ($counted['complete'] ?? false) !== true;
    }

    /**
     * Whether every folder of `$folders` answered the guard, which a share that is silent does not.
     *
     * @param list<string> $folders
     */
    private function answers(array $folders): bool
    {
        $questions = [];
        foreach ($folders as $folder) {
            $questions[] = [DiskOps::IS_DIR, $folder];
        }

        return $questions === [] || count($this->guard->ask($questions)) === count($questions);
    }

    /** Leaves a run whose share gave no answer for the next look, and says so once. */
    private function waitsForItsShare(RemovalLedger $ledger): void
    {
        if (!isset($this->silent[$ledger->path()])) {
            $this->silent[$ledger->path()] = true;
            $this->logger->notice('What a stopped run owed a media server, Sonarr, or Radarr waits until the share it moved files on answers again.', LogCategory::forClass(self::class));
        }
        $ledger->release();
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
