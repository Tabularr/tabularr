<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Models;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Models\SkipReason;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Result model. The central return type used across all operations.
 */
final class ResultTest extends TestCase
{
    public function testAnArgumentRefusalCarriesATypedReasonWithoutUsingItsMessage(): void
    {
        $reason = ResultSubtype::InvalidArgumentFailure;
        $result = Result::invalidArgumentFailure('A changed explanation.', reason: $reason);
        self::assertTrue($result->isFailure());
        self::assertSame($reason, $result->getFailureReason());
        self::assertSame('A changed explanation.', $result->getMessage());
        self::assertNull(Result::invalidArgumentFailure('No specific reason.')->getFailureReason());
        self::assertNull(Result::success()->getFailureReason());
    }

    public function testARefusedValueIsANoticeUnlessItsCallerSaysOtherwise(): void
    {
        self::assertSame(LogLevel::Notice, Result::invalidArgumentFailure('The name is taken.')->getLogLevel());
        self::assertSame(LogLevel::Warning, Result::invalidArgumentFailure('The schedule names no path.', LogLevel::Warning)->getLogLevel());
    }

    public function testAnAnsweredRefusalDropsToNoticeAndARealFailureKeepsItsLevel(): void
    {
        self::assertSame(LogLevel::Notice, Result::invalidArgumentFailure('Not a path.', LogLevel::Warning)->asAnswer()->getLogLevel());
        self::assertSame(LogLevel::Notice, Result::invalidArgumentFailure('Not a path.', LogLevel::Error)->asAnswer()->getLogLevel());
        self::assertSame(LogLevel::Debug, Result::invalidArgumentFailure('Not a path.', LogLevel::Debug)->asAnswer()->getLogLevel());
        self::assertSame(LogLevel::Error, Result::databaseFailure('database is locked')->asAnswer()->getLogLevel());
        self::assertSame(LogLevel::Error, Result::runtimeFailure('It stopped.')->asAnswer()->getLogLevel());
    }

    // -------------------------------------------------------------------------
    // Status classification
    // -------------------------------------------------------------------------

    public function testSuccessIsSuccess(): void
    {
        $r = Result::success();
        $this->assertTrue($r->isSuccess());
        $this->assertFalse($r->isFailure());
        $this->assertFalse($r->isNoOp());
    }

    public function testNoOpIsNoOp(): void
    {
        $r = Result::noOp();
        $this->assertTrue($r->isNoOp());
        $this->assertFalse($r->isSuccess());
        $this->assertFalse($r->isFailure());
    }

    public function testFailureIsFailure(): void
    {
        $r = Result::runtimeFailure('runtime failed');
        $this->assertTrue($r->isFailure());
        $this->assertFalse($r->isSuccess());
        $this->assertFalse($r->isNoOp());
    }

    public function testIsFailureOrNoOpForFailure(): void
    {
        $this->assertTrue(Result::runtimeFailure('runtime failed')->isFailureOrNoOp());
    }

    public function testIsFailureOrNoOpForNoOp(): void
    {
        $this->assertTrue(Result::noOp()->isFailureOrNoOp());
    }

    public function testIsFailureOrNoOpFalseForSuccess(): void
    {
        $this->assertFalse(Result::success()->isFailureOrNoOp());
    }

    // -------------------------------------------------------------------------
    // Failure subtypes. Each factory method sets the right subtype flag
    // -------------------------------------------------------------------------

    public function testCommandFailureSubtype(): void
    {
        $r = Result::commandFailure('oops');
        $this->assertTrue($r->isFailure());
        $this->assertTrue($r->isCommandFailure());
        $this->assertFalse($r->isDatabaseFailure());
    }

    public function testDatabaseFailureSubtype(): void
    {
        $r = Result::databaseFailure('db failed');
        $this->assertTrue($r->isDatabaseFailure());
    }

    public function testFileNotFoundFailureSubtype(): void
    {
        $r = Result::fileNotFoundFailure('file not found');
        $this->assertTrue($r->isFileNotFoundFailure());
    }

