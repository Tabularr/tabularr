<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Dvd\DvdVobPacks;
use App\MediaProcessing\Subtitles\Extraction\Matroska\IndexedFiles;
use App\MediaProcessing\Subtitles\Extraction\Matroska\IndexedSubtitleRead;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MatroskaSubtitleFrame;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MatroskaSubtitleIndex;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MatroskaSubtitleTrack;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MkvExtractFormat;

/**
 * The one reader of the subtitle tracks inside a video: every read of an embedded subtitle track,
 * by a task, the embedded text cache, the Edit step, or the subtitle viewer, goes through it, and
 * `SubtitleTrackReadsGoThroughTheReaderRule` fails a command line that extracts or streams a
 * subtitle track anywhere else.
 *
 * A Matroska track is read by its index where {@see MatroskaSubtitleIndex} finds a position for every
 * block, and written as mkvextract writes it, byte for byte ({@see MkvExtractFormat}). Otherwise
 * mkvextract reads the whole file as before, so a caller never knows which way ran. Every other
 * container, and the codecs and clocks the index way does not write, are read by the tool that read
 * them before, over the whole file. Each read logs which way ran and why.
 *
 * The VobSub tracks of a DVD's VOB file whose IFO file is known are read by this class itself, over
 * the whole file, because no tool writes them with the colors and the language the IFO holds.
 *
 * A caller that runs a tool its own way, with a limit on what it writes or a stop when a task moves
 * the video, hands over how to run the tool, and the reader builds the command line.
 *
 * It is non-final so a test of a caller can see what it asks for.
 */
class EmbeddedSubtitleReader
{
    private readonly HostPlatform $platform;

