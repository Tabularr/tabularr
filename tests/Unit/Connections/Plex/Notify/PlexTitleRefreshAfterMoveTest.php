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
            ['Plex still lists item 41 at /data/Movies/Old after 60 seconds, so it was not sent a metadata refresh of it, and the subtitle files beside its moved videos answer 404 until Plex refreshes that title.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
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
     * @param \Closure(): (array<string, mixed>|Result<mixed>|null) $movie
     * @param (\Closure(int): array{items: list<array<string, mixed>>, total: int})|null $leaves
     */
    private function refresher(\Closure $movie, ?\Closure $leaves = null): PlexTitleRefreshAfterMove
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getMetadata')->willReturnCallback(function (string $baseUrl, string $token, int $ratingKey) use ($movie): Result {
            $this->asked[] = 'read ' . $ratingKey;
            $answer = $movie();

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
