<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitleAgeRepository;
use App\Library\Artwork\TitlePosterSaver;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\SavePostersSystemTask;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\RunOptionsFactory;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;

/**
 * Save Posters saves the posters of the titles a scan owed, newest first, while the artwork cache has
 * free room, and those of the newest titles also after that, for which it drops older images. Its
 * result says how many it saved, what it dropped, and why it stopped.
 */
final class SavePostersSystemTaskTest extends ArtworkTest
{
    private ArtworkCacheStore $store;

    private PosterSavesOwed $owed;

    private string $folder;

    /** @var list<string> */
    private array $lines = [];

    private bool $cancel = false;

    /** The run's deadline, or null for one with no time limit. */
    private ?TaskDeadline $deadline = null;

    /** @var \Closure(int): bool whether a library scan runs at each look */
    private \Closure $scanning;

    /** @var list<int> the titles that were added after every title of the test, so none of its titles is one of the newest */
    private array $newer = [];

    private int $cacheLimit = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES;

    /** @var array<string, ConnectionOutage> */
    private array $outages = [];

    /** @var (\Closure(string): array{float, float})|null */
    private ?\Closure $diskRoom = null;

    private FixedBackgroundRoom $memory;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memory = new FixedBackgroundRoom();
        $this->scanning = static fn(int $look): bool => false;
        $this->store = $this->newStore();
        $this->folder = $this->root . '/owed';
        $this->owed = new PosterSavesOwed($this->folder);
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg(7), 'image/jpeg');
    }

    public function testItSavesEachOwedPosterNewestFirstAndSaysHowMany(): void
    {
        $this->titles(1, 12);
        $this->owe(range(1, 12));

        $outcome = $this->runTask();

        self::assertSame('', $outcome->message);
        self::assertSame('12 posters saved.', $outcome->terminalMessage());
        self::assertTrue($outcome->notable);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame(['Looking for the titles whose poster is not saved yet.', 'Saving the posters that are not saved yet.'], $this->lines);
        self::assertStringEndsWith('/poster-12.jpg', $this->requests[0] ?? '');
        self::assertStringEndsWith('/poster-1.jpg', $this->requests[11] ?? '');
        self::assertSame([], $this->files(), 'Every owed title is done with.');

        $this->owe(range(1, 12));
        $again = $this->runTask();
        self::assertSame('', $again->message);
        self::assertSame('No changes needed.', $again->terminalMessage());
        self::assertFalse($again->notable);
        self::assertCount(12, $this->requests, 'A saved poster is not fetched again.');
    }

    /** For titles that are not among the newest it stops where no room is free, drops no picture, and owes them no more. */
    public function testItStopsForOlderTitlesWhenNoRoomIsFreeAndDropsNoPicture(): void
    {
        $this->newer = range(1000 + SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES, 1001);
        $this->titles(1, 6);
        $this->owe(range(1, 6));
        $this->store->storeImage('viewed', new CoverImage(str_repeat('v', 5_000), 'image/jpeg'));
        $one = strlen(TinyImages::jpeg(7));
        // Room for two posters: what is left for the third no longer counts as free room.
        $this->cacheLimit = (int) ceil(($this->bytes() + 2 * $one - 1 + SettingsRegistry::SAVE_POSTERS_FREE_ROOM_BYTES) / 0.9);

        $outcome = $this->runTask();

        self::assertSame(NameMark::fromStars('*Save Posters* stopped because the space Tabularr keeps for artwork is full, which then keeps pictures only for the 1,000 newest titles. The rest load when a page first shows them.'), $outcome->message);
        self::assertSame('2 of 6 posters saved.', $outcome->count?->sentence());
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame([6, 5], $this->saved());
        self::assertNotNull($this->store->read('viewed'), 'Saving drops no picture.');
        self::assertSame([], $this->files(), 'The titles left over start no further run.');

        $this->owe([4]);
        $full = $this->runTask();
        self::assertSame(NameMark::of('Save Posters') . ' stopped because the space Tabularr keeps for artwork is full, which then keeps pictures only for the 1,000 newest titles. The one left loads when a page first shows it.', $full->message);
        self::assertFalse($full->notable);
        self::assertSame([6, 5], $this->saved());
    }

    /**
     * The poster of one of the newest titles is saved in a full cache. The posters nobody opened go
     * first, the oldest title's first, then the picture looked at longest ago, and never the poster
     * of another of the newest titles.
     */
    public function testANewTitlesPosterIsSavedInAFullCache(): void
    {
        $always = SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES;
        $one = TinyImages::jpeg(7);
        $key = static fn(int $title): string => MetadataProviderImageKeys::TITLE_PREFIX . $title . '_poster';
        // Titles 21 to 1020 are the newest. Nobody opened the posters of 3, 9, and 21.
        $this->newer = range(20 + $always, 41);
        foreach ([9, 3, 21] as $title) {
            $this->store->storeImage($key($title), new CoverImage($one, 'image/jpeg'), neverOpened: true);
        }
        foreach (['seen-today' => 0, 'seen-last-month' => 30, $key(22) => 60] as $name => $days) {
            $this->store->storeImage($name, new CoverImage($one, 'image/jpeg'));
            touch($this->root . '/cache/artwork/' . $name . '.cache', time(), time() - $days * 86_400);
        }
        $this->titles(10, 40);
        $this->owe([38, 39, 40, 10]);
        // Each dropped file is a little larger than the poster that takes its place, and the bytes left
        // over are no room for title 10.
        $this->cacheLimit = (int) floor($this->bytes() / 0.9);

        $outcome = $this->runTask();

        self::assertSame(NameMark::fromStars('To make room, Tabularr dropped 3 older pictures, which load again when a page shows them. *Save Posters* stopped because the space Tabularr keeps for artwork is full, which then keeps pictures only for the 1,000 newest titles. The one left loads when a page first shows it.'), $outcome->message);
        self::assertSame([40, 39, 38, 22, 21], $this->saved());
        self::assertNotNull($this->store->read('seen-today'));
        self::assertNull($this->store->read('seen-last-month'));
    }

    /** A cache that pages filled past the mark a trim leaves gives up the room of the new posters and no more. */
    public function testRoomIsMadeForTheNewPosterAlone(): void
    {
        $one = TinyImages::jpeg(7);
        for ($image = 1; $image <= 10; $image++) {
            $this->store->storeImage('seen-' . $image, new CoverImage($one, 'image/jpeg'));
        }
        $this->titles(1, 1);
        $this->owe([1]);
        $this->cacheLimit = (int) ceil(($this->bytes() - 5 * strlen($one)) / 0.9);

        self::assertSame('To make room, Tabularr dropped 1 older picture, which loads again when a page shows it. 1 poster saved.', $this->runTask()->terminalMessage());

        self::assertSame([1], $this->saved());
        self::assertCount(9, glob($this->root . '/cache/artwork/seen-*.cache') ?: []);
    }

    /** A picture a page showed after the room was counted is not dropped. */
    public function testAPictureOpenedMeanwhileStays(): void
    {
        $one = TinyImages::jpeg(7);
        $key = static fn(int $title): string => MetadataProviderImageKeys::TITLE_PREFIX . $title . '_poster';
        $this->newer = range(20 + SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES, 41);
        $this->store->storeImage($key(3), new CoverImage($one, 'image/jpeg'), neverOpened: true);
        $this->store->storeImage($key(9), new CoverImage($one, 'image/jpeg'), neverOpened: true);
        $this->titles(40, 40);
        $this->owe([40]);
        $this->cacheLimit = (int) floor($this->bytes() / 0.9);
        $this->response = function (string $url) use ($key, $one): array {
            $this->store->read($key(3));

            return self::http(200, $one, 'image/jpeg');
        };

        $this->runTask();

        self::assertSame([40, 3], $this->saved());
    }

    /** A source that gave no answer may hold the poster, so the run does not end as one without a problem. */
    public function testASourceThatDidNotAnswerIsAProblem(): void
    {
        $this->titles(1, 2);
        $this->owe([1, 2]);
        $this->response = static fn(string $url): array => str_contains($url, 'poster-2') ? self::http(503, '', 'text/plain') : self::http(200, TinyImages::jpeg(7), 'image/jpeg');

        $outcome = $this->runTask();

        self::assertSame('The poster that could not be fetched now loads when a page first shows it. 1 of 2 posters saved; 1 failed.', $outcome->terminalMessage());
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
    }

    /** A scan ends the run, which keeps its titles owed, so the next run goes on with the rest. */
    public function testALibraryScanEndsTheRunAndTheNextRunGoesOn(): void
    {
        $step = SettingsRegistry::SAVE_POSTERS_SCAN_LOOK;
        $this->titles(1, $step + 2);
        $this->owe(range(1, $step + 2));
        $this->scanning = static fn(int $look): bool => $look >= 3;

        $paused = $this->runTask();

        self::assertSame("Paused for a library scan. The next run goes on after the scan. {$step} of 27 posters saved.", $paused->terminalMessage());
        self::assertCount(1, $this->files());

        $this->scanning = static fn(int $look): bool => false;
        self::assertSame('2 posters saved.', $this->runTask()->terminalMessage());
        self::assertSame([], $this->files());
    }

    /** On a server whose memory holds one run, a run ends for another task and keeps its titles owed. */
    public function testAnotherTaskThatNeedsTheMemoryEndsTheRunAndTheNextRunGoesOn(): void
    {
        $step = SettingsRegistry::SAVE_POSTERS_SCAN_LOOK;
        $this->titles(1, $step + 2);
        $this->owe(range(1, $step + 2));
        $this->memory->endsAfter = 2;

        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room.' . " {$step} of 27 posters saved.", $this->runTask()->terminalMessage());
        self::assertCount(1, $this->files());

        $this->memory->endsAfter = -1;
        self::assertSame('2 posters saved.', $this->runTask()->terminalMessage());
        self::assertSame([], $this->files());
    }

    /** A run that must end before its first poster says so and owes its titles still. */
    public function testARunThatMustEndAtOnceKeepsItsTitlesOwed(): void
    {
        $this->titles(1, 2);
        $this->owe([1, 2]);
        $this->memory->endsAfter = 0;

        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room.', $this->runTask()->terminalMessage());
        self::assertCount(1, $this->files());
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled with a line that says how many
     * posters it saved, and keeps the rest owed, so the next run goes on with them.
     */
    public function testATimeLimitEndsTheRunAsCanceledAndKeepsTheRestOwed(): void
    {
        $step = SettingsRegistry::SAVE_POSTERS_SCAN_LOOK;
        $this->titles(1, $step + 2);
        $this->owe(range(1, $step + 2));
        $clock = new SettableMonotonicClock();
        $this->deadline = new TaskDeadline($clock);
        $this->deadline->beginSystemRun(1800);
        $this->scanning = static function (int $look) use ($clock): bool {
            if ($look >= 2) {
                $clock->advance(1800);
            }

            return false;
        };

        $stopped = $this->execute();

        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        $outcome = $stopped->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars("*Save Posters* stopped at its time limit of 30 minutes after it saved {$step} posters, and the next run goes on from there."), $outcome->terminalMessage());
        self::assertCount(1, $this->files());

        $this->deadline = null;
        $this->scanning = static fn(int $look): bool => false;
        self::assertSame('2 posters saved.', $this->runTask()->terminalMessage());
    }

    /** A run a person stops owes its titles no more, so nothing starts again for them. */
    public function testAStoppedRunOwesItsTitlesNoMore(): void
    {
        $this->titles(1, 2);
        $this->owe([1, 2]);
        $this->cancel = true;

        self::assertTrue($this->execute()->isNoOp());

        self::assertSame([], $this->requests);
        self::assertSame([], $this->files());
    }

    /** A connection that leaves several requests in a row unanswered is asked no more, and the result names it. */
    public function testAConnectionThatDoesNotAnswerIsGivenUp(): void
    {
        $most = SettingsRegistry::SAVE_POSTERS_UNANSWERED_MAX;
        $this->titles(1, $most + 3);
        $this->owe(range(1, $most + 3));
        $this->response = static fn(string $url): array => self::http(503, '', 'text/plain');

        $outcome = $this->runTask();

        self::assertCount($most, $this->requests);
        self::assertStringStartsWith('TMDB could not be read, so its pictures load when a page first shows them. ', $outcome->message);
        self::assertStringEndsWith(' 8 posters failed.', $outcome->terminalMessage());
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertSame([], $this->files());
    }

    /**
     * A media manager that answers nothing before the monitor finds it down is what the run waits
     * for, and one that answered any request, or answered with an error, is a problem of the run.
     * A metadata provider's pictures come from another host than the one the monitor asks, so a run
     * never waits for a provider.
     */
    public function testARunWaitsForAMediaManagerThatGaveNoAnswer(): void
    {
        $this->titles(1, 2);
        $this->link('sonarr');
        $silent = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];
        $run = function (bool $sonarrFails, array $failure): ?\App\Connections\Registry\OnlyConnectionOutages {
            $this->store->deleteKeysUnder(['']);
            $this->owe([1, 2]);
            /** @var array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} $failure */
            $this->response = static fn(string $url): array => str_contains($url, 'sonarr.test') === $sonarrFails ? $failure : self::http(200, TinyImages::jpeg(7), 'image/jpeg');

            return $this->runTask()->onlyOutages();
        };

        self::assertSame(['connection_1'], array_column($run(true, $silent)->waiting ?? [], 'id'));
        self::assertNull($run(true, self::http(503, '', 'text/plain')), 'It answered with an error.');
        self::assertNull($run(false, $silent), 'The pictures of the provider come from another host.');
    }

    /**
     * A media manager the connection monitor holds unavailable is sent no request. A metadata provider
     * it holds so, as one that refuses the key, still gives its posters, which need no key.
     */
    public function testAMediaManagerTheMonitorHoldsUnavailableIsNotAsked(): void
    {
        $this->titles(1, 2);
        $this->link('sonarr');
        $this->owe([1, 2]);
        $this->outages = ['tmdb' => new ConnectionOutage('2026-12-14 10:00:00', ''), 'connection_1' => new ConnectionOutage('2026-12-14 10:00:00', '')];

        $outcome = $this->runTask();

        self::assertSame(['https://image.tmdb.org/t/p/w500/poster-2.jpg'], $this->requests);
        self::assertStringStartsWith('connection_1 was left out, so its pictures load when a page first shows them, because it has been unavailable since ', $outcome->message);
        self::assertStringEndsWith(' 1 of 2 posters saved; 1 failed.', $outcome->terminalMessage());
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertSame([], $outcome->onlyOutages()?->waiting, 'Status names connection_1 already, so the run waits for nothing.');
    }

    /** A nearly full disk keeps no new picture, so the run stops rather than fetch every poster for nothing. */
    public function testANearlyFullDiskStopsTheRun(): void
    {
        $this->titles(1, 3);
        $this->owe([1, 2, 3]);
        $this->diskRoom = static fn(string $directory): array => [1.0, 1_000_000_000_000.0];
        $this->store = $this->newStore();

        $outcome = $this->runTask();

        self::assertCount(1, $this->requests);
        self::assertSame(NameMark::fromStars('*Save Posters* stopped because the disk that holds the data of Tabularr is nearly full. The rest load when a page first shows them.'), $outcome->message);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
    }

    private function newStore(): ArtworkCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);

        return new ArtworkCacheStore($config, $this->logger, $this->diskRoom);
    }

    /** Titles TMDB gives a poster for. */
    private function titles(int $from, int $to): void
    {
        foreach (range($from, $to) as $id) {
            self::assertTrue($this->db->exec("INSERT INTO media_titles VALUES ({$id}, '/movies/{$id}', 'movie')"));
            self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES ({$id}, 5, '/poster-{$id}.jpg', NULL, NULL, 1, '2026-11-13 12:00:00')"));
        }
    }

    /** @param list<int> $titles */
    private function owe(array $titles): void
    {
        $this->owed->owe($titles, false);
        foreach ($this->files() as $file) {
            touch($file, time() - 60);
        }
        clearstatcache();
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->folder . '/*.ledger') ?: [];
    }

    /** @return list<int> the titles whose TMDB poster the cache holds, newest first */
    private function saved(): array
    {
        return array_values(array_filter(range(50, 1), fn(int $id): bool => $this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . $id . '_poster') !== null));
    }

    private function bytes(): int
    {
        clearstatcache();

        return array_sum(array_map(filesize(...), glob($this->root . '/cache/artwork/*.cache') ?: []));
    }

    private function runTask(): SystemTaskOutcome
    {
        $ran = $this->execute();
        SystemTaskLines::assertLeavesTheCountToTheBar($ran);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome;
    }

    /** @return Result<mixed> */
    private function execute(): Result
    {
        $this->lines = [];
        $look = 0;
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(function () use (&$look): Result {
            $look++;

            return Result::successWithBool(($this->scanning)($look));
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });
        $reporter->method('isCancelRequested')->willReturnCallback(fn(): bool => $this->cancel);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(string $key): ?Connection => $this->connections[$key] ?? null);
        $factory = new SqliteRunnerFactory();
        $ages = self::createStub(TitleAgeRepository::class);
        $ages->method('newestFirst')->willReturn(Result::successWithArray([...$this->newer, ...range(40, 1)]));
        $task = new SavePostersSystemTask(
            $this->owed,
            new TitlePosterSaver($this->facts, new CachedTitleArtwork($this->logger, $this->resolver, $this->store)),
            $ages,
            $this->store,
            new ConnectionRepository($this->main, $factory, $this->logger, new MediaServerSweepRepository($this->main, $factory, $this->logger), new ConnectionDataClearRepository($this->main, $this->logger, $factory)),
            $registry,
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $this->outages),
            $scans,
            $this->memory,
            $this->deadline ?? new TaskDeadline(new SettableMonotonicClock()),
            RunOptionsFactory::with(),
            $this->results,
            $this->cacheLimit,
        );

        $checked = $task->execute(new TaskExecutionContext(7, TaskKeys::of(SavePostersSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }
}
