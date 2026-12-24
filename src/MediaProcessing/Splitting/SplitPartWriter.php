<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileExtension;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4VideoTags;
use App\MediaProcessing\Pipeline\Services\PartTimecode;

/**
 * Gives every part of a split what the file had and FFmpeg's segment muxer does not.
 *
 * The muxer writes no chapters, puts an MP4's cover in the first part alone, and turns a Matroska
 * cover into a video track. It copies the tags mkvmerge measured over the whole file, and FFmpeg
 * marks the first of several tracks as default where none was. A Matroska cover and the tags and
 * flags are settled in the command that cuts. Chapters and an MP4's cover need a second copy of
 * each part.
 */
class SplitPartWriter
{
    private const array MP4 = ['mp4', 'm4v', 'mov'];

    private const array MATROSKA = ['mkv', 'mk3d'];

    /** The tags mkvmerge writes about a track, with the language suffix older files have. */
    private const string STATISTIC = '/^((BPS|NUMBER_OF_FRAMES|NUMBER_OF_BYTES|_STATISTICS_[A-Z_]+)(-[a-z]{2,3})?|DURATION-[a-z]{2,3})$/i';

    private const array PICTURE_TYPES = ['mjpeg' => ['image/jpeg', 'jpg'], 'png' => ['image/png', 'png'], 'webp' => ['image/webp', 'webp'], 'gif' => ['image/gif', 'gif'], 'bmp' => ['image/bmp', 'bmp']];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly TempPathProvider $scratch,
        private readonly Mp4StreamCopy $streamCopy,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Reads the file, and copies the covers of a Matroska file out of it. {@see discard()} deletes
     * those.
     *
     * @return Result<SplitSource>
     */
    public function read(string $path, float $durationSeconds): Result
    {
        $extension = strtolower(FileExtension::of($path));
        $streams = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }
        $chapters = $this->ffprobe->chapters($path)->log($this->resultHandler, __METHOD__);
        if ($chapters->isFailure()) {
            return Result::commandFailure('The chapters could not be read')->withCause($chapters);
        }

        // A chapter comes in the file's own timestamps, which can start hours from zero. A file whose
        // starts cannot be read, which the log says, is treated as one that starts at zero with its video.
        $timing = $this->ffprobe->videoTiming($path)->log($this->resultHandler, __METHOD__);
        ['start' => $videoStart, 'fileStart' => $fileStart] = $timing->isFailure() ? ['start' => 0.0, 'fileStart' => 0.0] : $timing->getValue();
        $inFile = array_map(static fn(array $chapter): array => ['start' => round($chapter['start'] - $fileStart, 6), 'title' => $chapter['title']], $chapters->getValue());

        $isMp4 = in_array($extension, self::MP4, true);
        $hides = $isMp4 ? $this->ffprobe->hidesFirstFrames($path)->log($this->resultHandler, __METHOD__) : Result::successWithBool(false);
        if ($hides->isFailure()) {
            return Result::commandFailure('The first frame could not be read')->withCause($hides);
        }
        $covers = [];
        $statistics = [];
        $attachments = 0;
        $disposition = null;
        foreach ($streams->getValue() as $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            if ($index === null) {
                continue;
            }
            $flags = self::flags($stream);
            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            if (in_array('attached_pic', $flags, true) && ($isMp4 || in_array($extension, self::MATROSKA, true))) {
                $covers[] = self::cover($index, Cast::toString($stream['codec_name'] ?? ''), $tags, count($covers));
                continue;
            }
            $disposition ??= $flags === [] ? '0' : implode('+', $flags);
            $attachments += ($stream['codec_type'] ?? null) === 'attachment' ? 1 : 0;
            $measured = self::measuredTags($stream);
            if ($measured !== []) {
                $statistics[$index] = $measured;
            }
        }
        if (!$isMp4) {
            $copied = $this->copyCovers($path, $covers);
            if ($copied->isFailure()) {
                return $copied;
            }
            $covers = $copied->getValue();
        }

