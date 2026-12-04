<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\PluginRegistry;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Shared recorder for the spy plugins below: because {@see PluginRegistry::registerPlugin()}
 * constructs the plugin itself, the test cannot inject a per-instance collaborator, so the
 * spies write the cross-plugin call order here. Reset in setUp.
 */
final class PluginRegistryTestRecorder
{
    /** @var string[] */
    public static array $initOrder = [];

    public static function reset(): void
    {
        self::$initOrder = [];
    }
}

/**
 * Base spy: records how many times newFileInit fired and the arguments of the last call,
 * plus the options passed to run(). Concrete subclasses exist only to give the manager two
 * distinct short class names so registration order can be asserted.
 */
abstract class PluginRegistryTestSpyPlugin implements PluginInterface
{
    public int $initCount = 0;
    public ?SrtFile $lastFile = null;
    public ?SubFixerStats $lastStats = null;
    public bool $runCalled = false;
    /** @var array<string, mixed>|null */
    public ?array $lastRunOptions = null;

    public function __construct(
        SubFixerOptions $config,
        ConsoleReportPrinter $printer,
        FixReportCollector $reports,
        SubFixerTextTools $utils,
        SrtLineFactory $srtLineFactory,
    ) {}

    #[\Override]
    public function newFileInit(SrtFile $srtFile, SubFixerStats $stats): void
    {
        $this->initCount++;
        $this->lastFile = $srtFile;
        $this->lastStats = $stats;
        PluginRegistryTestRecorder::$initOrder[] = static::class;
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function run(array $options = []): void
    {
        $this->runCalled = true;
        $this->lastRunOptions = $options;
    }
}

final class PluginRegistryTestSpyAlpha extends PluginRegistryTestSpyPlugin {}

final class PluginRegistryTestSpyBeta extends PluginRegistryTestSpyPlugin {}

final class PluginRegistryTest extends TestCase
{
    private PluginRegistry $manager;

    protected function setUp(): void
    {
        PluginRegistryTestRecorder::reset();

        $config = new SubFixerOptions();
        $printer = self::createStub(ConsoleReportPrinter::class);
        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->manager = new PluginRegistry($config, $printer, new FixReportCollector(), $utils, $srtLineFactory);
    }

    // registerPlugin gates on the interface

    public function testRegisterRejectsClassNotImplementingInterface(): void
    {
        $result = $this->manager->registerPlugin(\stdClass::class);

        $this->assertTrue($result->isFailure());
        $this->assertNull($this->manager->getPlugin('stdClass'));
    }

    public function testRegisterAcceptsPluginAndKeysItByShortName(): void
    {
        $result = $this->manager->registerPlugin(PluginRegistryTestSpyAlpha::class);

        $this->assertTrue($result->isSuccess());
        // keyed by the basename, not the FQCN
        $this->assertInstanceOf(PluginRegistryTestSpyAlpha::class, $this->manager->getPlugin('PluginRegistryTestSpyAlpha'));
        $this->assertNull($this->manager->getPlugin(PluginRegistryTestSpyAlpha::class));
    }

    public function testGetPluginReturnsNullForUnknown(): void
    {
        $this->assertNull($this->manager->getPlugin('NeverRegistered'));
    }

    // initPlugins RE-fires newFileInit on every file (the golden reset)

    public function testInitPluginsResetsPerFileStateOnEveryCall(): void
    {
        self::assertTrue($this->manager->registerPlugin(PluginRegistryTestSpyAlpha::class)->isSuccess());
        /** @var PluginRegistryTestSpyAlpha $spy */
        $spy = $this->manager->getPlugin('PluginRegistryTestSpyAlpha');

        $fileA = self::createStub(SrtFile::class);
        $fileB = self::createStub(SrtFile::class);
        $statsA = new SubFixerStats();
        $statsB = new SubFixerStats();

        $this->manager->initPlugins($fileA, $statsA);
        $this->assertSame($fileA, $spy->lastFile);
        $this->assertSame($statsA, $spy->lastStats);

        // Second file: the reset the golden test depends on. newFileInit must fire AGAIN
        // and replace the plugin's per-file state. A manager that inited only once would
        // leave $spy pointing at fileA and corrupt the second file's run.
        $this->manager->initPlugins($fileB, $statsB);
        $this->assertSame(2, $spy->initCount);
        $this->assertSame($fileB, $spy->lastFile);
        $this->assertSame($statsB, $spy->lastStats);
    }

    public function testInitPluginsFiresAllPluginsInRegistrationOrder(): void
    {
        self::assertTrue($this->manager->registerPlugin(PluginRegistryTestSpyAlpha::class)->isSuccess());
        self::assertTrue($this->manager->registerPlugin(PluginRegistryTestSpyBeta::class)->isSuccess());

        $this->manager->initPlugins(self::createStub(SrtFile::class), new SubFixerStats());

        $this->assertSame(
            [PluginRegistryTestSpyAlpha::class, PluginRegistryTestSpyBeta::class],
            PluginRegistryTestRecorder::$initOrder,
        );
    }

    // runPlugin

    public function testRunPluginForwardsOptionsToNamedPlugin(): void
    {
        self::assertTrue($this->manager->registerPlugin(PluginRegistryTestSpyAlpha::class)->isSuccess());
        /** @var PluginRegistryTestSpyAlpha $spy */
        $spy = $this->manager->getPlugin('PluginRegistryTestSpyAlpha');

        $this->manager->runPlugin('PluginRegistryTestSpyAlpha', ['before_split' => true]);

        $this->assertTrue($spy->runCalled);
        $this->assertSame(['before_split' => true], $spy->lastRunOptions);
    }

    public function testRunPluginIsNoOpForUnknownPlugin(): void
    {
        // No registered plugin, no exception. The null-guard swallows it.
        $this->manager->runPlugin('NeverRegistered', []);

        $this->addToAssertionCount(1);
    }
}
