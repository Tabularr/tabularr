<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Exceptions;

use App\Core\Exceptions\AbstractException;
use App\Core\Exceptions\CommandException;
use App\Core\Exceptions\DatabaseException;
use App\Core\Exceptions\FileNotFoundException;
use App\Core\Exceptions\InvalidArgumentException;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The base every exception in `src/Core/Exceptions` extends, and the level rule it applies.
 *
 * It had no mirrored test, so `src/Core/Exceptions` came back from an Infection run as "no
 * mirrored test file found". The refusal that keeps a run pointed at unmapped code from
 * reporting a clean sweep off zero covered mutants (trap 12's shape). Three targets carried
 * that note; this file and its sibling for `src/Core/Traits` are two of them.
 *
 * `LoggerThrowableTest` next door exercises the class through the LOGGER, which is where it
 * is consumed. What that cannot pin is the constructor's own rule, because it only ever
 * hands in levels the vocabulary already contains.
 */
final class AbstractExceptionTest extends TestCase
{
    /**
     *  The validation is gated on a logger being supplied, and that is the whole shape of
     * the constructor: no logger means the caller is not asking for this to be logged at a
     * level, so the level is not read at all.
     */
    public function testWithoutALoggerTheLevelIsErrorWhateverWasAskedFor(): void
    {
        $exception = new class ('boom', null, 'warning') extends AbstractException {};

        self::assertSame('error', $exception->getLogLevel());
    }

    public function testWithALoggerAKnownLevelIsKept(): void
    {
        $exception = new class ('boom', self::logger(), 'warning') extends AbstractException {};

        self::assertSame('warning', $exception->getLogLevel());
    }

    /**
     * The vocabulary is lower-case and a caller writing `Warning` means the same thing.
     * Without the fold, the `tryFrom()` misses and a warning is filed as an error.
     */
    #[DataProvider('spellings')]
    public function testTheLevelIsMatchedCaseInsensitively(string $given, string $expected): void
    {
        $exception = new class ('boom', self::logger(), $given) extends AbstractException {};

        self::assertSame($expected, $exception->getLogLevel());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function spellings(): iterable
    {
        yield 'upper case' => ['WARNING', 'warning'];
        yield 'mixed case' => ['Notice', 'notice'];
        yield 'already lower case' => ['debug', 'debug'];
        yield 'the echo level, which is not a PSR one' => ['ECHO', 'echo'];
    }

    /**
     * An unknown level falls back rather than throwing: the exception being constructed is
     * already the report of something going wrong, and failing to build it would replace a
     * useful message with a `ValueError` about the level.
     */
    #[DataProvider('unknownLevels')]
    public function testAnUnknownLevelFallsBackToError(string $given): void
    {
        $exception = new class ('boom', self::logger(), $given) extends AbstractException {};

        self::assertSame('error', $exception->getLogLevel());
    }

    /** @return iterable<string, array{0: string}> */
    public static function unknownLevels(): iterable
    {
        yield 'a level from another vocabulary' => ['critical'];
        yield 'a typo' => ['warnign'];
        yield 'nothing at all' => [''];
        yield 'a level with whitespace, which is not trimmed' => [' warning'];
    }

    public function testTheDefaultLevelIsError(): void
    {
        $exception = new class ('boom', self::logger()) extends AbstractException {};

        self::assertSame('error', $exception->getLogLevel());
    }

    public function testTheContextIsHandedBackAsItWasGiven(): void
    {
        $context = ['path' => 'C:/x/y.mkv', 'exit' => 1, 'nested' => ['a' => null]];
        $exception = new class ('boom', null, 'error', $context) extends AbstractException {};

        self::assertSame($context, $exception->getContext());
    }

    public function testTheContextDefaultsToEmpty(): void
    {
        $exception = new class ('boom') extends AbstractException {};

        self::assertSame([], $exception->getContext());
    }

    /**
     * Zero, which is what `\Exception` means by "no code". A default of 1 would put a
     * number in every trace and every log line that says nothing, and would read as an
     * exit status to anyone who found it there.
     */
    public function testTheCodeDefaultsToZeroAndThereIsNoPreviousByDefault(): void
    {
        $exception = new class ('boom') extends AbstractException {};

        self::assertSame(0, $exception->getCode());
        self::assertNull($exception->getPrevious());
    }

    /** The message, code and previous have to reach `\Exception` or the trace is useless. */
    public function testMessageCodeAndPreviousReachTheBaseException(): void
    {
        $previous = new \RuntimeException('the real cause');
        $exception = new class ('wrapper', null, 'error', [], 42, $previous) extends AbstractException {};

        self::assertSame('wrapper', $exception->getMessage());
        self::assertSame(42, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }

    /**
     * Each of the four is a routing key, not a behavior: `LoggerFactory` registers a
     * per-class detail file against it, so what matters is that it IS one of these classes
     * and that it still carries the base's contract.
     *
     * @param class-string<AbstractException> $class
     */
    #[DataProvider('subclasses')]
    public function testEverySubclassIsAnAbstractExceptionAndKeepsItsContract(string $class): void
    {
        $exception = new $class('boom', self::logger(), 'notice', ['k' => 'v']);

        self::assertInstanceOf(AbstractException::class, $exception);
        self::assertInstanceOf(\Exception::class, $exception);
        self::assertSame('notice', $exception->getLogLevel());
        self::assertSame(['k' => 'v'], $exception->getContext());
        self::assertSame('boom', $exception->getMessage());
    }

    /** @return iterable<string, array{0: class-string<AbstractException>}> */
    public static function subclasses(): iterable
    {
        yield 'command' => [CommandException::class];
        yield 'database' => [DatabaseException::class];
        yield 'file not found' => [FileNotFoundException::class];
        yield 'invalid argument' => [InvalidArgumentException::class];
    }

    /**
     * Four SIBLINGS, each extending the base directly.
     *
     * The routing is by class. `LoggerFactory` registers a detail file against each. So
     * one of them quietly becoming a subclass of another would send both to the same file
     * with nothing to say so. Asserted through reflection rather than `instanceof`, which
     * a static analyzer folds to a constant before the test ever runs.
     */
    public function testEverySubclassExtendsTheBaseDirectlyRatherThanEachOther(): void
    {
        foreach (array_column(iterator_to_array(self::subclasses()), 0) as $class) {
            $parent = (new \ReflectionClass($class))->getParentClass();

            self::assertNotFalse($parent, $class . ' has no parent');
            self::assertSame(AbstractException::class, $parent->getName(), $class . ' has moved');
        }
    }

    /**
     * `App\Core\Exceptions\InvalidArgumentException` is NOT the SPL one. A `catch
     * (\InvalidArgumentException)` anywhere in the app does not catch it today, and would
     * start to if this class were ever rebased onto the SPL one. Silently changing which
     * handler runs.
     */
    public function testTheInvalidArgumentExceptionIsThisAppsAndNotTheSplOne(): void
    {
        $ancestors = class_parents(InvalidArgumentException::class);

        self::assertNotFalse($ancestors);
        self::assertArrayNotHasKey(\InvalidArgumentException::class, $ancestors);
        self::assertArrayHasKey(AbstractException::class, $ancestors);
    }

    /**
     * A stub, not a spy: this class does not log anything itself. The logger is only the
     * flag that says "somebody intends to log this", and the constructor reads nothing off
     * it, which is exactly the shape the first case above pins.
     */
    private static function logger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