    public function testFileSizeFailureSubtype(): void
    {
        $r = Result::fileSizeFailure('bad file size');
        $this->assertTrue($r->isFileSizeFailure());
    }

    public function testFileSystemFailureSubtype(): void
    {
        $r = Result::fileSystemFailure('filesystem error');
        $this->assertTrue($r->isFileSystemFailure());
    }

    public function testInvalidArgumentFailureSubtype(): void
    {
        $r = Result::invalidArgumentFailure('bad argument');
        $this->assertTrue($r->isInvalidArgumentFailure());
    }

    public function testInvalidFileExtensionFailureSubtype(): void
    {
        $r = Result::invalidFileExtensionFailure('bad extension');
        $this->assertTrue($r->isInvalidFileExtensionFailure());
    }

    public function testInvalidJsonFailureSubtype(): void
    {
        $r = Result::invalidJsonFailure('bad json');
        $this->assertTrue($r->isInvalidJsonFailure());
    }

    public function testInvalidMetadataFailureSubtype(): void
    {
        $r = Result::invalidMetadataFailure('bad metadata');
        $this->assertTrue($r->isInvalidMetadataFailure());
    }

    public function testLogicFailureSubtype(): void
    {
        $r = Result::logicFailure('logic error');
        $this->assertTrue($r->isLogicFailure());
    }

    public function testParsingFailureSubtype(): void
    {
        $r = Result::parsingFailure('parse error');
        $this->assertTrue($r->isParsingFailure());
    }

    public function testRuntimeFailureSubtype(): void
    {
        $r = Result::runtimeFailure('runtime error');
        $this->assertTrue($r->isRuntimeFailure());
    }

    public function testUnexpectedValueFailureSubtype(): void
    {
        $r = Result::unexpectedValueFailure('unexpected value');
        $this->assertTrue($r->isUnexpectedValueFailure());
    }

    // -------------------------------------------------------------------------
    // NoOp subtypes
    // -------------------------------------------------------------------------

    public function testDryRunNoOpIsNoOp(): void
    {
        $r = Result::dryRunNoOp('dry');
        $this->assertTrue($r->isNoOp());
    }

    public function testFileInUseNoOpIsNoOp(): void
    {
        $r = Result::fileInUseNoOp('locked');
        $this->assertTrue($r->isNoOp());
    }

    // -------------------------------------------------------------------------
    // getMessage
    // -------------------------------------------------------------------------

    public function testMessageIsPreserved(): void
    {
        /** @phpstan-ignore result.notChecked */
        $r = Result::success('everything went fine');
        $this->assertSame('everything went fine', $r->getMessage());
    }

    public function testEmptyMessageByDefault(): void
    {
        // Success/NoOp messages are optional; failures require a message.
        $this->assertSame('', Result::success()->getMessage());
        $this->assertSame('', Result::noOp()->getMessage());
    }

    public function testNullableObjectSuccessCarriesAConcreteObjectOrNull(): void
    {
        $object = new \stdClass();
        $present = Result::successWithNullableObject($object, \stdClass::class);
        self::assertTrue($present->isSuccess());
        self::assertSame($object, $present->getValue());

        $absent = Result::successWithNullableObject(null, \stdClass::class);
        self::assertTrue($absent->isSuccess());
        self::assertNull($absent->getValue());
    }

