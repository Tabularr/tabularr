<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

class SubtitleEmbedderUsingMkvMerge
{
    private readonly CommandRunner $execCommand;

    public function __construct(
        private readonly LoggerInterface  $logger,
        private readonly ResultHandler    $resultHandler,
        private readonly SubtitleHelper   $subtitleHelper,
        private readonly OutputTempPathProvider $outputTempPaths,
        CommandRunner      $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly TempPathProvider $scratch,
        private readonly MkvSourceTracks $sourceTracks,
        private readonly LanguageUtils $languages,
        private readonly UnreadSource $unreadSource,
        private readonly MkvMergeProvider $mkvMerge,
    ) {
        $this->execCommand = $execCommand;
    }

    /**
     * Mux the tracks into a copy of the video and return the copy's temp path.
     *
     * The video's own subtitle tracks are dropped unless `$keepExistingSubtitles` is set, in
     * which case the new tracks follow them.
     *
     * @return Result<string> The temp file the embedded output was written to.
     */
    public function embed(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, bool $keepExistingSubtitles = false): Result
    {
        if ($tracks->isEmpty()) {
            return Result::invalidArgumentFailure('Subtitles tracks not found.', LogLevel::Error);
        }

        $sourceOptions = [];
        if ($taskRunFile->getExtension() !== 'mkv') {
            $read = $this->sourceTracks->options($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $sourceOptions = $read->getValue();
        }

        $this->logger->verbose('Embedding subtitles...');
        $tempResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), 'mkv')
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure($tempResult->getMessage());
        }
        $tempFile = $tempResult->getValue();
        // Register the temp with the helper, so deleteTempFiles() cleans up what this
        // method created and nothing else, on the failure path below.
        $this->subtitleHelper->addTempFile($tempFile);
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $tempFile);
        if (!$keepExistingSubtitles) {
            $command = $command->with('-S');
        }
        $command = $command->withAll($sourceOptions)->with($taskRunFile->getRealPath());

        // The tracks are the caller's files, often sidecars in the library, so this method
        // writes and deletes only the temps it registers with the helper.
        $placeholders = [];
        $inputs = [];
        foreach ($tracks as $track) {
            $subtitlePath = $track->getSubtitleFile()->getRealPath();
            if (!file_exists(WindowsLongPath::forPhp($subtitlePath))) {
                return Result::fileNotFoundFailure('Subtitle file does not exist: ' . LogText::path($subtitlePath));
            }
            if (self::needsPlaceholder($track)) {
                // The placeholder cues are written in the app's scratch space.
                $placeholder = $this->scratch->getProcessTempDir() . '/' . pathinfo($tempFile, PATHINFO_FILENAME) . '.' . count($placeholders) . '.srt';
                $this->subtitleHelper->addTempFile($placeholder);
                if (!$this->subtitleHelper->writePlaceholderScratch($placeholder)) {
                    $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
                    return Result::fileSystemFailure('Could not write placeholder cues for the empty subtitle ' . LogText::path($subtitlePath));
                }
                $placeholders[] = $placeholder;
                $subtitlePath = $placeholder;
            }
            $inputs[] = [$track, $subtitlePath];
        }

        $execResult = $this->run($command, $inputs)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : $this->unreadSource->failure($this->execCommand->output(), [$taskRunFile->getRealPath()], $tempFile) ?? $execResult;
        if ($execResult->isFailure()) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
            return Result::commandFailure('Embedding failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        if (!file_exists(WindowsLongPath::forPhp($tempFile))) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
            return Result::fileSystemFailure('Embedding failed: mkvmerge wrote no output file.');
        }
        foreach ($placeholders as $placeholder) {
            @unlink(WindowsLongPath::forPhp($placeholder));
        }

        return Result::successWithString($tempFile, 'Subtitles embedded.');
    }

    /**
     * How many subtitle tracks {@see embed()} adds to the video for these files, as mkvmerge lists
     * the tracks of each one. A file can hold several, because a VobSub index has one for each of
     * its languages. It is a failure when mkvmerge lists none for a file, because the caller checks
     * with this count that no track of the video was lost.
     *
     * @return Result<int>
     */
    public function addedTrackCount(SubtitleTrackCollection $tracks): Result
    {
        $count = 0;
        foreach ($tracks as $track) {
            if (self::needsPlaceholder($track)) {
                $count++;
                continue;
            }
            $path = $track->getSubtitleFile()->getRealPath();
            $read = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $identified = $read->getValue();
            $listed = count(array_filter(
                is_array($identified['tracks'] ?? null) ? $identified['tracks'] : [],
                static fn(mixed $entry): bool => is_array($entry) && Cast::toString($entry['type'] ?? '') === 'subtitles',
            ));
            if ($listed === 0) {
                return Result::invalidMetadataFailure(MkvMergeIdentifyProblem::of($identified) ?? 'mkvmerge lists no subtitle track in ' . LogText::path($path) . '.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $count += $listed;
        }

        return Result::successWithInt($count, 'Counted the tracks of the subtitle files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether placeholder cues are embedded in place of the file, because mkvmerge refuses an empty SRT file. */
    private static function needsPlaceholder(SubtitleTrack $track): bool
    {
        return $track->getExtension() === 'srt' && @filesize(WindowsLongPath::forPhp($track->getSubtitleFile()->getRealPath())) === 0;
    }

    /**
     * Runs the command with the subtitles added. mkvmerge refuses a language tag it does not know
     * before it writes anything, so the tag is replaced by what is known of it and the command
     * runs again. One file's name then costs the others nothing.
     *
     * @param list<array{SubtitleTrack, string}> $inputs each track with the path it is read from
     * @return Result<null>
     */
    private function run(CommandLine $command, array $inputs): Result
    {
        $languages = [];
        foreach ($inputs as [$track]) {
            $languages[$track->getLanguage()] = $track->getLanguage();
        }
        // A tag has a handful of subtags at most, and each attempt shortens one of them.
        for ($attempts = 8 * count($languages); ; $attempts--) {
            $full = $command;
            foreach ($inputs as [$track, $path]) {
                $full = $full->withAll($this->buildEmbeddingTrackOptions($track, $languages[$track->getLanguage()]))->with($path);
            }
            $result = $this->execCommand->run($full);
            $refused = $result->isFailure() && $attempts > 0
                && preg_match("/--language 0:([A-Za-z0-9-]+)'/", $this->execCommand->output(), $match) === 1 ? $match[1] : null;
            if ($refused === null || !in_array($refused, $languages, true) || $refused === 'und') {
                return $result;
            }
            $known = $this->knownPartOf($refused);
            $this->logger->verbose('mkvmerge knows no language ' . $refused . ', so ' . $known . ' is written.', LogCategory::forClass(self::class));
            $languages = array_map(static fn(string $language): string => $language === $refused ? $known : $language, $languages);
        }
    }

    /** The language of a tag without its region, then the code of its language, then no language. */
    private function knownPartOf(string $tag): string
    {
        if (str_contains($tag, '-')) {
            return (string) strstr($tag, '-', true);
        }
        $code = $this->languages->getNameFromIso2($tag) === null ? '' : strtolower((string) $this->languages->normalizeToIso2($tag));

        return $code === '' || $code === strtolower($tag) ? 'und' : $code;
    }

    /**
     * Build the argv fragment for embedding a subtitle track.
     *
     * @param SubtitleTrack $track
     * @return list<string>
     */
    private function buildEmbeddingTrackOptions(SubtitleTrack $track, string $language): array
    {
        $options = [];
        $options[] = '--default-track-flag';
        $options[] = $track->isDefault() ? '0:1' : '0:0';
        $options[] = '--track-enabled-flag';
        $options[] = $track->isEnabled() ? '0:1' : '0:0';
        $options[] = '--commentary-flag';
        $options[] = $track->isCommentary() ? '0:1' : '0:0';
        $options[] = '--hearing-impaired-flag';
        $options[] = $track->isHearingImpaired() ? '0:1' : '0:0';
        // A 0 says the track is a dub, which an embedded file does not say.
        if ($track->isOriginal()) {
            $options[] = '--original-flag';
            $options[] = '0:1';
        }
        $options[] = '--text-descriptions-flag';
        $options[] = $track->hasTextDescriptions() ? '0:1' : '0:0';
        $options[] = '--visual-impaired-flag';
        $options[] = $track->isVisualImpaired() ? '0:1' : '0:0';
        $options[] = '--forced-display-flag';
        $options[] = $track->isForced() ? '0:1' : '0:0';

        // See AudioEmbedderProcessor::buildEmbeddingTrackOptions(). It is the same option
        // from the same place, the source file's own track metadata. One argv element per
        // `0:value` token, so no shell reads it and nothing has to be escaped.
        if ($language !== '') {
            $options[] = '--language';
            $options[] = '0:' . $language;
        }
        if ($track->getTitle() !== '') {
            $options[] = '--track-name';
            $options[] = '0:' . $track->getTitle();
        }

        return $options;
    }
}
