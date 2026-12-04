<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\Reader;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/** Fixture for ReaderMessageMustBeUsedRule. A method whose name starts with "raw" is flagged. */
final class ReaderMessageMustBeUsedFixture
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /** @param Result<mixed> $result */
    public function rawAnswer(Result $result): string
    {
        return 'Could not load. ' . $result->getMessage();
    }

    /** @param Result<mixed> $result */
    public function rawInAnotherFailure(Result $result): mixed
    {
        return Result::runtimeFailure($result->getMessage());
    }

    /** @param Result<mixed> $result */
    public function readerAnswer(Result $result): string
    {
        return ReaderMessage::of($result);
    }

    /** @param Result<mixed> $result */
    public function logged(Result $result): void
    {
        $this->logger->notice('failed: ' . $result->getMessage());
    }

    /** @param Result<mixed> $result */
    public function keptInADatabaseFailure(Result $result): mixed
    {
        return Result::databaseFailure('list: ' . $result->getMessage())->withFailureReason(MessageAudience::Reader);
    }

    public function exceptionText(\RuntimeException $e): string
    {
        return $e->getMessage();
    }
}

namespace Tests\PHPStan\data\Elsewhere;

use App\Core\Models\Result;

final class NotReaderFacing
{
    /** @param Result<mixed> $result */
    public function text(Result $result): string
    {
        return $result->getMessage();
    }
}
