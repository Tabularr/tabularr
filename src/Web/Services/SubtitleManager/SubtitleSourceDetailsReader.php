<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Web\Http\OpenedFile;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * Reads the text of one video's subtitles for the tree: each external file's cue count, and
 * the language each text reads as.
 *
 * An external text file is asked about in one {@see UnreachableRootGuard::ask()}, its stat and
 * {@see PlayableFileLocator::questionsFor()} together, so a share costs one child a file. Its
 * text is then read in this process from the real path the locator allows, at most
 * {@see SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES} of it. A link to a file outside
 * every library is not read. An embedded track is read only when the embedded text cache
 * holds it, keyed by the video's stored size and date, so this never starts an extraction and
 * never stats the video.
 */
final readonly class SubtitleSourceDetailsReader
{
    public function __construct(
        private ExternalSubtitleReader $externalReader,
        private UnreachableRootGuard $guard,
        private PlayableFileLocator $playableFileLocator,
        private CueListLoader $cueListLoader,
        private EmbeddedTextStore $embeddedTextStore,
        private EmbeddedTextCueReader $embeddedTextCueReader,
        private TextLanguageDetector $languageDetector,
        private LanguageUtils $languageUtils,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * The details of every text source the video has, keyed by {@see SubtitleSource::key()}.
     * An image-based source has none.
     *
     * @return array<string, SubtitleSourceDetails>
     */
    public function read(VideoSubtitles $video): array
    {
        $started = hrtime(true);
        $details = [];
        foreach ($video->sources as $source) {
            if ($source->isExternal()) {
                $details[$source->key()] = $this->external($source);
            }
        }
        foreach ($this->embedded($video) as $key => $detail) {
            $details[$key] = $detail;
        }

        $this->logger->debug(sprintf(
            'Read %s subtitle texts of media_file_id=%d in %.1f ms.',
            CountFormatter::format(count($details)),
            $video->videoId,
            (hrtime(true) - $started) / 1e6,
        ), LogChannel::SUBTITLE_MANAGER);

        return $details;
    }

    private function external(SubtitleSource $source): SubtitleSourceDetails
    {
        $extension = TempDirectoryNames::extensionOf($source->path);
        if ($source->isImageBased() || !CueListLoader::canRead($extension)) {
            $fingerprint = $this->externalReader->fingerprint($source->path)->log($this->resultHandler, __METHOD__);

            return $fingerprint->isFailure()
                ? SubtitleSourceDetails::unreadable(null, ReaderMessage::of($fingerprint))
                : SubtitleSourceDetails::withoutText($fingerprint->getValue());
        }

        // The locator's questions come first, so its answers keep the indexes it reads.
        $questions = PlayableFileLocator::questionsFor($source->path);
        $statIndex = count($questions);
        $questions[] = [DiskOps::STAT, $source->path];
        $answers = $this->guard->ask($questions);

        $fingerprint = ExternalSubtitleReader::fingerprintOf($source->path, UnreachableRootGuard::statAnswer($answers, $statIndex))->log($this->resultHandler, __METHOD__);
        if ($fingerprint->isFailure()) {
            return SubtitleSourceDetails::unreadable(null, ReaderMessage::of($fingerprint));
        }

        $realPath = $this->playableFileLocator->locateAnswered($source->path, $answers, 'subtitleTree');
        if ($realPath instanceof Response) {
            return SubtitleSourceDetails::unreadable($fingerprint->getValue(), match ($realPath->getStatusCode()) {
                403 => 'The file is a link to a file outside every library, which is not read.',
                503 => 'The storage holding the file is not reachable.',
                default => 'The file cannot be read.',
            });
        }
        if ($fingerprint->getValue()->size > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            return SubtitleSourceDetails::unreadable($fingerprint->getValue(), 'The file is larger than 16 MB, which is not read.');
        }

        $text = OpenedFile::contentsOf(WindowsLongPath::forPhp($realPath), true, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES);
        $cues = $text === false
            ? null
            : $this->cueListLoader->fromText($text, $extension, $source->fileName)->log($this->resultHandler, __METHOD__);
        if ($cues === null || $cues->isFailure()) {
            return SubtitleSourceDetails::unreadable($fingerprint->getValue(), 'The file cannot be read as subtitles.');
        }

        return SubtitleSourceDetails::read($fingerprint->getValue(), $cues->getValue()->count(), $this->readsAs($cues->getValue(), $source));
    }

    /**
     * The cached tracks' details. A video the cache does not hold yet has none.
     *
     * @return array<string, SubtitleSourceDetails>
     */
    private function embedded(VideoSubtitles $video): array
    {
        $embedded = array_values(array_filter($video->sources, static fn(SubtitleSource $source): bool => !$source->isExternal() && !$source->isImageBased()));
        if ($embedded === []) {
            return [];
        }

        $key = new EmbeddedTextKey($video->videoId, $video->fingerprint->size, $video->fingerprint->mtime);
        $manifest = $this->embeddedTextStore->readManifest($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        if ($manifest === null) {
            return [];
        }

        $details = [];
        foreach ($embedded as $source) {
            $track = $manifest->findTrack($source->uniqueId, $source->streamOrder);
            if ($track === null || $track->kind !== EmbeddedTextTrackKind::Text) {
                continue;
            }
            $cues = $this->embeddedTextCueReader->read($track, $this->embeddedTextStore->trackPath($key, $track))->log($this->resultHandler, __METHOD__);
            if ($cues->isSuccess()) {
                $details[$source->key()] = SubtitleSourceDetails::read(null, $source->cueCount, $this->readsAs($cues->getValue(), $source));
            }
        }

        return $details;
    }

    /** The language the text reads as when that is reliable and differs from the tag. */
    private function readsAs(CueList $cues, SubtitleSource $source): string
    {
        $detection = $this->languageDetector->detect(implode("\n", array_map(static fn(Cue $cue): string => $cue->text, $cues->cues)));
        if (!$detection->isReliable()) {
            return '';
        }

        $tag = $this->languageUtils->normalizeToIso2($source->language !== '' ? $source->language : $source->languageCode);
        if ($detection->agreesWith($tag)) {
            return '';
        }

        return strtolower((string) $detection->language);
    }
}
