<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Notify;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Notify\PlexTitleRefreshAfterMove;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * A moved title whose folder kept its time gets one metadata refresh of its own item, sent only once
 * Plex lists every file of it away from the folder it left, because a refresh sent before the
 * library scan has moved the files reads the title at its old folder.
 */
#[CoversClass(PlexTitleRefreshAfterMove::class)]
final class PlexTitleRefreshAfterMoveTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private SpyLogger $logger;

    /** @var list<string> each request, in order */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->logger = new SpyLogger();
    }

    public function testAMovieIsRefreshedOnceItsFileIsAwayFromTheFolderItLeft(): void
    {
        $answers = ['/data/Movies/Old/a.mkv', '/data/Movies/Old/a.mkv', '/data/Movies/New/a.mkv'];
        $this->refresher(movie: function () use (&$answers): array {
            return ['type' => 'movie', 'Media' => [['Part' => [['file' => array_shift($answers)]]]]];
        })->refresh(self::connection(), 'http://plex', '41', ['/data/Movies/Old']);

        self::assertSame(['read 41', 'read 41', 'read 41', 'refresh 41'], $this->asked);
    }

    /** A show waits for every episode, read page by page, so one left behind in the old folder holds it. */
    public function testAShowIsRefreshedOnceEveryEpisodeIsAwayFromTheFolderItLeft(): void
    {
        $reads = 0;
        $this->refresher(
            movie: static fn(): array => ['type' => 'show'],
            leaves: function (int $start) use (&$reads): array {
                $reads++;
                $folder = $reads < 3 ? '/data/TV/Old' : '/data/TV/New';
                $items = $start === 0
                    ? array_map(static fn(int $n): array => ['Media' => [['Part' => [['file' => '/data/TV/New/Season 01/e' . $n . '.mkv']]]]], range(1, 500))
                    : [['Media' => [['Part' => [['file' => $folder . '/Season 02/e1.mkv']]]]]];

                return ['items' => $items, 'total' => 501];
            },
        )->refresh(self::connection(), 'http://plex', '50', ['/data/TV/Old']);

        self::assertSame(['read 50', 'leaves 50 0', 'leaves 50 500', 'read 50', 'leaves 50 0', 'leaves 50 500', 'refresh 50'], $this->asked);
    }

    public function testATitlePlexHasNotMovedAfterAMinuteIsNamedAndNotRefreshed(): void
    {
        $this->refresher(movie: static fn(): array => ['type' => 'movie', 'Media' => [['Part' => [['file' => '/data/Movies/Old/a.mkv']]]]])
            ->refresh(self::connection(), 'http://plex', '41', ['/data/Movies/Old']);

        self::assertNotContains('refresh 41', $this->asked);
        self::assertCount(PlexTitleRefreshAfterMove::WAIT_SECONDS + 1, $this->asked);
        self::assertSame(
            ['Plex still lists item 41 at /data/Movies/Old and listed no moved title at its new folder for 60 seconds, so it was not sent a metadata refresh of it, and the subtitle files beside its moved videos answer 404 until Plex refreshes that title.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * Titles that wait one after another share one wait, so a run that moved 40 titles Plex never
     * lists at their new folders waits one minute in all, where each title waited a minute of its
     * own, 40 minutes, and each is still named in a warning.
     */
    public function testTheWaitsOfManyTitlesDoNotAddUp(): void
    {
        $refresher = $this->refresher(movie: static fn(): array => ['type' => 'movie', 'Media' => [['Part' => [['file' => '/data/Movies/Old/a.mkv']]]]]);
        $began = $this->clock->now();

        foreach (range(1, 40) as $key) {
            $refresher->refresh(self::connection(), 'http://plex', (string) $key, ['/data/Movies/Old']);
        }

        self::assertLessThanOrEqual(PlexTitleRefreshAfterMove::WAIT_SECONDS + 1, $this->clock->now() - $began);
        self::assertSame([], array_values(array_filter($this->asked, static fn(string $ask): bool => str_starts_with($ask, 'refresh'))));
        self::assertCount(40, $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A title Plex lists at its new folder starts the wait again, so a Plex that is slow but goes on
     * listing the moved titles has each of them refreshed, however long it takes in all.
     */
    public function testATitlePlexListsStartsTheWaitAgain(): void
    {
        // Plex lists title N at its new folder 50 seconds after the run's wait began for N - 1.
        $listedAt = static fn(int $key): float => 50.0 * $key;
        $refresher = $this->refresher(movie: function (int $key) use ($listedAt): array {
            $folder = $this->clock->now() >= $listedAt($key) ? '/data/Movies/New' : '/data/Movies/Old';

            return ['type' => 'movie', 'Media' => [['Part' => [['file' => $folder . '/a.mkv']]]]];
        });

        foreach (range(1, 4) as $key) {
            $refresher->refresh(self::connection(), 'http://plex', (string) $key, ['/data/Movies/Old']);
        }

        self::assertSame(['refresh 1', 'refresh 2', 'refresh 3', 'refresh 4'], array_values(array_filter($this->asked, static fn(string $ask): bool => str_starts_with($ask, 'refresh'))));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A move later than a minute after the last wait ended waits its own minute, as a later run's does. */
    public function testALaterMoveWaitsAgain(): void
    {
        $refresher = $this->refresher(movie: static fn(): array => ['type' => 'movie', 'Media' => [['Part' => [['file' => '/data/Movies/Old/a.mkv']]]]]);
        $refresher->refresh(self::connection(), 'http://plex', '1', ['/data/Movies/Old']);
        $this->clock->advance(PlexTitleRefreshAfterMove::WAIT_SECONDS + 1);
        $this->asked = [];

        $refresher->refresh(self::connection(), 'http://plex', '2', ['/data/Movies/Old']);

        self::assertCount(PlexTitleRefreshAfterMove::WAIT_SECONDS + 1, $this->asked);
    }

    /** An item Plex removed and added again under another rating key read every file anew. */
    public function testAnItemPlexNoLongerHoldsIsNotRefreshed(): void
    {
        $this->refresher(movie: static fn(): ?array => null)->refresh(self::connection(), 'http://plex', '41', ['/data/Movies/Old']);

        self::assertSame(['read 41'], $this->asked);
    }

    public function testAPlexThatDoesNotAnswerIsNotWaitedFor(): void
    {
        $this->refresher(movie: static fn(): Result => Result::runtimeFailure('Plex did not answer.'))->refresh(self::connection(), 'http://plex', '41', ['/data/Movies/Old']);

        self::assertSame(['read 41'], $this->asked);
    }

    /**
     * @param \Closure(int): (array<string, mixed>|Result<mixed>|null) $movie
     * @param (\Closure(int): array{items: list<array<string, mixed>>, total: int})|null $leaves
     */
    private function refresher(\Closure $movie, ?\Closure $leaves = null): PlexTitleRefreshAfterMove
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturnCallback(function (string $baseUrl, string $token, int $ratingKey) use ($movie): Result {
            $this->asked[] = 'read ' . $ratingKey;
            $answer = $movie($ratingKey);

            return $answer instanceof Result ? $answer : ($answer === null ? Result::success('item not found') : Result::successWithArray($answer));
        });
        $api->method('getAllLeaves')->willReturnCallback(function (string $baseUrl, string $token, int $ratingKey, int $start) use ($leaves): Result {
            $this->asked[] = 'leaves ' . $ratingKey . ' ' . $start;

            return Result::successWithArray(($leaves ?? static fn(): array => ['items' => [], 'total' => 0])($start) + ['section' => '2']);
        });
        $api->method('refreshItem')->willReturnCallback(function (string $baseUrl, string $token, string $ratingKey): Result {
            $this->asked[] = 'refresh ' . $ratingKey;

            return Result::successWithBool(true);
        });

        return new PlexTitleRefreshAfterMove($api, $this->clock, $this->logger, self::createStub(ResultHandler::class), function (int $microseconds): void {
            $this->clock->advance($microseconds / 1_000_000);
        });
    }

    private static function connection(): Connection
    {
        return new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'token', '');
    }
}
