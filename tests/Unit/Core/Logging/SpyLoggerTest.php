<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see SpyLogger}. The in-memory {@see LoggerInterface} double that stands in
 * for the real logger across hundreds of tests in this suite.
 *
 * This file used to be called `LoggerInterfaceTest`, which promised coverage of the
 * production interface but exercised only the double, and only three of its eight
 * methods (`info`, `warning`, `logThrowable`). The name is now honest, and the drift
 * guard below supplies the part that genuinely belongs to the interface: because every
 * consumer test asserts through this double, a SpyLogger that silently stops matching
 * `LoggerInterface` would corrupt those assertions rather than fail loudly here.
 */
final class SpyLoggerTest extends TestCase
{
    //  Interface conformance: the drift guard

    public function testSpyLoggerImplementsTheProductionInterface(): void
    {
        self::assertInstanceOf(LoggerInterface::class, new SpyLogger());
    }

    public function testEveryInterfaceMethodIsRecordedByTheDouble(): void
    {
        $declared = array_map(
            static fn($m): string => $m->getName(),
            (new ReflectionClass(LoggerInterface::class))->getMethods(),
        );
        sort($declared);

        // If LoggerInterface grows a method, PHP forces SpyLogger to implement it. But
        // an implementation that quietly discards the call would leave consumer tests
        // asserting against a logger that records nothing. Pin the recorded surface.
        $recorded = ['debug', 'detail', 'echo', 'error', 'info', 'log', 'notice', 'verbose', 'warning'];
        $expected = array_values(array_diff($declared, ['logThrowable']));
        sort($expected);

        self::assertSame(
            $recorded,
            $expected,
            'LoggerInterface changed. Add the new level to SpyLogger::$entries and to the '
            . 'levelProvider below, or consumer tests will silently stop observing it.',
        );
    }

    public function testEveryLevelMethodAcceptsTheStringOrArrayUnion(): void
    {
        $reflection = new ReflectionClass(SpyLogger::class);
        foreach (['echo', 'debug', 'verbose', 'info', 'notice', 'warning', 'error'] as $method) {
            $param = $reflection->getMethod($method)->getParameters()[0];
            $type = $param->getType();
            self::assertNotInstanceOf(
                ReflectionNamedType::class,
                $type,
                "SpyLogger::$method() must keep the string|array union from LoggerInterface.",
            );
        }
    }

    //  Recording behavior, level by level

    /** @return iterable<string, array{string, LogLevel}> */
    public static function levelProvider(): iterable
    {
        yield 'echo' => ['echo', LogLevel::Echo];
        yield 'debug' => ['debug', LogLevel::Debug];
        yield 'verbose' => ['verbose', LogLevel::Verbose];
        yield 'info' => ['info', LogLevel::Info];
        yield 'notice' => ['notice', LogLevel::Notice];
        yield 'warning' => ['warning', LogLevel::Warning];
        yield 'error' => ['error', LogLevel::Error];
        yield 'detail' => ['detail', LogLevel::Debug];
    }

    #[DataProvider('levelProvider')]
    public function testEachLevelMethodRecordsUnderItsOwnLevel(string $method, LogLevel $level): void
    {
        $spy = new SpyLogger();
        $spy->{$method}('a message');

        self::assertSame(['a message'], $spy->messagesAt($level));
        self::assertCount(1, $spy->entries);
        self::assertSame($level, $spy->entries[0]['level']);
    }

    #[DataProvider('levelProvider')]
    public function testALevelDoesNotLeakIntoAnyOtherLevel(string $method, LogLevel $level): void
    {
        $spy = new SpyLogger();
        $spy->{$method}('only here');

        foreach (self::levelProvider() as [, $other]) {
            if ($other === $level) {
                continue;
            }
            self::assertSame([], $spy->messagesAt($other), "Leaked into {$other->name}.");
        }
    }

    public function testMessagesAreReturnedInCallOrder(): void
    {
        $spy = new SpyLogger();

        $spy->info('first');
        $spy->warning('careful');
        $spy->info('second');

        self::assertSame(['first', 'second'], $spy->messagesAt(LogLevel::Info));
        self::assertSame(['careful'], $spy->messagesAt(LogLevel::Warning));
    }

    //  The array form, and the filter that hides it

    public function testArrayMessagesAreRecordedInEntries(): void
    {
        $spy = new SpyLogger();
        $spy->info(['line one', 'line two']);

        self::assertCount(1, $spy->entries);
        self::assertSame(['line one', 'line two'], $spy->entries[0]['message']);
    }

    public function testMessagesAtReportsOnlyStringMessages(): void
    {
        // Documented behavior of messagesAt(): array-form messages are skipped. A test
        // asserting through messagesAt() alone therefore cannot see a multi-line log
        // call at all. Read ->entries when that matters.
        $spy = new SpyLogger();
        $spy->info(['multi', 'line']);
        $spy->info('plain');

        self::assertSame(['plain'], $spy->messagesAt(LogLevel::Info));
        self::assertCount(2, $spy->entries);
    }

    //  Throwables

    public function testThrowablesAreCapturedSeparatelyFromMessages(): void
    {
        $spy = new SpyLogger();
        $e = new \RuntimeException('boom');

        $spy->logThrowable($e);

        self::assertSame([$e], $spy->throwables);
        self::assertSame([], $spy->entries, 'A throwable is not a level entry.');
    }

    public function testThrowablesAccumulateInOrderRegardlessOfLogToMain(): void
    {
        $spy = new SpyLogger();
        $first = new \RuntimeException('first');
        $second = new \LogicException('second');

        $spy->logThrowable($first, true);
        $spy->logThrowable($second, false);

        self::assertSame([$first, $second], $spy->throwables);
    }

    public function testAFreshSpyRecordsNothing(): void
    {
        $spy = new SpyLogger();

        self::assertSame([], $spy->entries);
        self::assertSame([], $spy->throwables);
        self::assertSame([], $spy->messagesAt(LogLevel::Info));
    }
}
