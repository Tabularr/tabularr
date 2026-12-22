<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\SubtitleHelper;

/**
 * What an embedded ASS track holds that SRT cannot show, as Convert ASS Subtitles to SRT Tracks decides
 * it before it skips a styled track whose `convert_styled` option is off.
 *
 * The track's text comes from the embedded text cache, and only once an extraction finished,
 * so asking never starts one. The finding is kept beside the cached track, because the
 * analyzer logs every styled line it finds and step 2 asks again on every redraw.
 */
final readonly class StyledAssCheck
{
    /** The suffix of the file beside a cached track that holds its finding. */
    private const string FINDING_SUFFIX = '.styling';

    public function __construct(
        private EmbeddedTextCache   $cache,
        private SubtitleHelper      $subtitleHelper,
        private AssSubtitleAnalyzer $analyzer,
        private ResultHandler       $resultHandler,
        private LoggerInterface     $logger,
    ) {}

    /**
     * The styling of an embedded ASS track, Plain for any other source, and null while its
     * text has not been extracted or cannot be read.
     */
    public function stylingOf(SubtitleSource $source): ?AssStyling
    {
        if ($source->isExternal() || !in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa], true)) {
            return AssStyling::Plain;
        }
        $manifest = $this->cache->ready($source->videoId, $source->path);
        $track = $manifest?->findTrack($source->uniqueId, $source->streamOrder);
        if ($manifest === null || $track === null || $track->fileName === '') {
            return null;
        }

        return $this->stylingOfFile($this->cache->trackPath($manifest, $track));
    }

    /** The styling of an ASS file, or null when the file cannot be read. */
    public function stylingOfFile(string $path): ?AssStyling
    {
        $kept = AssStyling::tryFrom((string) @file_get_contents(WindowsLongPath::forPhp($path . self::FINDING_SUFFIX)));
        if ($kept !== null) {
            return $kept;
        }

        $parsed = $this->subtitleHelper->parseAssSubtitle($path)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return null;
        }
        /** @var array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $ass */
        $ass = $parsed->getValue();
        $styling = $this->analyzer->styling($ass)->log($this->resultHandler, __METHOD__);
        if ($styling->isFailure()) {
            return null;
        }

        if (@file_put_contents(WindowsLongPath::forPhp($path . self::FINDING_SUFFIX), $styling->getValue()->value) === false) {
            $this->logger->notice('Cannot keep the ASS styling finding beside ' . LogText::path($path), LogChannel::SUBTITLE_ANALYSIS);
        }

        return $styling->getValue();
    }
}
