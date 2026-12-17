<?php

declare(strict_types=1);

namespace App\Connections\Plex\Notify;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * The metadata refresh of one title Tabularr moved or renamed whose folder kept its modified time,
 * by the title's own rating key, sent once Plex lists the title away from the folder it left.
 *
 * A library scan of the new folder moves the title's files there and keeps its rating key, but Plex
 * reads the subtitle files beside the moved videos again in a library scan only when the folder's
 * modified time is newer than the one it stored, so they answer 404 until the title is refreshed.
 * A metadata refresh of the title alone reads them again: on a library of 935 movies and others of
 * shows, a movie, a show renamed whole, a show of four seasons, and 40 movies in one run each had
 * every external subtitle answer 200 afterwards, and Plex queued, matched, and refreshed those titles
 * and no other (Plex 1.43.6.11212, 2026-12-17). Sent before Plex has finished the library scan, the
 * refresh reads the title at its old folder, and 28 of 40 such titles lost their external subtitles,
 * so each title waits for one read of it to find every file away from the folder it left, which
 * took 0 to 7 seconds after the library scans of 40 movies were sent, and then every subtitle of
 * the 40 answered 200. Plex is read once a second, and a title it has not moved after
 * {@see WAIT_SECONDS} in which it listed no moved title at its new folder is named in a warning and
 * not refreshed. The titles of one server that wait one after another, as the end of a run sends
 * them, share that wait, and each title Plex lists at its new folder starts it again, so a Plex that
 * is slow but goes on listing the moved titles has each of them refreshed, and one that lists none
 * of them costs the run one wait in all rather than one for each title, which was 40 minutes for 40
 * titles. A title that starts more than {@see WAIT_SECONDS} after the last wait ended, as a later
 * run's does, waits on its own. The refresh is never forced and never of a library.
 */
final class PlexTitleRefreshAfterMove
{
    /** How long one title waits for Plex to list it away from the folder it left, in seconds. */
    public const int WAIT_SECONDS = 60;

    /** How many episodes of a show one read of its files lists. */
    private const int LEAVES_PER_PAGE = 500;

    /** @var \Closure(int): void sleeps for the given number of microseconds */
    private readonly \Closure $sleep;

    /**
     * @var array<string, float> by server, the monotonic time at which the shared wait ends unless
     *      Plex lists another moved title at its new folder first
     */
    private array $waitEnds = [];

    /** @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds. */
    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep === null ? static function (int $microseconds): void {
            usleep($microseconds);
        } : \Closure::fromCallable($sleep);
    }

    /**
     * Waits until Plex lists the title away from the folders it left, then sends the metadata
     * refresh of that one item.
     *
     * @param list<string> $from the folders the title left, as Plex names them
     */
    public function refresh(Connection $connection, string $baseUrl, string $ratingKey, array $from): void
    {
        $server = $connection->id . "\0" . $baseUrl;
        $now = $this->clock->now();
        if (!isset($this->waitEnds[$server]) || $now > $this->waitEnds[$server] + self::WAIT_SECONDS) {
            $this->waitEnds[$server] = $now + self::WAIT_SECONDS;
        }
        while (true) {
            $moved = $this->moved($connection, $baseUrl, $ratingKey, $from);
            if ($moved === null) {
                return;
            }
            if ($moved) {
                $this->waitEnds[$server] = $this->clock->now() + self::WAIT_SECONDS;
                $this->plex->refreshItem($baseUrl, $connection->apiKey, $ratingKey)->log($this->resultHandler, __METHOD__);

                return;
            }
            if ($this->clock->now() >= $this->waitEnds[$server]) {
                $this->logger->warning(sprintf(
                    '%s still lists item %s at %s and listed no moved title at its new folder for %d seconds, so it was not sent a metadata refresh of it, and the subtitle files beside its moved videos answer 404 until Plex refreshes that title.',
                    LogText::name($connection->name),
                    $ratingKey,
                    LogText::path($from[0] ?? ''),
                    self::WAIT_SECONDS,
                ), LogCategory::forClass(self::class));

                return;
            }
            ($this->sleep)(1_000_000);
        }
    }

    /**
     * Whether Plex lists every file of the item away from the folders it left, or null where it did
     * not answer or holds no such item, which a line says.
     *
     * @param list<string> $from
     */
    private function moved(Connection $connection, string $baseUrl, string $ratingKey, array $from): ?bool
    {
        $read = $this->plex->getMetadata($baseUrl, $connection->apiKey, (int) $ratingKey)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return null;
        }
        $item = $read->getValue();
        if ($item === null) {
            $this->logger->info(sprintf(
                '%s no longer holds item %s, which it adds again with every file it reads, so it was not sent a metadata refresh of it.',
                LogText::name($connection->name),
                $ratingKey,
            ), LogCategory::forClass(self::class));

            return null;
        }
        $files = self::files($item);
        if (Cast::toString($item['type'] ?? '') !== 'movie') {
            $files = [];
            for ($start = 0; ; $start += self::LEAVES_PER_PAGE) {
                $page = $this->plex->getAllLeaves($baseUrl, $connection->apiKey, (int) $ratingKey, $start, self::LEAVES_PER_PAGE)->log($this->resultHandler, __METHOD__);
                if ($page->isFailure()) {
                    return null;
                }
                foreach ($page->getValue()['items'] as $leaf) {
                    $files = [...$files, ...self::files($leaf)];
                }
                $total = $page->getValue()['total'] ?? null;
                if (count($page->getValue()['items']) < self::LEAVES_PER_PAGE || ($total !== null && $start + self::LEAVES_PER_PAGE >= $total)) {
                    break;
                }
            }
        }

        return $files !== [] && !array_any($files, static fn(string $file): bool => array_any(
            $from,
            static fn(string $folder): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix($file), PathNormalizer::toUnix(rtrim($folder, '/\\'))),
        ));
    }

    /**
     * The files of an item's parts.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function files(array $item): array
    {
        $files = [];
        foreach (Cast::toList($item['Media'] ?? null) as $media) {
            foreach (Cast::toList(Cast::toStringKeyedArray($media)['Part'] ?? null) as $part) {
                $file = Cast::toString(Cast::toStringKeyedArray($part)['file'] ?? '');
                if ($file !== '') {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }
}
