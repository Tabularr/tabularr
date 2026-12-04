<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Events\EventRepository;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\EventsPruner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * `runtime.events` retention. The class had no test at all, so. With
 * `--only-covering-test-cases`. It produced no mutants either and read as
 * perfectly held (the denominator effect, trap 13 in
 * docs/TESTING.md "Mutation testing traps").
 *
 * What is worth pinning is the disable switch. `events.retention_days < 1` means
 * "keep everything", and it is the only thing standing between a user who set 0
 * and a DELETE with a cutoff of today: `pruneOlderThan(0)` is not "prune
 * nothing", it is "prune everything older than now".
 */
final class EventsPrunerTest extends TestCase
{
    #[DataProvider('disablingValues')]
    public function testRetentionOffMeansTheRepositoryIsNeverAsked(int $days): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects($this->never())->method('pruneOlderThan');

        $result = $this->pruner($repository, $days)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertStringContainsString('disabled', (string) $result->getMessage());
    }

    /** @return iterable<string, array{int}> */
    public static function disablingValues(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-7];
    }

    /** One day is the smallest retention that still prunes; it must not read as "off". */
    public function testOneDayStillPrunes(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects($this->once())
            ->method('pruneOlderThan')
            ->with(1)
            ->willReturn(Result::successWithInt(4));

        $result = $this->pruner($repository, 1)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(4, $result->getValue());
    }

    public function testTheDeletedCountIsCarriedBack(): void
    {
        $repository = self::createStub(EventRepository::class);
        $repository->method('pruneOlderThan')->willReturn(Result::successWithInt(37));

        $logger = new SpyLogger();
        $result = $this->pruner($repository, 30, $logger)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(37, $result->getValue());
        self::assertSame(
            ['Pruned 37 events older than 30 days.'],
            $this->infoLines($logger),
        );
    }

    /** A pass that found nothing to delete says nothing. This runs on a schedule. */
    public function testAPassThatDeletedNothingIsSilent(): void
    {
        $repository = self::createStub(EventRepository::class);
        $repository->method('pruneOlderThan')->willReturn(Result::successWithInt(0));

        $logger = new SpyLogger();
        $result = $this->pruner($repository, 30, $logger)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertSame([], $this->infoLines($logger));
    }

    /** A failed prune is handed up, not swallowed into a "pruned 0" success. */
    public function testARepositoryFailurePropagates(): void
    {
        $repository = self::createStub(EventRepository::class);
        $repository->method('pruneOlderThan')->willReturn(Result::databaseFailure('events delete failed'));

        $result = $this->pruner($repository, 30)->run();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('events delete failed', (string) $result->getMessage());
    }

    private function pruner(EventRepository $repository, int $days, ?SpyLogger $logger = null): EventsPruner
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(
            static fn(string $key): int => $key === 'events.retention_days' ? $days : 0,
        );

        $logger ??= new SpyLogger();

        return new EventsPruner($repository, $config, $logger, new ResultHandler($logger));
    }

    /** @return list<string> */
    private function infoLines(SpyLogger $logger): array
    {
        $lines = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'EventsPruner' && is_string($entry['message'])) {
                $lines[] = $entry['message'];
            }
        }
        return $lines;
    }
}
