<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Library\Contracts\LibraryScanActivity;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleLinks;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionPipeline;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistories;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistory;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRejection;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRejections;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResync;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncs;
use App\MediaProcessing\Subtitles\Embedding\BlankForcedSubtitleInserter;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlanFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingFactory;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPipeline;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Web\Presenters\NewSubtitlePageLinks;
use App\Web\Services\NewSubtitleRows;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the {@see \App\MediaProcessing} domain, covering the media item
 * factory, mkvpropedit, and the subtitle conversion, trimming and formatting pipeline.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Every
 * entry is a plain {@see autowire()} whose all-class constructor resolves by type, and each
 * is registered so the container smoke test covers it, but for the ports
 * {@see NewSubtitleLinks}, which the web layer's {@see NewSubtitlePageLinks} answers, and
 * {@see NewSubtitleReads}, which the web layer's {@see NewSubtitleRows} answers, and
 * {@see LibraryScanActivity}, which the task engine's {@see ActiveLibraryScans} answers. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 */
final class MediaProcessingDefinitions
{
    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // The subtitle manager ports, each answered by the services the connection modules
            // list, as docs/CONNECTIONS.md "The ports" describes.
            SubtitleDownloadHistories::class => factory(
                static fn(Container $container): SubtitleDownloadHistories => new SubtitleDownloadHistories(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, SubtitleDownloadHistory::class),
                        static fn(SubtitleDownloadHistory $history): array => $history->types(),
                    ),
                ),
            ),
            SubtitleManagerFollowsRegistry::class => factory(
                static fn(Container $container): SubtitleManagerFollowsRegistry => new SubtitleManagerFollowsRegistry(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, SubtitleManagerFollows::class),
                        static fn(SubtitleManagerFollows $follows): array => $follows->types(),
                    ),
                ),
            ),
            SubtitleManagerWebhookSetups::class => factory(
                static fn(Container $container): SubtitleManagerWebhookSetups => new SubtitleManagerWebhookSetups(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, SubtitleManagerWebhookSetup::class),
                        static fn(SubtitleManagerWebhookSetup $setup): array => $setup->types(),
                    ),
                ),
            ),
            SubtitleRejections::class => factory(
                static fn(Container $container): SubtitleRejections => new SubtitleRejections(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, SubtitleRejection::class),
                        static fn(SubtitleRejection $rejection): array => $rejection->types(),
                    ),
                ),
            ),
            SubtitleResyncs::class => factory(
                static fn(Container $container): SubtitleResyncs => new SubtitleResyncs(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, SubtitleResync::class),
                        static fn(SubtitleResync $resync): array => $resync->types(),
                    ),
                ),
            ),
            NewSubtitleLinks::class => get(NewSubtitlePageLinks::class),
            NewSubtitleReads::class => get(NewSubtitleRows::class),
            LibraryScanActivity::class => get(ActiveLibraryScans::class),
            BlankForcedSubtitleInserter::class => autowire(),
            SubtitleInsertionPlanFactory::class => autowire(),
            TaskRunFileFactory::class           => autowire(),
            MkvPropEditProcessor::class       => autowire(),
            SubtitleConverterFactory::class   => autowire(),
            SubtitleTrimmingFactory::class    => autowire(),
            SubtitleHelper::class             => autowire(),
            AssSubtitleAnalyzer::class        => autowire(),
            SubtitlesWorkflow::class          => autowire(),
            SubtitleConversionPipeline::class => autowire(),
            SubtitleFormatter::class          => autowire(),
            SubtitleParser::class             => autowire(),
            SubtitleTrimmer::class            => autowire(),
            SubtitleTrimmingPipeline::class   => autowire(),

            // SubFixer. Only these two are container-built, and everything else in the Fixing
            // namespace is per-run state that SubFixerPipelineFactory constructs per call. See
            // SubFixerPipeline.
            // SubFixerOptions is absent because its only parameter is optional, PHP-DI never
            // injects an optional parameter, and resolving it would yield an all-defaults
            // object.
            SubFixerPipelineFactory::class    => autowire(),
            SubFixerRunner::class             => autowire(),
        ];
    }
}
