<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;

final class ResultHandlerTest extends TestCase
{
    // ---------------------------------------------------------------
    //  log(). Already handled results are skipped
    // ---------------------------------------------------------------

    public function testLogSkipsAlreadyHandledResult(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('log');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('something broke');
        $result->markHandled();

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Empty-message Success/NoOp is intentional silence (no log)
    // ---------------------------------------------------------------

    public function testLogSkipsEmptyMessageSuccess(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('log');

        $handler = new ResultHandler($logger);
        $result = Result::success('   ');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogSkipsEmptyMessageNoOp(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('log');

        $handler = new ResultHandler($logger);
        $result = Result::noOp('   ');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Empty-message Failure still logs a synthesized line
    // ---------------------------------------------------------------

    public function testLogEmptyMessageFailureSynthesizesLine(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // runtime_failure is the subtype value on a runtimeFailure Result.
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'runtime_failure with no message', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('   ');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogEmptyMessageGenericFailureSynthesizesLine(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // A generic failure() carries no subtype → 'failure with no message'.
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'failure with no message', null, 'Svc::run', null);

        $handler = new ResultHandler($logger);
        // Deliberately the generic failure() to exercise the null-subtype branch.
        /** @phpstan-ignore result.genericFailure */
        $result = Result::failure('');

        $handler->log($result, 'Svc::run');

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Failure status → error level
    // ---------------------------------------------------------------

    public function testLogFailureUsesErrorLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'something broke', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('something broke');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Success status → info level
    // ---------------------------------------------------------------

    public function testLogSuccessUsesInfoLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'operation completed', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::success('operation completed');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). NoOp status defaults to 'info' log level (constructor default)
    // ---------------------------------------------------------------

    public function testLogNoOpUsesDefaultInfoLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'nothing to do', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::noOp('nothing to do');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Explicit logLevel overrides status-based default
    // ---------------------------------------------------------------

    public function testLogUsesExplicitLogLevelForFailure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Warning, 'recoverable issue', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('recoverable issue', LogLevel::Warning);

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogUsesExplicitLogLevelForSuccess(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Debug, 'verbose detail', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::success('verbose detail', LogLevel::Debug);

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogDispatchesNoticeLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // The new Notice level (CODING_STANDARDS 4xx severity) routes to notice().
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Notice, 'client sent a malformed request', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::success('client sent a malformed request', LogLevel::Notice);

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Context prepended at DEBUG min level
    // ---------------------------------------------------------------

    public function testLogPrependsContextAtDebugLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'something broke', null, 'MyService::run', 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('something broke');

        $handler->log($result, 'MyService::run');

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Context prepended at ANY level (not just DEBUG)
    // ---------------------------------------------------------------

    public function testLogPrependsContextAboveDebugLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'something broke', null, 'MyService::run', 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('something broke');

        $handler->log($result, 'MyService::run');

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Null/empty context never prepends
    // ---------------------------------------------------------------

    public function testLogDoesNotPrependNullContext(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'something broke', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);

        // null context should not prepend an empty bracket
        $handler->log(Result::runtimeFailure('something broke'), null);

    }

    public function testLogDoesNotPrependEmptyContext(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'something broke', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);

        // empty string context should not prepend
        $handler->log(Result::runtimeFailure('something broke'), '');
    }

    // ---------------------------------------------------------------
    //  log(). Triggers markHandled() via the Result model
    // ---------------------------------------------------------------

    public function testLogMarksResultAsHandled(): void
    {
        $logger = self::createStub(LoggerInterface::class);

        $handler = new ResultHandler($logger);
        $result = Result::success('done');

        self::assertFalse($result->isHandled());
        $handler->log($result);
        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). Result::log() convenience method delegates
    // ---------------------------------------------------------------

    public function testResultLogMethodDelegatesToHandler(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'chain works', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::success('chain works');

        // Result::log() delegates to ResultHandler::log()
        $returned = $result->log($handler);

        self::assertTrue($result->isHandled());
        self::assertSame($result, $returned); // fluent: returns $this
    }

    public function testResultLogMethodWithContext(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'chain with context', null, 'Chain::call', null);

        $handler = new ResultHandler($logger);
        Result::success('chain with context')->log($handler, 'Chain::call');
    }

    // ---------------------------------------------------------------
    //  log(). Subtype failures log at the factory's 'error' default
    // ---------------------------------------------------------------

    public function testLogDatabaseFailureUsesErrorLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'db error', null, null, 'DatabaseFailure');

