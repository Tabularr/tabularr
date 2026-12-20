<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Database\SqliteRunnerFactory;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;

/** Which live file an open page goes on with once the file it names was replaced. */
final class LiveFileFinderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsSubtitleLibrary;

    private const string LEFT = '2026-12-01 10:00:00';

    private string $root;
    private int $titleId;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('live-file');
        [$this->titleId] = $this->seedShow($this->libraryDatabase($this->root . '/db')->getDb(), 'A', $this->root);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testEveryFileOnTheWayIsNamedAndTheLiveOneIsLast(): void
    {
        $first = $this->file('a.avi', 1, DeleteReason::PROCESSED);
        $second = $this->file('a.mkv', 1, DeleteReason::PROCESSED);
        $live = $this->file('a [x].mkv', 1);
        $this->event($first, $second);
        $this->event($second, $live);

        self::assertSame([$second, $live], $this->currentOf($first));
        self::assertSame([], $this->currentOf($live), 'A live file was not replaced.');
        self::assertSame([], $this->currentOf(999));
    }

    /** A scan writes no event for a file that changed at its path, so the path links the two rows. */
    public function testAFileThatChangedAtItsPathIsTheNewRowOfThePath(): void
    {
        $first = $this->file('a.mkv', 1, DeleteReason::CHANGED);
        $live = $this->file('a.mkv', 1);

        self::assertSame([$live], $this->currentOf($first));
    }

    /** Sonarr and Radarr put an upgrade beside the old file and remove it, and no event links the two. */
    #[DataProvider('reasonsOfAnUpgrade')]
    public function testAnUpgradeIsTheOnlyVideoOfTheItemThatCameWhenTheOldOneLeft(string $reason): void
    {
        $first = $this->file('a 720p.mkv', 1, $reason);
        $this->file('a 1080p.en.srt', 1, createdAt: self::LEFT);
        $live = $this->file('a 1080p.mkv', 1, createdAt: self::LEFT);

        self::assertSame([$live], $this->currentOf($first));
    }

    /** @return iterable<string, array{string}> */
    public static function reasonsOfAnUpgrade(): iterable
    {
        yield 'moved to the trash by a cleanup after upgrades' => [DeleteReason::MEDIA_MANAGER_UPGRADED];
        yield 'deleted by the media manager' => [DeleteReason::MISSING];
    }

    public function testAVideoThatWasThereBeforeIsNoUpgrade(): void
    {
        $first = $this->file('a 720p.mkv', 1, DeleteReason::MISSING);
        $this->file('a 1080p.mkv', 1, createdAt: '2025-01-01 10:00:00');

        self::assertSame([], $this->currentOf($first));
    }

    public function testTwoVideosThatCameTogetherAnswerForNeither(): void
    {
        $first = $this->file('a 720p.mkv', 1, DeleteReason::MISSING);
        $this->file('a 1080p.mkv', 1, createdAt: self::LEFT);
        $this->file('a 2160p.mkv', 1, createdAt: self::LEFT);

        self::assertSame([], $this->currentOf($first));
    }

    #[DataProvider('reasonsWithNothingInPlace')]
    public function testNothingStandsInPlaceOfAFileThatEnded(string $reason): void
    {
        $first = $this->file('a.mkv', 1, $reason);
        $this->file('a pt1.mkv', 1, createdAt: self::LEFT);

        self::assertSame([], $this->currentOf($first));
    }

    /** @return iterable<string, array{string}> */
    public static function reasonsWithNothingInPlace(): iterable
    {
        yield 'moved to the trash' => [DeleteReason::TRASHED];
        yield 'moved to the trash with its folder' => [DeleteReason::FOLDER_TRASHED];
        yield 'split into parts' => [DeleteReason::CONSUMED];
        yield 'joined into another file' => [DeleteReason::JOINED];
    }

    /** Events that point at each other end the walk rather than hold the request. */
    public function testALoopOfEventsEnds(): void
    {
        $first = $this->file('a.mkv', 0, DeleteReason::PROCESSED);
        $second = $this->file('b.mkv', 0, DeleteReason::PROCESSED);
        $third = $this->file('c.mkv', 0, DeleteReason::PROCESSED);
        $this->event($first, $second);
        $this->event($second, $third);
        $this->event($third, $second);

        self::assertSame([], $this->currentOf($first));
    }

    /** @return list<int> */
    private function currentOf(int $id): array
    {
        $database = $this->openLibraryDatabase();
        $logger = new SpyLogger();
        $runners = new SqliteRunnerFactory();
        $found = new LiveFileFinder(new MediaFileRepository($database, $logger, $runners), new MediaFileEventRepository($database, $runners, $logger), $logger)->currentOf($id);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return array_column($found->getValue(), 'id');
    }

    private function file(string $name, int $item, ?string $reason = null, string $createdAt = '2026-01-01 10:00:00'): int
    {
        $db = $this->openLibraryDatabase()->getDb();
        if ($item > 0 && $db->querySingle('SELECT COUNT(*) FROM media_items WHERE id = ' . $item) === 0) {
            $this->insert($db, 'media_items', ['id' => $item, 'media_title_id' => $this->titleId, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
        }
        $id = $this->seedFile($db, $this->root . '/' . $name, $item > 0 ? $item : null, deletedAt: $reason === null ? null : self::LEFT);
        $set = $db->prepare('UPDATE media_files SET deleted_reason = :reason, created_at = :created WHERE id = :id');
        self::assertNotFalse($set);
        $set->bindValue(':reason', $reason);
        $set->bindValue(':created', $createdAt);
        $set->bindValue(':id', $id);
        $set->execute();

        return $id;
    }

    private function event(int $from, int $to): void
    {
        $this->insert($this->openLibraryDatabase()->getDb(), 'media_file_events', ['media_file_id' => $from, 'new_media_file_id' => $to, 'task_key' => 'x', 'kind' => 'evaluated', 'created_at' => self::LEFT]);
    }
}
