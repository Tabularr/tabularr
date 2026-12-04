<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Pipeline\Processors\ProvidesCommonServices;
use PHPUnit\Framework\TestCase;

/**
 * The three services every batch processor is wired with, and the one thing the trait is
 * careful about.
 *
 * `src/Core/Traits` came back from an Infection run as "no mirrored test file found". One of
 * three targets Infection refused to grade because nothing mapped to them. It is exercised
 * plenty through `AbstractBatchProcessor` and `AudioEmbedderProcessor`, but always as
 * scaffolding around whatever those tests are really about, so the trait's own rule was
 * never the subject of an assertion.
 *
 * That rule is in its docblock and is the reason it holds the OBJECT rather than a value:
 * processors are memoised by `ContainerTaskInstantiator` and one worker drains many jobs,
 * so latching `$this->dryRun = $runOptions->isDryRun()` in a constructor would freeze job
 * one's answer for the life of the process.
 */
final class ProvidesCommonServicesTest extends TestCase
{
    public function testInitStoresTheConfigAndLoggerItWasGiven(): void
    {
        $config = self::config();
        $logger = self::createStub(LoggerInterface::class);

        $subject = new ProvidesCommonServicesFixture();
        $subject->initCommonServices($config, $logger);

        self::assertSame($config, $subject->config());
        self::assertSame($logger, $subject->logger());
    }

    /**
     * The run options are not a constructor argument: they are taken off the config, so a
     * processor's signature. And every test that builds one. Stays as it was.
     */
    public function testTheRunOptionsAreTakenFromTheConfigRatherThanPassedIn(): void
    {
        $config = self::config();

        $subject = new ProvidesCommonServicesFixture();
        $subject->initCommonServices($config, self::createStub(LoggerInterface::class));

        self::assertSame($config->runOptions(), $subject->runOptions());
    }

    /**
     *  The OBJECT, not a value read out of it.
     *
     * One worker drains many jobs and the processor is memoised, so a flag latched here
     * would answer for job one forever. Holding the object means a later `isDryRun()` sees
     * the run it is actually in, which is what this asserts by changing the options after
     * the wiring and reading the new answer through the trait.
     */
    public function testAFlagChangedAfterWiringIsVisibleThroughTheHeldOptions(): void
    {
        $config = self::config();
        $subject = new ProvidesCommonServicesFixture();
        $subject->initCommonServices($config, self::createStub(LoggerInterface::class));

        self::assertFalse($subject->runOptions()->isDryRun(), 'the run starts as a real one');

        $config->runOptions()->setScriptDefaults(['dry_run' => true]);

        self::assertTrue(
            $subject->runOptions()->isDryRun(),
            'a value latched at wiring time would still say false here',
        );
    }

    /** Re-wiring replaces all three, which is what a second job through the same instance does. */
    public function testWiringTwiceReplacesEveryService(): void
    {
        $first = self::config();
        $second = self::config();
        $firstLogger = self::createStub(LoggerInterface::class);
        $secondLogger = self::createStub(LoggerInterface::class);

        $subject = new ProvidesCommonServicesFixture();
        $subject->initCommonServices($first, $firstLogger);
        $subject->initCommonServices($second, $secondLogger);

        self::assertSame($second, $subject->config());
        self::assertSame($secondLogger, $subject->logger());
        self::assertSame($second->runOptions(), $subject->runOptions());
        self::assertNotSame($first->runOptions(), $subject->runOptions());
    }

    /**
     * The two getters return the stored services. And stay PROTECTED while doing it.
     *
     *  Both halves in ONE test on purpose. Infection selects the tests to run against a
     * mutant from COVERAGE, so a reflection-only case never covers the line it is about and
     * is never run against the mutant of it: split out, the visibility assertion looked
     * like a test and killed nothing. Calling the getter here puts this case in the covering
     * set for the declaration, and the assertion below then has something to fail against.
     *
     * The surface matters because the trait is mixed into every batch processor: widening
     * these would add `getConfig()` and `getLogger()` to the public API of each one.
     * `initCommonServices()` is public precisely because it is the one thing the wiring
     * calls.
     */
    public function testTheGettersReturnTheStoredServicesAndStayInsideTheProcessor(): void
    {
        $config = self::config();
        $logger = self::createStub(LoggerInterface::class);

        $subject = new ProvidesCommonServicesFixture();
        $subject->initCommonServices($config, $logger);

        self::assertSame($subject->config(), $subject->configThroughGetter());
        self::assertSame($subject->logger(), $subject->loggerThroughGetter());

        $reflection = new \ReflectionClass(ProvidesCommonServicesFixture::class);
        self::assertTrue($reflection->getMethod('getConfig')->isProtected(), 'getConfig() has escaped the processor');
        self::assertTrue($reflection->getMethod('getLogger')->isProtected(), 'getLogger() has escaped the processor');
        self::assertTrue($reflection->getMethod('initCommonServices')->isPublic());
    }

    private static function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(new RunOptions([]));

        return $config;
    }
}

/**
 * A user of the trait with nothing else in it.
 *
 * The real users are batch processors with constructors, dependencies and a `process()`
 * of their own; through one of those, an assertion about the trait is an assertion about
 * the processor as well. This one exposes the protected members and nothing more, so a
 * failure below can only be the trait's.
 */
final class ProvidesCommonServicesFixture
{
    use ProvidesCommonServices;

    public function config(): Config
    {
        return $this->config;
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    public function runOptions(): RunOptions
    {
        return $this->runOptions;
    }

    public function configThroughGetter(): Config
    {
        return $this->getConfig();
    }

    public function loggerThroughGetter(): LoggerInterface
    {
        return $this->getLogger();
    }
}
