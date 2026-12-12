<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Health\OutsideLibraryFilesHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * The Status row for live files recorded in folders that belong to no library.
 *
 * The query is proven in `OrphanedFileScopeTest`. This covers the row: quiet at zero and on a
 * failed read, a count that reads as a sentence, the cap it asks for, and the link to the purge.
 */
final class OutsideLibraryFilesHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testFilesOutsideEveryLibraryRaiseAWarningLinkingToThePurge(): void
    {
        $issues = $this->check(Result::successWithInt(1041))->issues();

        self::assertCount(1, $issues);
        self::assertSame(OutsideLibraryFilesHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Files recorded outside every library', $issues[0]->title);
        self::assertStringStartsWith('1,041 files are recorded in folders that belong to no library', $issues[0]->message);
        self::assertStringContainsString('Purge Orphaned Files', $issues[0]->message);
        self::assertStringContainsString('older records of deleted files', $issues[0]->message);
        self::assertSame('/settings/database#maintenance', $issues[0]->actionUrl);
        self::assertFalse($issues[0]->dismissable);
    }

    public function testOneFileReadsAsOne(): void
    {
        $issues = $this->check(Result::successWithInt(1))->issues();

        self::assertStringStartsWith('1 file is recorded', $issues[0]->message);
    }

    /** The count stops one past the limit, so reaching it reads as more than the limit. */
    public function testACountPastTheLimitReadsAsMoreThanTheLimit(): void
    {
        $limit = SettingsRegistry::OUTSIDE_LIBRARY_HEALTH_COUNT_LIMIT;

        $atLimit = $this->check(Result::successWithInt($limit), $limit + 1)->issues();
        $pastLimit = $this->check(Result::successWithInt($limit + 1), $limit + 1)->issues();

        self::assertStringStartsWith(number_format($limit) . ' files are', $atLimit[0]->message);
        self::assertStringStartsWith('More than ' . number_format($limit) . ' files are', $pastLimit[0]->message);
    }

    public function testNothingOutsideEveryLibraryRaisesNothing(): void
    {
        self::assertSame([], $this->check(Result::successWithInt(0))->issues());
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAFailedCountSaysTheFilesWereNotChecked(): void
    {
        self::assertNotChecked($this->check(Result::databaseFailure('locked'))->issues(), OutsideLibraryFilesHealthCheck::KEY);
    }

    /** @param Result<int> $count */
    private function check(Result $count, ?int $expectedLimit = null): OutsideLibraryFilesHealthCheck
    {
        $repository = $this->createMock(MediaFileRemovalRepository::class);
        $repository->expects(self::once())
            ->method('countLiveOrphanedFiles')
            ->with($expectedLimit ?? SettingsRegistry::OUTSIDE_LIBRARY_HEALTH_COUNT_LIMIT + 1)
            ->willReturn($count);

        return new OutsideLibraryFilesHealthCheck(
            $repository,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
