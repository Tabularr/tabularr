<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Config\SettingsRegistry;
use App\Core\Files\FileRead;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\TracksLeftOut;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\UnreadSource;

/**
 * Joins the parts of one title end to end into one Matroska temp file with mkvmerge, and checks
 * the result before anything is installed.
 *
 * The tracks are copied, with the titles, languages, and flags of part 1, which
 * {@see MkvSourceTracks} reads where mkvmerge does not. mkvmerge marks each part's start with a chapter, which is the only
 * exact account of where a part begins, and {@see JoinedChapters} then writes the final list.
 * An output whose tracks or whose length do not add up is deleted and the join fails.
 */
class PartJoiner
{
    /** The joined file may be this much off the parts' lengths together, for each part. */
    private const float SECONDS_OFF_PER_PART = 1.0;

    /** The chapter file beside the temp output, named after it. */
    private const string CHAPTER_FILE_SUFFIX = '.chapters.xml';

    private const string WARNING_LINE = '/^Warning:\s*(.+)$/m';

    private const string SUPPORT_SENTENCE = 'The author of this program will probably not give support for playback issues with the resulting file.';

    private const string UNREADABLE_LENGTH = 'Could not read the length of a part';

    private const array MATROSKA_EXTENSIONS = ['mkv', 'mk3d', 'webm'];

    public function __construct(
        private readonly MkvMergeProvider       $mkvMerge,
        private readonly FfprobeClient          $ffprobe,
        private readonly MkvSourceTracks        $sourceTracks,
        private readonly MediaInfoService       $mediaInfo,
        private readonly CommandRunner          $execCommand,
        private readonly ToolPathResolver       $toolPaths,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly FileTransfer           $fileTransfer,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly UnreadSource           $unreadSource,
    ) {}

    /**
     * Each part as mkvmerge identifies it, by part number, with the titles, languages, and flags
     * of its tracks that mkvmerge does not read. A part that cannot be read is a failure that names
     * it.
     *
     * @param array<int, string> $paths
     * @return Result<array<int, array<array-key, mixed>>>
     */
    public function identify(array $paths): Result
    {
        $identified = [];
        foreach ($paths as $part => $path) {
            $read = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::commandFailure('Could not read part ' . $part . ' with mkvmerge')->withCause($read);
            }
            $container = $read->getValue()['container'] ?? null;
            if (!is_array($container) || !Cast::toBool($container['supported'] ?? false) || PartTrack::listFrom($read->getValue()) === []) {
                return Result::commandFailure('Could not read part ' . $part . " with mkvmerge\n" . LogText::path($path))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $labeled = $this->sourceTracks->labeled($path, $read->getValue())->log($this->resultHandler, __METHOD__);
            if ($labeled->isFailure()) {
                return Result::commandFailure('Could not read the tracks of part ' . $part)->withCause($labeled);
            }
            $identified[$part] = $labeled->getValue();
        }

        return Result::successWithArray($identified, '', LogLevel::Debug);
    }

    /**
     * The latest each part can start in the joined file, in seconds, from the parts' lengths and
     * the most a join may be off them.
     *
     * @param list<string> $paths
     * @return Result<list<float>>
     */
    public function latestStarts(array $paths): Result
    {
        $records = $this->records($paths);
        if ($records->isFailure()) {
            return $records;
        }
        $starts = [];
        $next = 0.0;
        foreach ($records->getValue() as $index => $record) {
            $starts[] = $index === 0 ? 0.0 : $next + self::SECONDS_OFF_PER_PART * count($paths);
            $next += self::lengthOf($record);
        }

        return Result::successWithArray($starts, '', LogLevel::Debug);
    }

    /**
     * Each part as MediaInfo reads it. A part with no length is a failure that names it.
     *
     * @param list<string> $paths
     * @return Result<list<MediaInfoRecord>>
     */
    private function records(array $paths): Result
    {
        $records = [];
        foreach ($paths as $path) {
            $record = $this->recordOf($path);
            if ($record === null || self::lengthOf($record) <= 0.0) {
                return Result::invalidMetadataFailure(self::UNREADABLE_LENGTH . "\n" . LogText::path($path));
            }
            $records[] = $record;
        }

        return Result::successWithArray($records, '', LogLevel::Debug);
    }