        return Result::successWithObject(
            new SplitSource($path, $durationSeconds, $covers, $inFile, $statistics, $attachments, $disposition ?? '0', $isMp4, $hides->getValue(), round($videoStart - $fileStart, 6), $isMp4 ? PartTimecode::of($streams->getValue()) : null, $isMp4 ? self::exactTag($streams->getValue()) : null),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The tag an exact part of an MP4, M4V, or MOV gets for its H.265 video, or null for a video of another codec: that
     * of the file, or the one Apple asks for where the file has another, as {@see Mp4VideoTags} says.
     *
     * @param list<array<string, mixed>> $streams
     */
    private static function exactTag(array $streams): ?string
    {
        $video = array_find($streams, static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'video' && !FfmpegStreamMap::isCover($stream)) ?? [];

        return match (true) {
            ($video['codec_name'] ?? null) !== 'hevc'         => null,
            ($video['codec_tag_string'] ?? null) === 'hev1' => 'hev1',
            default                                           => 'hvc1',
        };
    }

    /**
     * The tags of a stream that mkvmerge measured over the whole file, which no part of it keeps.
     *
     * @param array<string, mixed> $stream as ffprobe reports it
     * @return list<string>
     */
    public static function measuredTags(array $stream): array
    {
        $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];

        return array_values(array_filter(array_map(strval(...), array_keys($tags)), static fn(string $tag): bool => preg_match(self::STATISTIC, $tag) === 1));
    }