    /** A test states the platform, and every other caller reads the running one. */
    public function __construct(
        private readonly MatroskaSubtitleIndex $index,
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $runner,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Writes subtitle tracks of an MKV into files as `mkvextract tracks` writes them, by the index
     * where it holds every block, and with mkvextract over the whole file otherwise. A VobSub track
     * named `x.idx` is written to `x.idx` and `x.sub`, as mkvextract writes it.
     *
     * @param array<int, string> $files each track's file, by mkvmerge's id of the track
     * @param null|\Closure(CommandLine): Result<mixed> $run runs mkvextract when the whole file is
     *     read, and runs it with this reader's runner when null
     * @param int $maxBytes the most bytes the tracks may hold, past which the index way leaves the
     *     read to mkvextract, whose run the caller stops at that size
     * @param bool $onlyByIndex whether tracks the index does not hold are left unread, for a page that waits
     *     for the answer and has another process read the whole file. The failure is a notice.
     * @return Result<null>
     */
    public function extractMatroskaTracks(string $mkvPath, array $files, ?\Closure $run = null, int $maxBytes = PHP_INT_MAX, bool $onlyByIndex = false): Result
    {
        $started = $this->clock->now();
        $written = new IndexedFiles($files);
        $newlines = MkvExtractFormat::windowsNewlines($this->platform->isWindows(), getenv('MTX_ALWAYS_USE_UNIX_NEWLINES'));
        $read = $this->index->read(
            $mkvPath,
            array_keys($files),
            fn(array $tracks): bool => $this->startFiles($written, $tracks, $newlines),
            fn(int $id, MatroskaSubtitleFrame $frame): bool => $this->addFrame($written, $id, $frame),
            $maxBytes,
        );
        if ($read->tracks !== null) {
            foreach ($read->tracks as $id => $track) {
                $writer = $written->writer($id);
                $end = $writer?->finish();
                if ($end === null) {
                    $read = IndexedSubtitleRead::notByTheIndex('two lines of track ' . $id . ' share a ReadOrder, which mkvextract puts in no set order', $read->bytesRead);
                    break;
                }
                if (!$this->append($written, $id, $end) || !$this->writeVobSubIndex($written, $id)) {
                    break;
                }
            }
        }
        $written->close();
        $failure = $written->failure;
        if ($failure !== null) {
            $written->delete();

            return $failure;
        }
        $tracks = CountFormatter::withNoun(count($files), 'subtitle track', 'subtitle tracks');
        if ($read->tracks !== null) {
            $this->logger->info('Read ' . $tracks . ' of ' . LogText::path($mkvPath) . ' by its index: '
                . CountFormatter::withNoun($read->blocks, 'block', 'blocks') . ' and '
                . (new ByteFormatter())->format($read->bytesRead) . ' read in ' . $this->millisecondsSince($started) . ' ms.', LogCategory::forClass(self::class));

            return Result::success();
        }
        $written->delete();
        if ($onlyByIndex) {
            return Result::commandFailure('The index of the video does not hold every block of the track, because ' . ($written->notByTheIndex ?? $read->reason) . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->info('Reading ' . $tracks . ' of ' . LogText::path($mkvPath) . ' with mkvextract over the whole file, because '
            . ($written->notByTheIndex ?? $read->reason) . '.', LogCategory::forClass(self::class));
        $command = $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with('tracks', $mkvPath);
        foreach ($files as $id => $file) {
            $command = $command->with($id . ':' . $file);
        }

        return $this->ran($command, $run);
    }

    /**
     * Writes VobSub tracks of a DVD's VOB file into `.idx` files, each with its `.sub` file beside
     * it, with the colors and the language the DVD's IFO file gives each. The `.sub` file holds the
     * track's packs as the VOB holds them. A picture whose start the VOB cuts off is left out.
     *
     * @param list<array{stream: DvdSubtitleStream, file: string}> $tracks each track and its `.idx` file
     * @return Result<null>
     */
    public function extractDvdTracks(string $vobPath, array $tracks): Result
    {
        $started = $this->clock->now();
        $entries = [];
        $handles = [];
        $files = [];
        $failure = null;
        $vob = @fopen(WindowsLongPath::forPhp($vobPath), 'rb');
        if ($vob === false) {
            return Result::fileSystemFailure('Could not open the VOB file: ' . LogText::path($vobPath))->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($tracks as $track) {
            $substream = $track['stream']->substream;
            $sub = substr($track['file'], 0, -4) . '.sub';
            $handle = @fopen(WindowsLongPath::forPhp($sub), 'wb');
            if ($handle === false) {
                $failure = $sub;
                break;
            }
            array_push($files, $sub, $track['file']);
            $handles[$substream] = $handle;
            $entries[$substream] = [];
        }
        $written = array_fill_keys(array_keys($handles), 0);
        if ($failure === null) {
            foreach (DvdVobPacks::subtitles($vob, array_keys($handles)) as [$substream, $pack, $time]) {
                if ($time !== null) {
                    $entries[$substream][] = DvdSubtitleStream::indexEntry($time, $written[$substream]);
                } elseif ($entries[$substream] === []) {
                    continue;
                }
                if (@fwrite($handles[$substream], $pack) !== strlen($pack)) {
                    $failure = $vobPath;
                    break;
                }
                $written[$substream] += strlen($pack);
            }
        }
        fclose($vob);
        foreach ($handles as $handle) {
            fclose($handle);
        }
        foreach ($failure === null ? $tracks : [] as $track) {
            $index = $track['stream']->indexHeader() . implode('', $entries[$track['stream']->substream]);
            if (@file_put_contents(WindowsLongPath::forPhp($track['file']), $index) !== strlen($index)) {
                $failure = $track['file'];
                break;
            }
        }
        if ($failure !== null) {
            foreach ($files as $file) {
                if (is_file(WindowsLongPath::forPhp($file))) {
                    @unlink(WindowsLongPath::forPhp($file));
                }
            }

            return Result::fileSystemFailure('Could not write the VobSub tracks of ' . LogText::path($vobPath) . ' into the temp folder: '
                . PhpErrorMessage::last('the write came back short'))->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->info('Read ' . CountFormatter::withNoun(count($tracks), 'VobSub track', 'VobSub tracks') . ' of ' . LogText::path($vobPath)
            . ' with the colors of its IFO file over the whole file in ' . $this->millisecondsSince($started) . ' ms.', LogCategory::forClass(self::class));

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Copies subtitle tracks of an MKV into the MKV `$into` with mkvmerge, each moved back by
     * `$clockStart` seconds in whole milliseconds, so a track read from it counts from 0. mkvmerge
     * numbers the copied tracks from 0 in the order of their ids, and leaves out a line that would
     * start before 0.
     *
     * @param list<int> $ids
     * @param null|\Closure(CommandLine): Result<mixed> $run
     * @return Result<null>
     */
    public function copyMatroskaTracksFromZero(string $mkvPath, array $ids, float $clockStart, string $into, ?\Closure $run = null): Result
    {
        sort($ids);
        $this->logger->info('Copying ' . CountFormatter::withNoun(count($ids), 'subtitle track', 'subtitle tracks') . ' of ' . LogText::path($mkvPath)
            . ' with mkvmerge over the whole file, because its clock does not start at 0.', LogCategory::forClass(self::class));
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-q', '-o', $into, '-D', '-A', '-B', '-M', '--no-chapters', '--no-global-tags', '--subtitle-tracks', implode(',', $ids));
        foreach ($ids as $id) {
            $command = $command->with('--sync', $id . ':' . (int) -round($clockStart * 1000));
        }

        return $this->ran($command->with($mkvPath), $run);
    }

    /**
     * Writes subtitle streams of any container into files with ffmpeg, which reads the whole file.
     *
     * @param list<string> $inputOptions what comes before `-i`, such as `-y` or the options of a clock
     * @param list<array{map: string, codec: string, file: string, options?: list<string>}> $outputs
     *     each stream's `-map` value, the codec it is written with, its file, and the options that
     *     come between the codec and the file, such as a muxer
     * @param string $because why ffmpeg reads these streams, a clause that follows "because"
     * @param null|\Closure(CommandLine): Result<mixed> $run
     * @return Result<null>
     */
    public function extractWithFfmpeg(string $path, array $inputOptions, array $outputs, string $because, ?\Closure $run = null): Result
    {
        $this->logger->info('Reading ' . CountFormatter::withNoun(count($outputs), 'subtitle track', 'subtitle tracks') . ' of ' . LogText::path($path)
            . ' with ffmpeg over the whole file, because ' . $because . '.', LogCategory::forClass(self::class));
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with(...$inputOptions)->with('-i', $path);
        foreach ($outputs as $output) {
            $command = $command->with('-map', $output['map'], '-c:s', $output['codec'], ...($output['options'] ?? []))->with($output['file']);
        }

        return $this->ran($command, $run);
    }

    /**
     * The text of subtitle stream `$ordinal`, counted among the subtitle streams from 0, as the ffmpeg
     * muxer `$muxer` writes it, read with ffmpeg over the whole file.
     *
     * @return Result<string>
     */
    public function readWithFfmpeg(string $path, int $ordinal, string $muxer, int $maxBytes): Result
    {
        $this->logger->info('Reading subtitle ' . ($ordinal + 1) . ' of ' . LogText::path($path)
            . ' with ffmpeg over the whole file, because it is not a Matroska file.', LogCategory::forClass(self::class));
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-loglevel', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:s:' . $ordinal)
            ->with('-f', $muxer, 'pipe:1');
        $ran = $this->runner->run($command, logDebug: false, maxOutputBytes: $maxBytes)->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return $ran;
        }

        return Result::successWithString($this->runner->stdout());
    }

    /**
     * The command that streams subtitle stream `$ordinal`, counted among the subtitle streams from
     * 0, to its standard output as the ffmpeg muxer `$muxer` writes it, for the subtitle viewer, which
     * sends what it writes to the browser as it comes. ffmpeg reads the whole file.
     *
     * @param bool $copy whether the packets are copied as they are, which a picture codec needs
     * @param bool $noMuxDelay whether the muxer adds no delay, which the times of an MPEG-TS need
     */
    public function streamCommand(string $path, int $ordinal, string $muxer, bool $copy, bool $noMuxDelay, int $maxBytes): CommandLine
    {
        $this->logger->debug('Streaming subtitle ' . ($ordinal + 1) . ' of ' . LogText::path($path) . ' as ' . $muxer
            . ' with ffmpeg over the whole file, because the viewer takes what ffmpeg writes.', LogCategory::forClass(self::class));

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:s:' . $ordinal)
            ->withWhen($copy, '-c:s', 'copy')
            ->withWhen($noMuxDelay, '-muxdelay', '0', '-muxpreload', '0')
            // ffmpeg ends at the size itself, because on Windows it writes ahead of a browser that reads slowly.
            ->with('-fs', (string) $maxBytes)
            ->with('-f', $muxer, 'pipe:1');
    }

    /**
     * Creates each track's file with the bytes its format starts with and keeps it open to add each
     * block. False stops the read, with the failure kept.
     *
     * Every file is one mkvextract would write: a task's output temp file, which FileTransfer places
     * from, or a file of the embedded text cache or of a work folder under the data root. So it is
     * created where the caller names, as mkvextract creates it, and never in a library folder. A
     * VobSub track's `.sub` file is created here and its `.idx` file once every block is read, as
     * mkvextract creates them.
     *
     * Two tracks that would be written to one file are left to mkvextract, which writes such tracks
     * into that file together.
     *
     * @param array<int, MatroskaSubtitleTrack> $tracks
     */
    private function startFiles(IndexedFiles $written, array $tracks, bool $windowsNewlines): bool
    {
        $writers = [];
        $paths = [];
        foreach ($tracks as $id => $track) {
            $writer = MkvExtractFormat::for($track, $windowsNewlines);
            $files = $writer?->files($written->file($id), $this->platform->isWindows());
            if ($writer === null || $files === null) {
                $written->leaveToTheWholeFile('the index way does not know the file names mkvextract gives track ' . $id);

                return false;
            }
            foreach ($files as $file) {
                $key = $this->platform->isWindows() ? strtolower(str_replace('\\', '/', $file)) : $file;
                if (isset($paths[$key])) {
                    $written->leaveToTheWholeFile('tracks ' . $paths[$key] . ' and ' . $id . ' are written to one file');

                    return false;
                }
                $paths[$key] = $id;
            }
            $writers[$id] = [$writer, $files];
        }
        foreach ($writers as $id => [$writer, $files]) {
            error_clear_last();
            // mkvextract writes over a file of the same name, so the reader does too.
            $handle = @fopen(WindowsLongPath::forPhp($files[0]), 'wb');
            if ($handle === false) {
                $written->fail(Result::fileSystemFailure('Could not write subtitle track ' . $id . ' to ' . LogText::path($files[0]) . ': '
                    . PhpErrorMessage::last('it cannot be created'))->withCategory(LogCategory::forClass(self::class)));

                return false;
            }
            $written->opened($id, $writer, $handle, $files);
            if (!$this->append($written, $id, $writer->start())) {
                return false;
            }
        }

        return true;
    }

    /** Adds a block to its track's file. False stops the read, with the failure or the reason kept. */
    private function addFrame(IndexedFiles $written, int $id, MatroskaSubtitleFrame $frame): bool
    {
        $bytes = $written->writer($id)?->frame($frame);
        if ($bytes === null) {
            $written->leaveToTheWholeFile('a block of track ' . $id . ' is one mkvextract writes in no set way');

            return false;
        }

        return $this->append($written, $id, $bytes);
    }

    /** Writes a VobSub track's `.idx` file, which mkvextract writes once every block is read. False with the failure kept. */
    private function writeVobSubIndex(IndexedFiles $written, int $id): bool
    {
        $index = $written->writer($id)?->vobSubIndex();
        $file = $written->writer($id)?->files($written->file($id), $this->platform->isWindows())[1] ?? null;
        if ($index === null || $file === null) {
            return true;
        }
        error_clear_last();
        if (@file_put_contents(WindowsLongPath::forPhp($file), $index) !== strlen($index)) {
            $written->fail(Result::fileSystemFailure('Could not write the index of subtitle track ' . $id . ' to ' . LogText::path($file) . ': '
                . PhpErrorMessage::last('the write came back short'))->withCategory(LogCategory::forClass(self::class)));

            return false;
        }

        return true;
    }

    /** Adds bytes to a track's file. False stops the read, with the failure kept. */
    private function append(IndexedFiles $written, int $id, string $bytes): bool
    {
        if ($bytes === '' || $written->append($id, $bytes)) {
            return true;
        }
        $written->fail(Result::fileSystemFailure('Could not write subtitle track ' . $id . ' to ' . LogText::path($written->file($id)) . ': '
            . PhpErrorMessage::last('the write came back short'))->withCategory(LogCategory::forClass(self::class)));

        return false;
    }

    /**
     * @param null|\Closure(CommandLine): Result<mixed> $run
     * @return Result<null>
     */
    private function ran(CommandLine $command, ?\Closure $run): Result
    {
        if ($run !== null) {
            $result = $run($command);

            return $result->isFailure() ? $result : Result::success('', LogLevel::Debug);
        }
        $result = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        $result = $result->isFailure() ? $result : UnreadInput::failure($this->runner->output()) ?? $result;

        return $result->isFailure() ? $result : Result::success('', LogLevel::Debug);
    }

    private function millisecondsSince(float $started): int
    {
        return (int) round(($this->clock->now() - $started) * 1000);
    }
}
