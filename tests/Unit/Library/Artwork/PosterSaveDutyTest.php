<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Library\Artwork\PosterSaveDuty;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitlePosterSaver;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins how the background runner works the posters a scan owes. */
final class PosterSaveDutyTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $directory;
    private PosterSavesOwed $owed;
    private SettableMonotonicClock $clock;

    /** @var list<list<int>> the titles of each call to the saver */
    private array $saved = [];

    /** How many titles each call to the saver reaches before it is out of time. */
    private int $reachesAtOnce = PHP_INT_MAX;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('poster-saves');
        $this->owed = new PosterSavesOwed($this->directory);
        $this->clock = new SettableMonotonicClock();
    }

    public function testItSavesTheNewestTitlesFirstAndDeletesTheFileOnceEveryPosterIsSaved(): void
    {
        $this->owe([3, 40, 12]);
        $duty = $this->duty();

        self::assertNotFailed($duty->tick());

        self::assertSame([[40, 12, 3]], $this->saved);
        self::assertSame([], glob($this->directory . '/*') ?: []);
        self::assertFalse($duty->hasBacklog());
    }

    public function testAPassOutOfTimeLeavesTheRestForTheNextPassAndTheFileUntilThen(): void
    {
        $this->reachesAtOnce = 2;
        $this->owe([1, 2, 3]);
        $duty = $this->duty();

        self::assertNotFailed($duty->tick());
        self::assertTrue($duty->hasBacklog());
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertCount(1, glob($this->directory . '/*.ledger') ?: []);

        self::assertNotFailed($duty->tick());
        self::assertSame([[3, 2, 1], [1]], $this->saved);
        self::assertFalse($duty->hasBacklog());
        self::assertSame([], glob($this->directory . '/*') ?: []);
    }

    public function testAFileJustWrittenWaitsForTheNextLook(): void
    {
        $this->owed->owe([5]);
        $duty = $this->duty();

        self::assertNotFailed($duty->tick());
        self::assertSame([], $this->saved);
        self::assertGreaterThan(0, $duty->secondsUntilNextTick());

        $this->settleFiles();
        $this->clock->advance(20);
        self::assertNotFailed($duty->tick());
        self::assertSame([[5]], $this->saved);
    }

    public function testAnotherRunnerSavesWhatAStoppedOneLeft(): void
    {
        $this->reachesAtOnce = 1;
        $this->owe([7, 8]);
        $first = $this->duty();
        self::assertNotFailed($first->tick());
        $first->shutdown();

        $this->reachesAtOnce = PHP_INT_MAX;
        self::assertNotFailed($this->duty()->tick());

        self::assertSame([[8, 7], [8, 7]], $this->saved);
        self::assertSame([], glob($this->directory . '/*') ?: []);
    }

    /** @param list<int> $titles */
    private function owe(array $titles): void
    {
        $this->owed->owe($titles);
        $this->settleFiles();
    }

    /** Ages every file past the moment a writer may still hold it. */
    private function settleFiles(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            touch($file, time() - 60);
        }
    }

    private function duty(): PosterSaveDuty
    {
        $saver = self::createStub(TitlePosterSaver::class);
        $saver->method('save')->willReturnCallback(function (array $titles, \Closure $outOfTime): array {
            $this->saved[] = array_values(array_map(static fn(mixed $id): int => is_int($id) ? $id : 0, $titles));
            self::assertFalse($outOfTime());

            return array_slice($titles, 0, $this->reachesAtOnce);
        });

        return new PosterSaveDuty($this->owed, $saver, $this->clock);
    }
}