    /**
     * Join the parts, in order, into a temp file beside part 1.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified From {@see identify()}, in the same order.
     * @return Result<JoinedParts>
     */
    public function join(array $paths, array $identified): Result
    {
        $records = $this->records($paths);
        if ($records->isFailure()) {
            return $records;
        }
        // mkvmerge gives an appended track what it gives the one it follows.
        $options = $this->sourceTracks->options($paths[0])->log($this->resultHandler, __METHOD__);
        if ($options->isFailure()) {
            return Result::commandFailure('Could not read the tracks of part 1')->withCause($options);
        }

        $tempResult = $this->outputTemps->forSources($paths, 'mkv')->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();

        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $temp, '--generate-chapters', 'when-appending', '--generate-chapters-name-template', 'Part <NUM>');
        $attachments = self::attachmentOptions($identified);
        foreach ($paths as $index => $path) {
            $command = $command->withWhen($index > 0, '+')
                ->withAll($index === 0 ? $options->getValue() : $attachments[$index] ?? [])
                ->with('--no-chapters', $path);
        }
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        // mkvmerge exits 1 when it finished with warnings, which the runner counts as success.
        $toolOutput = $this->execCommand->output();
        $warnings = $execResult->isSuccess() && $this->execCommand->returnCode() === 1 ? self::warningsIn($toolOutput, $paths) : [];
        if ($execResult->isFailureOrNoOp()) {
            $this->discard($temp);
            return Result::commandFailure('mkvmerge could not join the parts')->withCause($execResult);
        }
        $unread = $this->unreadSource->failure($toolOutput, $paths, $temp);
        if ($unread !== null) {
            $this->discard($temp);
            return $unread;
        }

        $checked = $this->checkedOutput($temp, $paths, $identified, $records->getValue(), $warnings);
        if ($checked->isFailure()) {
            $this->discard($temp);
        }