    /**
     * Asks, in a dry run, whether the parts of a MOV would keep a track whose language QuickTime's
     * table lacks, as {@see prepareCut()} asks before the cut, from one read of the tracks, and
     * writes nothing. A part keeps every track but the covers.
     *
     * @return Result<null>
     */
    public function checkInADryRun(string $path): Result
    {
        $extension = strtolower(FileExtension::of($path));

        return $this->streamCopy->checkBeforeTheCopy($path, $extension, function (array $streams) use ($path, $extension): Result {
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $path, '-map', '0');
            foreach (FfmpegStreamMap::coverIndexes($streams) as $index) {
                $command = $command->with('-map', '-0:' . $index);
            }

            return Result::successWithObject($command->with('part.' . $extension));
        });
    }

    /**
     * The command that cuts, with the covers out of its tracks and the flags as they are. Its
     * output template must be its final argument. A command that writes one part, as an exact cut
     * does, is not the segment muxer's, and names the muxer of an `.m4v` part with `-f`. Its part is
     * always copied again by {@see writePart()}, which attaches the covers.
     *
     * @return Result<CommandLine>
     */
    public function prepareCut(CommandLine $command, SplitSource $source, bool $segments = true): Result
    {
        $extension = strtolower(FileExtension::of($source->path));
        $arguments = [];
        foreach ($source->covers as $cover) {
            array_push($arguments, '-map', '-0:' . $cover['index']);
        }
        $prepared = $this->streamCopy->prepareSplit(self::beforeOutput($command, $arguments), $source->path, $extension)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return $prepared;
        }

        $arguments = ['-disposition:0', $source->disposition];
        if ($source->statistics !== []) {
            $streams = $this->ffprobe->streamData($source->path, true)->log($this->resultHandler, __METHOD__);
            if ($streams->isFailure()) {
                return Result::commandFailure('The tracks could not be read')->withCause($streams);
            }
            foreach (FfmpegStreamMap::outputs($prepared->getValue(), $streams->getValue()) as $output => $index) {
                foreach ($source->statistics[$index ?? -1] ?? [] as $tag) {
                    array_push($arguments, '-metadata:s:' . $output, $tag . '=');
                }
            }
        }
        if ($segments && !$source->needsASecondPass()) {
            $arguments = [...$arguments, ...self::attachArguments($source)];
        }
        // FFmpeg's muxer for an `.m4v` name holds no forced flag and no role.
        $argv = $prepared->getValue()->argv();
        if ($extension === 'm4v' && !in_array($segments ? '-segment_format' : '-f', $argv, true)) {
            array_push($arguments, $segments ? '-segment_format' : '-f', 'mp4');
        }

        return Result::successWithObject(self::beforeOutput($prepared->getValue(), $arguments));
    }

    /**
     * The file's streams as ffprobe reports them, covers included, in the order of their indexes.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function streams(string $path): Result
    {
        $streams = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);

        return $streams->isFailure() ? Result::commandFailure('The tracks could not be read')->withCause($streams) : $streams;
    }

    /**
     * Writes a part again with its chapters and its covers. A part of an exact cut is written again
     * whether it has either or not, because this copy from one input is what stores its picture and its
     * sound of one moment together, as {@see ExactCutter::writePart()} explains. `$start` and `$end` are the
     * part's in the original, counted from the start of the file, and `$exactly` says that the part is
     * one of an exact cut.
     *
     * With `$lines` the part takes the subtitle tracks it names from their own files, each in the place and
     * with the tags and the flags of the part's own. FFmpeg waits for the track written least far before it
     * reads on, and those files hold nothing but subtitles, so the picture and the sound, which come from the part alone,
     * stay together. `$isFinished` says that {@see finishPart()} was called for the part already, which adds to
     * it what it adds each time. `$pictureAt` is when the picture a later part starts on is shown, in seconds after the
     * start of the video, from which the part gets a timecode of its own where the file has one.
     *
     * @return Result<null>
     */
    public function writePart(SplitSource $source, string $partPath, string $outputPath, float $start, float $end, bool $exactly = false, ?SplitPartLines $lines = null, bool $isFinished = false, ?float $pictureAt = null): Result
    {
        $extension = strtolower(FileExtension::of($source->path));
        $finished = $isFinished ? Result::success('', LogLevel::Debug) : $this->finishPart($source, $partPath);
        if ($finished->isFailure()) {
            return $finished;
        }
        $times = $exactly && in_array($extension, VideoContainers::TRANSPORT_STREAM, true) ? $this->firstDecodingTimes($partPath) : Result::successWithArray([]);
        if ($times->isFailure()) {
            return $times;
        }
        $list = $this->scratchPath('split-chapters', 'txt');
        if (@file_put_contents(WindowsLongPath::forPhp($list), self::chapterList($source->chaptersBetween($start, $end))) === false) {
            return Result::fileSystemFailure('Could not write the chapter list: ' . $list);
        }
        try {
            $takesCovers = $source->isMp4 && $source->covers !== [];
            // The times of each file are kept, because FFmpeg would move the first line of a file of lines to the
            // start, and a part that starts later than at zero is moved there.
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                ->with('-y')
                ->withAll($lines === null ? [] : ['-copyts', '-itsoffset', sprintf('%.6F', 0.0 - $lines->partStart)])
                ->with('-i', $partPath)
                ->with('-f', 'ffmetadata', '-i', $list)
                ->withWhen($takesCovers, '-i', $source->path);
            $files = array_values(array_unique(array_column([...$lines->tracks ?? [], ...$lines->added ?? []], 'path')));
            foreach ($files as $file) {
                $command = $command->with('-itsoffset', sprintf('%.6F', $lines->pictureAt ?? 0.0), '-i', $file);
            }
            foreach ($lines === null ? ['0'] : self::indexes($lines->streams) as $index) {
                $command = $command->with('-map', $lines === null ? '0' : '0:' . $index);
            }
            foreach ($takesCovers ? $source->covers : [] as $cover) {
                $command = $command->with('-map', '2:' . $cover['index']);
            }
            $command = $command
                ->with('-map_metadata', '0', '-map_chapters', '1', '-c', 'copy', '-disposition:0', $source->disposition)
                ->withAll(self::attachArguments($source))
                ->withWhen($extension === 'm4v', '-f', 'mp4')
                ->withAll($pictureAt === null ? [] : $source->timecode?->options($pictureAt) ?? [])
                ->withWhen($exactly && $source->exactTag !== null, '-tag:v:0', (string) $source->exactTag)
                ->withAll($times->getValue())
                ->with($outputPath);
            $prepared = $this->streamCopy->prepare($command, $partPath, $extension, part: true)->log($this->resultHandler, __METHOD__);
            if ($prepared->isFailure()) {
                return $prepared;
            }
            $command = $lines === null ? $prepared->getValue() : self::withLines($prepared->getValue(), $lines, $files, $takesCovers ? 3 : 2);
            $run = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
            $run = $run->isFailureOrNoOp() ? $run : UnreadInput::failure($this->runner->output()) ?? $run;
            if ($run->isFailureOrNoOp()) {
                return Result::commandFailure('Could not write the chapters and the cover of a part')->withCause($run);
            }
            $problem = ProducedFile::problem($outputPath, 'ffmpeg wrote no part: ' . basename($outputPath));
            if ($problem !== null) {
                return Result::commandFailure($problem);
            }

            return $this->streamCopy->finish($command, $partPath, $outputPath, $extension, original: $source->path)->log($this->resultHandler, __METHOD__);
        } finally {
            $this->delete($list);
        }
    }

    /**
     * The command with each track `$lines` names taken from its own file, the inputs from `$firstInput` on, in the place of the
     * part's. What the command says of the part's own track, such as its title, it says of the output's, so that stands.
     *
     * @param list<string> $files
     */
    private static function withLines(CommandLine $command, SplitPartLines $lines, array $files, int $firstInput): CommandLine
    {
        $argv = array_slice($command->argv(), 1);
        $options = [];
        $inputOf = static fn(string $path, int $stream): string => sprintf('%d:%d', $firstInput + (int) array_search($path, $files, true), $stream);
        // An MP4's copy can leave a track out, such as one it writes chapters from, so the outputs are read from the command.
        $outputs = FfmpegStreamMap::outputs($command, $lines->streams);
        foreach ($outputs as $output => $index) {
            $track = $lines->tracks[$index ?? -1] ?? null;
            $at = $track === null ? null : array_find_key($argv, static fn(string $argument, int $position): bool => $argument === '0:' . $index && ($argv[$position - 1] ?? '') === '-map');
            if ($track === null || $at === null || $index === null) {
                continue;
            }
            $argv[$at] = $inputOf($track['path'], $track['stream']);
            $stream = array_find($lines->streams, static fn(array $stream): bool => Cast::toIntOrNull($stream['index'] ?? null) === $index) ?? [];
            array_push($options, ...self::asTheSource($stream, $output));
        }
        $command = FfmpegStreamMap::withOutputOptions($command->withoutArguments()->withAll(array_values($argv)), $options);
        // A track the part lacks comes after all of its own, the covers of an MP4 among them.
        $next = count($outputs);
        foreach ($lines->added as $track) {
            $command = self::beforeOutput($command, ['-map', $inputOf($track['path'], $track['stream']), ...self::asTheSource($track['source'], $next++)]);
        }

        return $command;
    }

    /**
     * The options that give output stream `$output` the tags and the flags of `$stream`.
     *
     * @param array<string, mixed> $stream
     * @return list<string>
     */
    private static function asTheSource(array $stream, int $output): array
    {
        $flags = self::flags($stream);

        return [...ExactCutter::tagsOf([['index' => 0] + $stream], 0, (string) $output), '-disposition:' . $output, $flags === [] ? '0' : implode('+', $flags)];
    }

    /**
     * The index of each track of a part. A cover is none, because a Matroska part gets it attached again, and
     * FFmpeg would write it as a video track.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<int>
     */
    private static function indexes(array $streams): array
    {
        $indexes = [];
        foreach ($streams as $position => $stream) {
            if (!FfmpegStreamMap::isCover($stream)) {
                $indexes[] = Cast::toIntOrNull($stream['index'] ?? null) ?? $position;
            }
        }

        return $indexes;
    }

    /**
     * Puts into a part of a MOV what FFmpeg left out of it, as {@see Mp4StreamCopy::finish()} says, once the
     * command of {@see prepareCut()} has written it. The segment muxer and an exact cut both keep the
     * tracks in the order of the file.
     *
     * @return Result<null>
     */
    public function finishPart(SplitSource $source, string $partPath): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $source->path, '-map', '0');
        foreach ($source->covers as $cover) {
            $command = $command->with('-map', '-0:' . $cover['index']);
        }

        return $this->streamCopy->finishPart($command, $source->path, $partPath, strtolower(FileExtension::of($source->path)))->log($this->resultHandler, __METHOD__);
    }

    /**
     * The options that give the first H.265 frames of an exact part their decoding times. The part's
     * Matroska file names no parameter sets, as {@see MatroskaVideoMerge::merge()} says, so FFmpeg learns
     * how many frames are shown out of order only after it gave the first frame its time, and moved the
     * frames after it to follow. As many frames as that stand before the first one shown, one frame apart.
     *
     * @return Result<list<string>>
     */
    private function firstDecodingTimes(string $partPath): Result
    {
        $streams = $this->streams($partPath);
        if ($streams->isFailure()) {
            return $streams;
        }
        $video = array_find($streams->getValue(), static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'video') ?? [];
        $early = Cast::toInt($video['has_b_frames'] ?? 0);
        $rate = Cast::toString($video['r_frame_rate'] ?? '');
        if (($video['codec_name'] ?? null) !== 'hevc' || $early < 1 || preg_match('~^([1-9]\d*)/([1-9]\d*)$~', $rate, $parts) !== 1) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        return Result::successWithArray(
            ['-bsf:v:0', sprintf('setts=pts=PTS:dts=\'if(lte(N\,%1$d)\,STARTPTS-(%1$d-N)*%2$.6F/TB\,DTS)\'', $early, (int) $parts[2] / (int) $parts[1])],
            '',
            LogLevel::Debug,
        );
    }

    /** Deletes the cover copies {@see read()} made. */
    public function discard(SplitSource $source): void
    {
        foreach ($source->covers as $cover) {
            if ($cover['file'] !== null) {
                $this->delete($cover['file']);
            }
        }
    }

    /**
     * Each cover with a file that holds its picture.
     *
     * @param list<array{index: int, file: ?string, name: string, mime: string, description: string}> $covers
     * @return Result<list<array{index: int, file: ?string, name: string, mime: string, description: string}>>
     */
    private function copyCovers(string $path, array $covers): Result
    {
        $files = [];
        foreach ($covers as $position => $cover) {
            $covers[$position]['file'] = $files[] = $file = $this->scratchPath('split-cover', self::pictureExtension($cover['name']));
            $run = $this->runner->run(
                $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                    ->with('-y', '-i', $path, '-map', '0:' . $cover['index'], '-c', 'copy', '-frames:v', '1', '-f', 'image2', '-update', '1', $file),
            )->log($this->resultHandler, __METHOD__);
            if ($run->isFailureOrNoOp() || !is_file(WindowsLongPath::forPhp($file))) {
                foreach ($files as $copied) {
                    $this->delete($copied);
                }

                return Result::commandFailure('Could not copy the cover ' . LogText::name($cover['name']))->withCause($run);
            }
        }

        return Result::successWithArray($covers);
    }

    /**
     * The options that attach a Matroska file's covers, after the attachments of its first input.
     *
     * @return list<string>
     */
    private static function attachArguments(SplitSource $source): array
    {
        $arguments = [];
        $attachment = $source->attachments;
        foreach ($source->covers as $cover) {
            if ($cover['file'] === null) {
                continue;
            }
            array_push($arguments, '-attach', $cover['file']);
            foreach (['filename' => $cover['name'], 'mimetype' => $cover['mime'], 'title' => $cover['description']] as $tag => $value) {
                if ($value !== '') {
                    array_push($arguments, '-metadata:s:t:' . $attachment, $tag . '=' . $value);
                }
            }
            $attachment++;
        }

        return $arguments;
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return array{index: int, file: ?string, name: string, mime: string, description: string}
     */
    private static function cover(int $index, string $codec, array $tags, int $position): array
    {
        [$mime, $extension] = self::PICTURE_TYPES[$codec] ?? ['image/jpeg', 'jpg'];
        $name = trim(Cast::toString($tags['filename'] ?? ''));
        $type = trim(Cast::toString($tags['mimetype'] ?? ''));

        return [
            'index' => $index,
            'file' => null,
            'name' => $name !== '' ? $name : 'cover' . ($position === 0 ? '' : (string) ($position + 1)) . '.' . $extension,
            'mime' => $type !== '' ? $type : $mime,
            'description' => Cast::toString($tags['title'] ?? ''),
        ];
    }

    /** The extension of a picture's name, when it is one, because a name of the file's own can hold any character. */
    private static function pictureExtension(string $name): string
    {
        $extension = strtolower(FileExtension::of($name));

        return in_array($extension, array_column(self::PICTURE_TYPES, 1), true) ? $extension : 'img';
    }

    /**
     * @param array<string, mixed> $stream
     * @return list<string>
     */
    private static function flags(array $stream): array
    {
        $flags = [];
        foreach (is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [] as $flag => $value) {
            if (Cast::toBool($value)) {
                $flags[] = (string) $flag;
            }
        }

        return $flags;
    }

    /** @param list<array{start: float, end: float, title: string}> $chapters */
    private static function chapterList(array $chapters): string
    {
        $list = ";FFMETADATA1\n";
        foreach ($chapters as $chapter) {
            $list .= sprintf(
                "[CHAPTER]\nTIMEBASE=1/1000\nSTART=%d\nEND=%d\n",
                (int) round($chapter['start'] * 1000),
                (int) round($chapter['end'] * 1000),
            );
            if ($chapter['title'] !== '') {
                $list .= 'title=' . (string) preg_replace('/[=;#\\\\\n\r]/', '\\\\$0', $chapter['title']) . "\n";
            }
        }

        return $list;
    }

    /** @param list<string> $arguments */
    private static function beforeOutput(CommandLine $command, array $arguments): CommandLine
    {
        $argv = $command->argv();

        return $command->withoutArguments()
            ->withAll(array_slice($argv, 1, -1))->withAll($arguments)->with($argv[count($argv) - 1]);
    }

    private function scratchPath(string $name, string $extension): string
    {
        return $this->scratch->getProcessTempDir() . '/' . $name . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
    }

    private function delete(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove a temporary file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }
    }
}
