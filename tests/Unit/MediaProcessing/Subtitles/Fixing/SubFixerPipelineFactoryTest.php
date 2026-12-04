<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipeline;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;

/** Covers the wiring of one run: the plugins, and the objects each file is given. */
final class SubFixerPipelineFactoryTest extends TestCase
{
    /**
     * The plugin short names SrtFile::process() asks PluginRegistry for. If a
     * plugin stops being registered under the exact name the pipeline looks up,
     * runPlugin() silently does nothing and the fix quietly stops happening.
     * PluginRegistry::runPlugin() returns early on an unknown name.
     *
     * @var list<string>
     */
    private const array EXPECTED_PLUGINS = [
        'BreakLines',
        'DetectUndesired',
        'FixMusic',
        'FixSdh',
        'MergeOverlapping',
        'MergeRepeatingLines',
        'MergeTooFast',
        'ModifyTimes',
        'MoveMusicUp',
        'MoveSdhUp',
        'MoveUncrowdedDown',
        'RepairOverlappingLyrics',
        'ShortenLongDuration',
        'SplitLines',
        'UnBreakLines',
    ];

    public function testCreateRegistersEveryPluginUnderTheNameThePipelineLooksUp(): void
    {
        $created = (SubFixerPipelines::factory())->create(new SubFixerOptions());

        self::assertFalse($created->isFailure(), $created->getMessage());
        $pipeline = $created->getValue();

        foreach (self::EXPECTED_PLUGINS as $name) {
            self::assertInstanceOf(
                PluginInterface::class,
                $pipeline->pluginManager->getPlugin($name),
                $name . ' is not registered, so SrtFile::process() would silently skip it.',
            );
        }
    }

    public function testCreatePassesTheGivenOptionsThroughToThePipeline(): void
    {
        $options = new SubFixerOptions(['join-dialogue' => true]);

        $created = (SubFixerPipelines::factory())->create($options);

        self::assertFalse($created->isFailure(), $created->getMessage());
        self::assertSame($options, $created->getValue()->options);
    }

    /**
     * Every run must get its own graph. FixReportCollector accumulates the run's report
     * entries, so a shared instance would bleed one run's results into the next. The failure mode was once found live in the task engine, where a
     * memoized object outlived the job that configured it.
     */
    public function testEachCreateReturnsAnIndependentGraph(): void
    {
        $factory = SubFixerPipelines::factory();

        $first = $factory->create(new SubFixerOptions());
        $second = $factory->create(new SubFixerOptions());

        self::assertFalse($first->isFailure());
        self::assertFalse($second->isFailure());

        $a = $first->getValue();
        $b = $second->getValue();

        self::assertNotSame($a, $b);
        self::assertNotSame($a->reports, $b->reports, 'The report collector is per-run: it accumulates findings.');
        self::assertNotSame($a->printer, $b->printer, 'The printer holds the run options.');
        self::assertNotSame($a->finalizer, $b->finalizer, 'The finalizer holds the run options and printer.');
        self::assertNotSame($a->pluginManager, $b->pluginManager, 'Plugins hold the run options and report collector.');
        self::assertNotSame($a->srtLineFactory, $b->srtLineFactory);
        self::assertNotSame($a->textTools, $b->textTools);
    }

    /**
     * The factory is stateless about a run: it must keep nothing a `create()` or
     * `createSrtFile()` call gave it.
     *
     * It does hold the language rule it forwards to every `SrtFile`, which is built per file
     * from a path and so never passes through the container itself. That is the same object on
     * every call and cannot carry anything between runs. What would be a bug is a field holding one run's
     * options, pipeline or statistics, so that is what is checked: every property readonly,
     * and none of them one of the per-run types.
     */
    public function testFactoryHoldsNoPerRunState(): void
    {
        $perRunTypes = [
            SubFixerOptions::class,
            SubFixerPipeline::class,
            SubFixerStats::class,
        ];

        foreach ((new \ReflectionClass(SubFixerPipelineFactory::class))->getProperties() as $property) {
            self::assertTrue(
                $property->isReadOnly(),
                sprintf('%s is writable, so a run could leave something in it.', $property->getName()),
            );

            $type = $property->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertNotContains(
                $type->getName(),
                $perRunTypes,
                sprintf(
                    '%s holds %s — a per-run value. Per-run values are create() arguments, never fields.',
                    $property->getName(),
                    $type->getName(),
                ),
            );
        }
    }

    public function testCreateSrtFileWiresTheFileToThatPipeline(): void
    {
        $factory = SubFixerPipelines::factory();
        $created = $factory->create(new SubFixerOptions());
        self::assertFalse($created->isFailure());
        $pipeline = $created->getValue();

        $srtFile = $factory->createSrtFile($pipeline, '/tmp/example.srt');

        self::assertSame('/tmp/example.srt', $srtFile->realPath);

        // The rest of SrtFile's collaborators are private, so read them back by
        // reflection rather than skipping them: the point of this test is that the file
        // is wired to *this* pipeline's graph and not to a freshly built one.
        $reflection = new \ReflectionObject($srtFile);
        $wiring = [
            'printer'       => $pipeline->printer,
            'finalizer'     => $pipeline->finalizer,
            'pluginManager' => $pipeline->pluginManager,
            'srtLineFactory' => $pipeline->srtLineFactory,
        ];

        foreach ($wiring as $property => $expected) {
            self::assertSame(
                $expected,
                $reflection->getProperty($property)->getValue($srtFile),
                'SrtFile::$' . $property . ' must come from the pipeline it was created for.',
            );
        }
    }
}