        return $checked;
    }

    /**
     * The options that leave out of each later part the attachments an earlier part has too, such as
     * the cover of every part of an MP4. mkvmerge itself drops only one with the same UID.
     *
     * @param list<array<array-key, mixed>> $identified
     * @return list<list<string>>
     */
    private static function attachmentOptions(array $identified): array
    {
        $options = [];
        $seen = [];
        foreach ($identified as $part) {
            $kept = [];
            $repeated = false;
            foreach (is_array($part['attachments'] ?? null) ? $part['attachments'] : [] as $attachment) {
                $id = is_array($attachment) ? Cast::toIntOrNull($attachment['id'] ?? null) : null;
                if (!is_array($attachment) || $id === null) {
                    continue;
                }
                $key = implode("\0", array_map(
                    static fn(string $name): string => Cast::toString($attachment[$name] ?? null),
                    ['file_name', 'content_type', 'description', 'size'],
                ));
                if (isset($seen[$key])) {
                    $repeated = true;
                    continue;
                }
                $seen[$key] = true;
                $kept[] = (string) $id;
            }
            $options[] = match (true) {
                !$repeated    => [],
                $kept === []  => ['--no-attachments'],
                default       => ['--attachments', implode(',', $kept)],
            };
        }

        return $options;
    }

    /** Deletes a temp output that will not be installed and drops its ledger row. */
    public function discard(string $temp): void
    {
        $this->delete($temp);
        $this->outputTemps->release($temp);
    }

    private function delete(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove a temporary file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }
    }

    /**
     * The joined output with its chapters written, once its tracks, its part starts, and its
     * length add up.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified
     * @param list<MediaInfoRecord> $records
     * @param list<string> $warnings
     * @return Result<JoinedParts>
     */
    private function checkedOutput(string $temp, array $paths, array $identified, array $records, array $warnings): Result
    {
        $written = $this->mkvMerge->readFresh($temp)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure('Could not read the joined file')->withCause($written);
        }
        if (self::trackTypes($written->getValue()) !== self::trackTypes($identified[0] ?? [])) {
            return Result::logicFailure('The joined file does not have the tracks of part 1')->withCategory(LogCategory::forClass(self::class));
        }

        $markedResult = $this->chapterXmlOf($temp, $temp)->log($this->resultHandler, __METHOD__);
        if ($markedResult->isFailure()) {
            return $markedResult;
        }
        $starts = JoinedChapters::startsIn($markedResult->getValue());
        if (count($starts) !== count($paths)) {
            return Result::logicFailure(sprintf('mkvmerge marked %d part starts for %d parts', count($starts), count($paths)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $starts[0] = 0.0;

        $output = $this->recordOf($temp);
        $duration = $output === null ? 0.0 : self::lengthOf($output);
        $expected = array_sum(array_map(self::lengthOf(...), $records));
        if ($output === null || abs($duration - $expected) > self::SECONDS_OFF_PER_PART * count($paths)) {
            return Result::logicFailure(sprintf(
                'The joined file is %s long and the parts are %s together',
                DurationFormatter::position($duration),
                DurationFormatter::position($expected),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $chapters = $this->writeChapters($temp, $paths, $identified, $starts);
        if ($chapters->isFailure()) {
            return $chapters;
        }

        $leftOut = array_filter(array_map(static fn(MediaInfoRecord $record): string => TracksLeftOut::between($record, $output), $records));

        return Result::successWithObject(new JoinedParts($temp, $starts, $duration, $warnings, array_first($leftOut) ?? ''), 'Joined ' . count($paths) . ' parts.', LogLevel::Debug);
    }

    /**
     * Writes the parts' own chapters into the output. Parts with no chapters keep the `Part N`
     * chapters mkvmerge wrote.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified
     * @param list<float> $starts
     * @return Result<null>
     */
    private function writeChapters(string $temp, array $paths, array $identified, array $starts): Result
    {
        $byPart = [];
        foreach ($paths as $index => $path) {
            $chapters = $this->chaptersOf($path, $identified[$index] ?? [], $temp);
            if ($chapters->isFailure()) {
                return $chapters;
            }
            $byPart[] = $chapters->getValue();
        }
        if (array_all($byPart, static fn(array $chapters): bool => $chapters === [])) {
            return Result::success('No part has chapters of its own.', LogLevel::Debug);
        }

        $file = $temp . self::CHAPTER_FILE_SUFFIX;
        $saved = $this->fileTransfer->writeFile($file, JoinedChapters::xml($byPart, $starts), TransferOptions::labeled('joined-chapters'))
            ->log($this->resultHandler, __METHOD__);
        $edited = $saved->isFailure() ? $saved : $this->execCommand
            ->run($this->toolPaths->commandLine(ExternalTool::MkvPropEdit)->with($temp, '--chapters', $file))
            ->log($this->resultHandler, __METHOD__);
        $this->delete($file);
        if ($edited->isFailureOrNoOp()) {
            return Result::commandFailure('Could not write the chapters of the joined file')->withCause($edited);
        }

        return Result::success();
    }

    /**
     * One part's own chapters, or none for a part mkvmerge lists none in.
     *
     * @param array<array-key, mixed> $identified
     * @return Result<list<PartChapter>>
     */
    private function chaptersOf(string $path, array $identified, string $temp): Result
    {
        if (!is_array($identified['chapters'] ?? null) || $identified['chapters'] === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::MATROSKA_EXTENSIONS, true)) {
            $xml = $this->chapterXmlOf($path, $temp)->log($this->resultHandler, __METHOD__);

            return $xml->isFailure() ? $xml : Result::successWithArray(JoinedChapters::fromXml($xml->getValue()), '', LogLevel::Debug);
        }
        $named = $this->ffprobe->chapters($path)->log($this->resultHandler, __METHOD__);

        return $named->isFailure()
            ? Result::commandFailure('Could not read the chapters of a part')->withCause($named)
            : Result::successWithArray(JoinedChapters::fromNames($named->getValue()), '', LogLevel::Debug);
    }

    /**
     * A Matroska file's chapters as XML. mkvextract writes them to a file beside the temp
     * output, because what it prints on Windows is in the console's encoding.
     *
     * @return Result<string>
     */
    private function chapterXmlOf(string $path, string $temp): Result
    {
        $file = $temp . self::CHAPTER_FILE_SUFFIX;
        $extracted = $this->execCommand
            ->run($this->toolPaths->commandLine(ExternalTool::MkvExtract)->with($path, 'chapters', $file))
            ->log($this->resultHandler, __METHOD__);
        $size = FileRead::size($file);
        $xml = FileRead::contents($file, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);
        $this->delete($file);
        if ($size->isSuccess() && $size->getValue() > SettingsRegistry::TOOL_OUTPUT_MAX_BYTES) {
            return Result::invalidMetadataFailure("The chapters are too large to read\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        if ($extracted->isFailureOrNoOp() || $xml->isFailure()) {
            return Result::commandFailure("Could not read the chapters\n" . LogText::path($path))->withCause($extracted->isFailureOrNoOp() ? $extracted : $xml);
        }

        return Result::successWithString($xml->getValue(), '', LogLevel::Debug);
    }

    /**
     * @param array<array-key, mixed> $identified
     * @return list<string>
     */
    private static function trackTypes(array $identified): array
    {
        return array_map(static fn(PartTrack $track): string => $track->type, PartTrack::listFrom($identified));
    }

    private function recordOf(string $path): ?MediaInfoRecord
    {
        $read = $this->mediaInfo->getMediaInfoForPathInMemory($path)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? null : $read->getValue();
    }

    /** The file's length in seconds, or 0 when it has none. */
    private static function lengthOf(MediaInfoRecord $record): float
    {
        return $record->general->duration ?? 0.0;
    }

    /**
     * mkvmerge's warnings with each part named by its file name, without its closing sentence
     * about support. A warning in another language has no such line, and is said in general.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function warningsIn(string $output, array $paths): array
    {
        $lines = str_replace($paths, array_map(basename(...), $paths), preg_replace('/\r\n?/', "\n", $output) ?? '');
        preg_match_all(self::WARNING_LINE, $lines, $matches);

        return $matches[1] === []
            ? ['mkvmerge finished with warnings.']
            : array_map(static fn(string $line): string => trim(str_replace(self::SUPPORT_SENTENCE, '', $line)), $matches[1]);
    }
}
