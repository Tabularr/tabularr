<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\LoginAttemptPruner;
use App\Auth\LoginAttemptRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Step 4 of the recurring maintenance task.
 *
 * Thin, but it owns one decision worth pinning: the retention window comes from the
 * registry constant, not from a number typed into this class.
 */
#[AllowMockObjectsWithoutExpectations]
final class LoginAttemptPrunerTest extends TestCase
{
    private LoginAttemptRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(LoginAttemptRepository::class);
    }

    private function pruner(): LoginAttemptPruner
    {
        return new LoginAttemptPruner(
            $this->repository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    public function testItPrunesUsingTheRegistryRetentionWindow(): void
    {
        $this->repository->expects($this->once())
            ->method('pruneOlderThan')
            ->with(SettingsRegistry::LOGIN_ATTEMPT_RETENTION_DAYS)
            ->willReturn(Result::successWithInt(7));

        $result = $this->pruner()->prune();

        self::assertTrue($result->isSuccess());
        self::assertSame(7, $result->getValue());
    }

    /** Nothing to delete is a normal outcome, not a failure and not a log line. */
    public function testPruningNothingSucceedsQuietly(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');
        $logger->expects($this->never())->method('debug');
        $this->repository->method('pruneOlderThan')->willReturn(Result::successWithInt(0));

        $pruner = new LoginAttemptPruner($this->repository, self::createStub(ResultHandler::class), $logger);
        $result = $pruner->prune();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testADeletionIsReported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with('Pruned 12 login attempt(s) older than 30 days.');
        $this->repository->method('pruneOlderThan')->willReturn(Result::successWithInt(12));

        $result = (new LoginAttemptPruner($this->repository, self::createStub(ResultHandler::class), $logger))->prune();

        self::assertTrue($result->isSuccess());
    }

    /**
     * A failing prune must surface as a failure. The maintenance runner names each
     * failed step in its terminal message, and a swallowed error would make the task
     * report success while the table grew forever.
     */
    public function testARepositoryFailurePropagates(): void
    {
        $this->repository->method('pruneOlderThan')->willReturn(Result::databaseFailure('locked'));

        self::assertTrue($this->pruner()->prune()->isFailure());
    }
}