        $handler = new ResultHandler($logger);
        $result = Result::databaseFailure('db error');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogCommandFailureUsesErrorLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'cmd failed', null, null, 'CommandFailure');

        $handler = new ResultHandler($logger);
        $result = Result::commandFailure('cmd failed');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogInvalidArgumentFailureUsesNoticeLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Notice, 'bad arg', null, null, 'InvalidArgumentFailure');

        $handler = new ResultHandler($logger);
        $result = Result::invalidArgumentFailure('bad arg');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). NoOp subtypes log at the factory's 'info' default
    // ---------------------------------------------------------------

    public function testLogFileInUseNoOpUsesDefaultInfoLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'file locked', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::fileInUseNoOp('file locked');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogDryRunNoOpUsesDefaultInfoLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'dry run', null, null, null);

        $handler = new ResultHandler($logger);
        $result = Result::dryRunNoOp('dry run');

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    // ---------------------------------------------------------------
    //  log(). WithCause() folds the cause chain into the log line
    // ---------------------------------------------------------------

    public function testLogAppendsSingleCause(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'Failed to save metadata. | cause: disk write failed', null, null, 'DatabaseFailure');

        $handler = new ResultHandler($logger);
        $cause = Result::fileSystemFailure('disk write failed');
        $result = Result::databaseFailure('Failed to save metadata.')->withCause($cause);

        $handler->log($result);

        self::assertTrue($result->isHandled());
        self::assertTrue($cause->isHandled());
    }

    public function testLogAppendsNestedCauseChainInOrder(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'outer | cause: middle | cause: inner', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $inner = Result::runtimeFailure('inner');
        $middle = Result::runtimeFailure('middle')->withCause($inner);
        $result = Result::runtimeFailure('outer')->withCause($middle);

        $handler->log($result);

        self::assertTrue($inner->isHandled());
        self::assertTrue($middle->isHandled());
    }

    public function testLogSkipsEmptyCauseMessageButMarksItHandled(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // Empty-message cause contributes no text but is still marked handled.
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'outer', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $cause = Result::success('   '); // empty-message, non-failure. No text to fold
        $result = Result::runtimeFailure('outer')->withCause($cause);

        $handler->log($result);

        self::assertTrue($cause->isHandled());
    }

    public function testLogAppendsAlreadyHandledCause(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'outer | cause: inner', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $cause = Result::runtimeFailure('inner');
        $cause->markHandled(); // pre-logged elsewhere
        $result = Result::runtimeFailure('outer')->withCause($cause);

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogCauseChainDepthCapHoldsOnCycle(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // Self-referencing cause: the depth cap (5) stops the walk, and the repeated text is
        // written once.
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'loop', null, null, 'RuntimeFailure');

        $handler = new ResultHandler($logger);
        $result = Result::runtimeFailure('loop');
        $result = $result->withCause($result);

        $handler->log($result);

        self::assertTrue($result->isHandled());
    }

    public function testLogPassesCategoryFromResult(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Error, 'disk full', 'RuntimeDatabase', null, 'DatabaseFailure');

        $handler = new ResultHandler($logger);
        $handler->log(Result::databaseFailure('disk full')->withCategory('RuntimeDatabase'));
    }

    public function testLogPassesTheCategoryThroughToTheLogger(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Info, 'plex_main done.', 'PlexSyncService', null, null);

        $handler = new ResultHandler($logger);
        $handler->log(Result::success('plex_main done.')->withCategory('PlexSyncService'));
    }

    /**
     * An empty origin is no origin. It reaches the log sink and the `job_logs` row as a
     * column of its own; blank rather than null there is a value that renders as an
     * origin, sorts as one and filters as one.
     */
    public function testAnEmptyOriginIsRecordedAsNoOriginAtAll(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(
                self::anything(),
                self::anything(),
                self::anything(),
                self::isNull(),
                self::anything(),
            );

        $handler = new ResultHandler($logger);
        $handler->log(Result::runtimeFailure('broke'), '');
    }
}