    public function testNullableObjectFactoryRejectsAMismatchedTypeAsAResultFailure(): void
    {
        $result = Result::successWithNullableObject(new \stdClass(), SubtitleTrackCollection::class);
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    // -------------------------------------------------------------------------
    // Primitive payload factories
    // -------------------------------------------------------------------------

    public function testSuccessWithBool(): void
    {
        $r = Result::successWithBool(true);
        $this->assertTrue($r->isSuccess());
        $this->assertTrue($r->getValue());
    }

    public function testSuccessWithString(): void
    {
        $r = Result::successWithString('hello');
        $this->assertTrue($r->isSuccess());
        $this->assertSame('hello', $r->getValue());
    }

    public function testSuccessWithInt(): void
    {
        $r = Result::successWithInt(42);
        $this->assertTrue($r->isSuccess());
        $this->assertSame(42, $r->getValue());
    }

    public function testSuccessWithFloat(): void
    {
        $r = Result::successWithFloat(3.14);
        $this->assertTrue($r->isSuccess());
        $this->assertEqualsWithDelta(3.14, $r->getValue(), 0.001);
    }

    public function testSuccessWithArray(): void
    {
        $r = Result::successWithArray(['a' => 1]);
        $this->assertTrue($r->isSuccess());
        $this->assertSame(['a' => 1], $r->getValue());
    }

    // -------------------------------------------------------------------------
    // Object payload factory
    // -------------------------------------------------------------------------

    public function testSuccessWithSubtitleTrackCollection(): void
    {
        $col = new SubtitleTrackCollection([]);
        $r = Result::successWithObject($col, '');
        $this->assertTrue($r->isSuccess());
        $this->assertSame($col, $r->getValue());
    }

    // -------------------------------------------------------------------------
    // log() returns self (fluent)
    // -------------------------------------------------------------------------

    /**
     * A failure that wraps a refusal a run expects, at any depth, is logged at Info, because the file
     * is skipped on purpose, while a failure that wraps any other failure keeps its own level.
     */
    public function testAFailureThatWrapsASkipIsLoggedAtInfo(): void
    {
        $refusal = Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil".', LogLevel::Info, SkipsTheFile::Refused);
        $wrapped = Result::commandFailure('Track edit failed')->withCause($refusal);
        $twice = Result::commandFailure('Could not remove the audio tracks', LogLevel::Warning)->withCause($wrapped);
        $other = Result::commandFailure('Could not remove the audio tracks')->withCause(Result::commandFailure('FFmpeg exited with code 1'));
        $quiet = Result::commandFailure('Asked by a dry run', LogLevel::Debug)->withCause($refusal);

        self::assertTrue($wrapped->isFailure() && $twice->isFailure() && $other->isFailure() && $quiet->isFailure());
        self::assertSame(LogLevel::Info, $wrapped->getLogLevel());
        self::assertSame(LogLevel::Info, $twice->getLogLevel());
        self::assertSame(LogLevel::Error, $other->getLogLevel());
        self::assertSame(LogLevel::Debug, $quiet->getLogLevel());
    }

    public function testLogReturnsSelf(): void
    {
        $handler = self::createStub(\App\Core\Utils\ResultHandler::class);
        $r = Result::success('msg');
        $this->assertSame($r, $r->log($handler));
    }

    // -------------------------------------------------------------------------
    // getValue() misuse tripwire
    // -------------------------------------------------------------------------

    public function testGetValueTriggersWarningOnFailureUnwrap(): void
    {
        $captured = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            $captured[] = $errstr;
            return true;
        }, E_USER_WARNING);
        try {
            // Deliberately unguarded unwrap of a failure. The point of this test.
            $this->intFailure()->getValue();
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('getValue() called on a failure', $captured[0]);
    }

    public function testGetValueDoesNotWarnOnSuccessOrNoOpUnwrap(): void
    {
        $captured = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            $captured[] = $errstr;
            return true;
        }, E_USER_WARNING);
        try {
            Result::success('ok')->getValue();
            Result::successWithInt(42)->getValue();
            $this->intNoOp()->getValue();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $captured);
    }

    /**
     * Failure typed as Result<int> so the receiver isn't Result<never> (whose
     * getValue() returns never and would poison control-flow analysis).
     *
     * @return Result<int>
     */
    private function intFailure(): Result
    {
        return Result::runtimeFailure('boom');
    }

    /** @return Result<int> */
    private function intNoOp(): Result
    {
        return Result::noOp('nothing');
    }
}

/** A reason a run skips a file on purpose, for {@see ResultTest::testAFailureThatWrapsASkipIsLoggedAtInfo()}. */
enum SkipsTheFile implements SkipReason
{
    case Refused;
}
