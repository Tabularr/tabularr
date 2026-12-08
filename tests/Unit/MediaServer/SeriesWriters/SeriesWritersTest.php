<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\SeriesWriters;

use App\Core\Models\Result;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriterClaim;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Two runs that want one series, against real claims and the real schema. */
#[CoversClass(SeriesWriters::class)]
#[CoversClass(SeriesWriterClaim::class)]
#[CoversClass(SeriesTwins::class)]
final class SeriesWritersTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string SHOW = '/tv/Some Show';

    private string $directory;

    /** @var list<list<string>> */
    private array $askedFree = [];

    /** @var Result<null>|null */
    private ?Result $owed = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->createTemporaryDirectory('writers') . '/series-writers';
    }

    public function testASeriesHasOneWriterAndTheOtherIsToldWho(): void
    {
        $first = $this->claim(SeriesWriters::SET_EPISODE_ORDER, [self::SHOW]);
        $second = $this->writers()->claim(SeriesWriters::RENAME, ['/tv/Another', self::SHOW]);

        self::assertTrue($second->isRuntimeFailure());
        self::assertSame('Set Episode Order in Media Servers is working on it. Run this again when that has ended.', $second->getMessage());
        $this->claim(SeriesWriters::RENAME, ['/tv/Another'])->release();

        $first->release();
        $this->claim(SeriesWriters::RENAME, [self::SHOW])->release();
        self::assertSame([], glob($this->directory . '/*.claim*'), 'A claim that is given up leaves no file.');
    }

    public function testAClaimTakesOneSeriesAfterAnother(): void
    {
        $opened = $this->writers()->open(SeriesWriters::RENAME);
        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        $claim = $opened->getValue();
        self::assertTrue($this->writers()->take($claim, [self::SHOW])->isSuccess());
        self::assertTrue($this->writers()->take($claim, ['/tv/Another'])->isSuccess());
        self::assertTrue($this->writers()->take($claim, [self::SHOW])->isSuccess(), 'It has the series already.');

        self::assertSame('Rename Files to Episode Order is working on it. Run this again when that has ended.', $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, ['/tv/Another'])->getMessage());
        $claim->release();
    }

    /** A folder whose name begins with another's is another series. */
    public function testOnlyTheSameSeriesIsTaken(): void
    {
        $first = $this->claim(SeriesWriters::RENAME, ['/tv/Some Show 2']);

        $this->claim(SeriesWriters::SET_EPISODE_ORDER, [self::SHOW])->release();
        $first->release();
    }

    /** A run that was killed left its file, and nobody holds its lock. */
    public function testTheClaimOfARunThatIsGoneIsTakenAway(): void
    {
        mkdir($this->directory, 0o777, true);
        $left = $this->directory . '/1-dead.claim';
        file_put_contents($left, json_encode(['Set Episode Order in Plex']) . "\n" . json_encode([self::SHOW], JSON_UNESCAPED_SLASHES) . "\n");
        touch($left . SeriesWriters::LOCK);

        $this->claim(SeriesWriters::RENAME, [self::SHOW])->release();
        self::assertFileDoesNotExist($left);
        self::assertFileDoesNotExist($left . SeriesWriters::LOCK);
    }

    public function testAShowInTwoLibrariesIsOneSeries(): void
    {
        $now = '2026-11-24 12:00:00';
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-1', 'Plex', 'plex'), (3, 'plex-2', 'Plex 2', 'plex')");
        foreach ([1 => '/tv/Some Show', 2 => '/tv4k/Some Show', 3 => '/tv/Another'] as $id => $path) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Show', '{$path}', 'series', '{$now}', '{$now}')");
        }
        foreach ([[1, 2, 'plex://show/a'], [2, 2, 'plex://show/a'], [3, 2, 'plex://show/b'], [3, 3, 'plex://show/a']] as $index => [$title, $connection, $guid]) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES ({$title}, {$connection}, 'plex', '90{$index}', '{$guid}', '{$now}', '{$now}')");
        }

        self::assertEqualsCanonicalizing(['/tv/Some Show', '/tv4k/Some Show'], $this->twins()->with(['/tv/Some Show'])->getValue());
        self::assertEqualsCanonicalizing(['/tv/Another'], $this->twins()->with(['/tv/Another'])->getValue(), 'Another server shares no marks.');
        self::assertSame(['/tv/Unknown'], $this->twins()->with(['/tv/Unknown'])->getValue());

        $first = $this->claim(SeriesWriters::SET_EPISODE_ORDER, ['/tv4k/Some Show']);
        self::assertTrue($this->writers()->claim(SeriesWriters::RENAME, ['/tv/Some Show'])->isRuntimeFailure());
        $first->release();
    }

    public function testASeriesWhoseHistoryIsPutBackIsNotTaken(): void
    {
        $this->owed = Result::runtimeFailure('Another run changes Some Show.');

        $claimed = $this->writers()->claim(SeriesWriters::WRITE_PLEXMATCH, [self::SHOW]);

        self::assertTrue($claimed->isRuntimeFailure());
        self::assertSame('Another run changes Some Show.', $claimed->getMessage());
        self::assertSame([[self::SHOW]], $this->askedFree);
        self::assertSame([], glob($this->directory . '/*.claim*'));
    }

    public function testNoNoteIsNoClaim(): void
    {
        file_put_contents($this->directory, 'a file where the folder would be');

        self::assertSame('The data folder took no note of the series, so nothing was changed.', $this->writers()->claim(SeriesWriters::RENAME, [self::SHOW])->getMessage());
    }

    /** @param list<string> $titlePaths */
    private function claim(string $task, array $titlePaths): SeriesWriterClaim
    {
        $claimed = $this->writers()->claim($task, $titlePaths);
        self::assertTrue($claimed->isSuccess(), $claimed->getMessage());

        return $claimed->getValue();
    }

    private function twins(): SeriesTwins
    {
        return new SeriesTwins($this->main, $this->logger, $this->factory);
    }

    private function writers(): SeriesWriters
    {
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturnCallback(function (array $titlePaths): Result {
            $this->askedFree[] = array_values(array_filter($titlePaths, is_string(...)));

            return $this->owed ?? Result::success();
        });

        return new SeriesWriters($this->directory, $this->twins(), $putBack);
    }
}
