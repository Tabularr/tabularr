<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use App\MediaProcessing\Joining\JoinedParts;
use App\MediaProcessing\Joining\PartJoiner;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** The join is one mkvmerge append, checked before anything uses it, against scripted tools. */
final class PartJoinerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;

    /** @var list<array<string, mixed>> The cover streams of the joined file. */
    private array $pictures = [];

    /** @var list<array{string, string}> The file each copy's properties came from, and the copy's text. */
    private array $restored = [];

    /** @var list<list<string>> Each command's arguments after the program. */
    private array $commands = [];

    /** @var array<string, float> Each file's length in seconds, by basename, and `output` for the joined one. */
    private array $lengths = ['M - cd1.mkv' => 10.0, 'M - cd2.mkv' => 8.0, 'M - cd1.mp4' => 10.0, 'M - cd2.mp4' => 8.0, 'output' => 18.05];

    /** @var array<string, string> The chapter XML mkvextract writes, by basename. */
    private array $chapters = [];

    /** @var list<string> The track types mkvmerge reads back from the output. */
    private array $outputTypes = ['video', 'audio'];

    private int $exitCode = 0;
    private string $toolOutput = '';

    /** @var Result<null>|null */
    private ?Result $mkvMergeResult = null;

    private string $writtenChapters = '';

    /** @var list<string> The options part 1 gives. */
    private array $options = [];

    private bool $tracksCanBeRead = true;

    /** @var array<string, int> The text tracks MediaInfo lists, by basename. */
    private array $textTracks = [];

    /** @var list<list<array<string, mixed>>> The attachments mkvmerge lists in each part. */
    private array $attachments = [];

    /** @var list<float> The keyframes of the joined file. */
    private array $keyframes = [0.0, 4.0, 8.0, 12.0];

    /** Where the video of the joined file starts, in seconds. */
    private float $videoStart = 0.0;

    /** Where the video of a trimmed file starts in it, in seconds, which is with the file for a stretch cut at its mark. */
    private float $trimmedVideoStart = 0.0;

    /** @var list<string> What the join itself noted in the log. */
    private array $notes = [];

    /** The part of a trimmed file's reading that a time limit ends, "pictures" or "length", or ''. */
    private string $stoppedReading = '';

    /** @var array<string, float> Where a part starts in its own times, by its file name, for one that starts later than at zero. */
    private array $fileStarts = [];

    /** @var array<string, int> How many video tracks MediaInfo reads in a part, by its file name. */
    private array $videoTracks = [];

    /** The container mkvmerge finds in each part. */
    private string $container = 'Matroska';

    /** Whether the edit that gives the trimmed file its tracks' properties breaks it. */
    private bool $tracksBreak = false;

    /** @var list<float>|null The times of the pictures of a trimmed file, or null when FFprobe cannot read them. */
    private ?array $trimmedPictures = [4.92, 4.96, 5.021, 5.061];

    /** @var list<float>|null The keyframes among those pictures, or null for the first one after a mark at 5 seconds. */
    private ?array $trimmedKeyframes = null;

    /** Counts the frames of the parts and of the joined file, or null for parts whose frames are not counted. */
    private ?Mp4VideoEnd $videoEnd = null;

    private ?\App\MediaProcessing\Joining\StretchLeadingPictures $takesOut = null;

    private ?\App\MediaProcessing\Splitting\LeadingPictures $leading = null;

    /** The ranges mkvmerge was told to cut on keyframes, or '' before it was. */
    private string $ranges = '';

    /** How far each stretch cut on keyframes steps back into the one before it, in seconds. */
    private float $overlap = 0.0;

    /** @var list<array{int, float, bool}> The packets of the picture, track 0, and of the sound, track 1, of a trimmed file, as it stores them. */
    private array $trimmedPackets = [];

    /** @var list<array{string, float}> Each stretch whose lines were ended, and where. */
    private array $lineEnds = [];

    private bool $linesCanBeEnded = true;

    /** @var list<string> What the join itself warned of in the log. */
    private array $warnings = [];

    /** @var list<array{float, float}> Each window the keyframes were read in. */
    private array $windows = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('part-joiner');
        mkdir($this->folder . '/.tmp');
        foreach (['M - cd1.mkv', 'M - cd2.mkv', 'M - cd1.mp4', 'M - cd2.mp4'] as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
        $this->chapters['output'] = self::chapterXml(['00:00:00.021000000', '00:00:10.026000000']);
    }

    public function testThePartsAreAppendedInOrderWithAChapterAtEachStart(): void
    {
        $joined = $this->joined(['M - cd1.mkv', 'M - cd2.mkv']);

        $temp = $joined->tempPath;
        self::assertSame([
            '-o', $temp, '--generate-chapters', 'when-appending', '--generate-chapters-name-template', 'Part <NUM>',
            '--no-chapters', $this->folder . '/M - cd1.mkv', '+', '--no-chapters', $this->folder . '/M - cd2.mkv',
        ], $this->commands[0]);
        self::assertSame([0.0, 10.026], $joined->starts, 'part 1 starts at zero whatever mkvmerge wrote');
        self::assertSame([], $joined->warnings);
        self::assertEqualsWithDelta(10.026, $joined->lengthOf(0), 0.0001);
        self::assertEqualsWithDelta(8.024, $joined->lengthOf(1), 0.0001);
        self::assertSame('', $this->writtenChapters, 'parts without chapters keep the ones mkvmerge wrote');
        self::assertSame(['M - cd1.1.mkv'], self::namesIn($this->folder . '/.tmp'), 'the chapter files are gone');
    }

    /** Part 1 gives the tracks what mkvmerge does not read from it, and the parts after it nothing. */
    public function testPart1GivesTheJoinedTracksTheirTitlesAndFlags(): void
    {
        $this->options = ['--track-name', '1:English', '--default-track-flag', '1:0'];

        $joined = $this->joined(['M - cd1.mp4', 'M - cd2.mp4']);

        self::assertSame([
            '-o', $joined->tempPath, '--generate-chapters', 'when-appending', '--generate-chapters-name-template', 'Part <NUM>',
            '--track-name', '1:English', '--default-track-flag', '1:0', '--no-chapters', $this->folder . '/M - cd1.mp4',
            '+', '--no-chapters', $this->folder . '/M - cd2.mp4',
        ], $this->commands[0]);
    }

    /** A join would clear what could not be read. */
    public function testPartsWhoseTracksCannotBeReadAreNotJoined(): void
    {
        $this->tracksCanBeRead = false;
        $this->assertFails('Could not read the tracks of part 1');
        self::assertSame([], $this->commands);

        $identified = $this->joiner()->identify([1 => $this->folder . '/M - cd1.mkv']);
        self::assertTrue($identified->isFailure());
        self::assertSame('Could not read the tracks of part 1', $identified->getMessage());
    }

    /** Every part of an MP4 has the cover, and the joined file has it once. */
    public function testAnAttachmentAnEarlierPartHasIsLeftOut(): void
    {
        $cover = static fn(int $id, int $size = 248): array => ['id' => $id, 'file_name' => 'cover.jpg', 'content_type' => 'image/jpeg', 'description' => '', 'size' => $size];
        $font = ['id' => 2, 'file_name' => 'a.ttf', 'content_type' => 'font/ttf', 'description' => '', 'size' => 9];

        $this->attachments = [[$cover(1)], [$cover(1)]];
        $this->joined(['M - cd1.mp4', 'M - cd2.mp4']);
        self::assertSame(['+', '--no-attachments', '--no-chapters'], array_slice($this->joinCommand(), -4, 3));

        $this->attachments = [[$cover(1)], [$cover(1), $font]];
        $this->joined(['M - cd1.mp4', 'M - cd2.mp4']);
        self::assertSame(['+', '--attachments', '2', '--no-chapters'], array_slice($this->joinCommand(), -5, 4));

        $this->attachments = [[$cover(1)], [$cover(1, 300), $font]];
        $this->joined(['M - cd1.mp4', 'M - cd2.mp4']);
        self::assertSame(['+', '--no-chapters'], array_slice($this->joinCommand(), -3, 2), 'another cover is kept');
    }

    /** mkvmerge says nothing of a track it cannot read, such as QuickTime text. */
    public function testATrackOfAPartThatIsNotInTheJoinedFileIsNamed(): void
    {
        self::assertSame('', $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->leftOut);

        $this->textTracks = ['M - cd2.mkv' => 2];
        self::assertSame('mkvmerge left out 2 subtitle tracks.', $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->leftOut);

        // It read no video in a VOB whose stream map it could not follow, and the joined file held the sound alone.
        $this->videoTracks = ['M - cd1.mkv' => 1, 'M - cd2.mkv' => 1];
        self::assertSame('mkvmerge left out 1 video track.', $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->leftOut);
        $this->textTracks = ['M - cd1.mkv' => 1];
        self::assertSame('mkvmerge left out 1 video track and 1 subtitle track.', $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->leftOut);
    }

    public function testAPartsOwnChaptersAreWrittenIntoTheOutput(): void
    {
        $this->chapters['M - cd2.mkv'] = self::chapterXml(['00:00:03.000000000']);

        $joined = $this->joined(['M - cd1.mkv', 'M - cd2.mkv'], chaptersIn: [2]);

        self::assertStringContainsString('00:00:13.026000000', $this->writtenChapters);
        self::assertStringContainsString('<ChapterString>Part 1</ChapterString>', $this->writtenChapters);
        self::assertSame([$joined->tempPath, '--chapters', $joined->tempPath . '.chapters.xml.tabularr-part'], array_last($this->commands));
        self::assertSame(['M - cd1.1.mkv'], self::namesIn($this->folder . '/.tmp'));
    }

    /**
     * A Matroska part 1 whose own times start three hours in, as a copy of a recording can, is moved to
     * start at zero, because mkvmerge keeps its times and the subtitles and the chapters of part 2 then
     * stood three hours late. mkvmerge moves every other container itself, whatever its extension says,
     * and each part it appends. A part's own chapters are in its own times, so they count from its start.
     */
    public function testAPartThatStartsHoursInIsJoinedFromZeroAndItsChaptersCountFromItsStart(): void
    {
        $this->fileStarts = ['M - cd1.mkv' => 10799.979, 'M - cd2.mkv' => 7200.5];
        $this->chapters['M - cd1.mkv'] = self::chapterXml(['03:00:04.979000000']);
        $this->chapters['M - cd2.mkv'] = self::chapterXml(['02:00:00.400000000', '02:00:03.500000000']);
        foreach (['Matroska' => ['--sync', '0:-10799979', '--sync', '1:-10799979', '--no-chapters'], 'MPEG transport stream' => ['--no-chapters', $this->folder . '/M - cd1.mkv', '+', '--no-chapters', $this->folder . '/M - cd2.mkv']] as $container => $options) {
            $this->container = $container;
            $this->commands = [];
            $this->joined(['M - cd1.mkv', 'M - cd2.mkv'], chaptersIn: [1, 2]);

            self::assertSame($options, array_slice($this->joinCommand(), 6, 5), $container);
            self::assertStringContainsString('00:00:05.000000000', $this->writtenChapters);
            self::assertStringContainsString('00:00:10.026000000', $this->writtenChapters, 'a chapter before the start stands at it');
            self::assertStringContainsString('00:00:13.026000000', $this->writtenChapters);
        }
    }

    /** mkvextract reads Matroska alone, so an MP4's chapters come from ffprobe. */
    public function testAnMp4PartsChaptersComeFromFfprobe(): void
    {
        $this->joined(['M - cd1.mp4', 'M - cd2.mp4'], chaptersIn: [1]);

        self::assertStringContainsString('<ChapterString>From ffprobe</ChapterString>', $this->writtenChapters);
        self::assertSame(1, count(array_filter($this->commands, static fn(array $command): bool => in_array('chapters', $command, true))), 'mkvextract reads the output alone');
    }

    public function testAWarningIsCarriedAndDoesNotFailTheJoin(): void
    {
        $this->exitCode = 1;
        $this->toolOutput = "Progress: 5%\r\nWarning: The track number 0 from the file '{$this->folder}/M - cd2.mkv' can probably not be appended correctly."
            . " The author of this program will probably not give support for playback issues with the resulting file.\r\nMultiplexing took 0 seconds.\r\n";

        self::assertSame(
            ["The track number 0 from the file 'M - cd2.mkv' can probably not be appended correctly."],
            $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->warnings,
        );
    }

    public function testAWarningExitWithNoWarningLineIsStillAWarning(): void
    {
        $this->exitCode = 1;

        self::assertSame(['mkvmerge finished with warnings.'], $this->joined(['M - cd1.mkv', 'M - cd2.mkv'])->warnings);
    }

    public function testARefusedJoinLeavesNoOutput(): void
    {
        $this->mkvMergeResult = Result::commandFailure('mkvmerge failed with exit code 2: the formats do not match');
        $this->assertFails('mkvmerge could not join the parts');
    }

    public function testAnOutputWithOtherTracksIsDeleted(): void
    {
        $this->outputTypes = ['video'];
        $this->assertFails('The joined file does not have the tracks of part 1');
    }

    public function testAnOutputOfTheWrongLengthIsDeleted(): void
    {
        $this->lengths['output'] = 15.9;
        $this->assertFails('The joined file is 0:15 long and the parts are 0:18 together');
    }

    public function testAnOutputWithoutAMarkForEachPartIsDeleted(): void
    {
        $this->chapters['output'] = self::chapterXml(['00:00:00.000000000']);
        $this->assertFails('mkvmerge marked 1 part starts for 2 parts');
    }

    public function testAPartWhoseLengthCannotBeReadIsNotJoined(): void
    {
        unset($this->lengths['M - cd2.mkv']);
        $this->assertFails("Could not read the length of a part\n" . PathNormalizer::forDisplay($this->folder . '/M - cd2.mkv'));
        self::assertSame([], $this->commands);
    }

    /** The latest start of a later part allows for the most a join may be off the parts' lengths. */
    public function testTheLatestStartsAllowForTheMostAJoinMayBeOff(): void
    {
        $this->lengths['M - cd1.mkv'] = 100.0;
        $starts = $this->joiner()->latestStarts([$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv']);

        self::assertTrue($starts->isSuccess(), $starts->getMessage());
        self::assertSame([0.0, 102.0], $starts->getValue());

        unset($this->lengths['M - cd2.mkv']);
        self::assertTrue($this->joiner()->latestStarts([$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'])->isFailure());
        self::assertSame([], $this->commands);
    }

    /** The lengths can still add up, and a warning alone would leave the join in Staged Files. */
    public function testAPartThatCouldNotBeReadToItsEndIsNotJoined(): void
    {
        $this->exitCode = 1;
        $this->toolOutput = 'Warning: This usually indicates a damaged file structure. The file will not be processed further.';

        $this->assertFails("The source could not be read to its end\nThis usually indicates a damaged file structure. The file will not be processed further.");
    }

    /** A join that lost the end of a part is made again from an MKV of each MP4 part, and the MKVs are gone after it. */
    public function testPartsThatLoseTheEndOfTheirVideoAreJoinedFromAnMkvOfEach(): void
    {
        $this->options = ['--track-name', '1:English'];
        $this->videoEnd = $this->countsOf([self::framesMissing(), Result::success()]);

        $joined = $this->joined(['M - cd1.mp4', 'M - cd2.mp4']);

        $writes = array_values(array_filter($this->commands, static fn(array $command): bool => $command[0] === '-o'));
        self::assertCount(4, $writes);
        self::assertSame(['-o', $writes[1][1], '--track-name', '1:English', $this->folder . '/M - cd1.mp4'], $writes[1]);
        self::assertSame($this->folder . '/M - cd2.mp4', array_last($writes[2]));
        self::assertSame(['--no-chapters', $writes[1][1], '+', '--no-chapters', $writes[2][1]], array_slice($writes[3], -5));
        self::assertSame($writes[3][1], $joined->tempPath);
        self::assertSame([basename($joined->tempPath)], self::namesIn($this->folder . '/.tmp'), 'the first join and the MKVs of the parts are gone');
    }

    /**
     * @param list<Result<null>> $counts what each count of the joined frames answers
     * @param Result<string> $copy how the MKV of each part ends
     */
    #[DataProvider('joinsThatStayShort')]
    public function testAJoinThatStillLacksFramesIsNotKept(array $counts, Result $copy, string $message): void
    {
        $this->videoEnd = $this->countsOf($counts, $copy);

        $result = $this->join(['M - cd1.mp4', 'M - cd2.mp4'], []);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], self::namesIn($this->folder . '/.tmp'));
    }

    /** @return iterable<string, array{list<Result<null>>, Result<string>, string}> */
    public static function joinsThatStayShort(): iterable
    {
        yield 'frames are missing from the second join too' => [[self::framesMissing(), self::framesMissing()], Result::successWithString(''), '51 frames are missing'];
        yield 'an MKV of a part cannot be written' => [[self::framesMissing()], Result::commandFailure('The disk is full'), '51 frames are missing'];
        yield 'a time limit ends the MKV of a part' => [[self::framesMissing()], self::stopped(), self::stopped()->getMessage()];
    }

    /** @return Result<never> */
    private static function framesMissing(): Result
    {
        return Result::commandFailure('51 frames are missing')->withFailureReason(MkvConversionFailure::FramesMissing);
    }

    /**
     * @param list<Result<null>> $counts
     * @param Result<string>|null $copy how the check of each MKV of a part ends when it fails
     */
    private function countsOf(array $counts, ?Result $copy = null): Mp4VideoEnd
    {
        $end = self::createStub(Mp4VideoEnd::class);
        $end->method('concerns')->willReturn(true);
        $end->method('ofParts')->willReturnOnConsecutiveCalls(...$counts);
        $end->method('kept')->willReturnCallback(static fn(string $source, string $output): Result => $copy?->isFailure() === true ? $copy : Result::successWithString($output));

        return $end;
    }

    public function testIdentifyNamesThePartMkvmergeCannotRead(): void
    {
        $result = $this->joiner()->identify([1 => $this->folder . '/M - cd1.mkv', 2 => $this->folder . '/absent.mkv']);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read part 2 with mkvmerge', $result->getMessage());
    }

    public function testIdentifyAnswersByPartNumber(): void
    {
        $result = $this->joiner()->identify([1 => $this->folder . '/M - cd1.mkv', 2 => $this->folder . '/M - cd2.mkv']);

        self::assertTrue($result->isSuccess());
        self::assertSame([1, 2], array_keys($result->getValue()));
    }

    /**
     * The arguments of the last join.
     *
     * @return list<string>
     */
    private function joinCommand(): array
    {
        return array_last(array_filter($this->commands, static fn(array $command): bool => $command[0] === '-o')) ?? [];
    }

    private function assertFails(string $message): void
    {
        $result = $this->join(['M - cd1.mkv', 'M - cd2.mkv'], []);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], self::namesIn($this->folder . '/.tmp'));
    }

    /**
     * @param non-empty-list<string> $names
     * @param list<int> $chaptersIn The parts mkvmerge lists chapters in.
     */
    private function joined(array $names, array $chaptersIn = []): JoinedParts
    {
        $result = $this->join($names, $chaptersIn);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param non-empty-list<string> $names
     * @param list<int> $chaptersIn
     * @return Result<JoinedParts>
     */
    private function join(array $names, array $chaptersIn): Result
    {
        $paths = [];
        $identified = [];
        foreach ($names as $index => $name) {
            $paths[] = $this->folder . '/' . $name;
            $identified[] = [...self::identification(['video', 'audio'], in_array($index + 1, $chaptersIn, true), $this->container), 'attachments' => $this->attachments[$index] ?? []];
        }

        return $this->joiner()->join($paths, $identified);
    }

    private function joiner(?\App\MediaProcessing\Splitting\ExactCutter $exact = null, ?\App\Core\Files\OutputTempPathProvider $temps = null): PartJoiner
    {
        $resultHandler = new ResultHandler(FileTransferFactory::silentLogger());
        $logger = self::createStub(\App\Core\Logging\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $logger->method('info')->willReturnCallback(function (string $message): void {
            $this->notes[] = $message;
        });

        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturnCallback(fn(string $path): Result => match (true) {
            !is_file($path)              => Result::commandFailure('could not be opened'),
            dirname($path) === $this->folder => Result::successWithArray(self::identification(['video', 'audio'], false)),
            default                      => Result::successWithArray(self::identification($this->outputTypes, true)),
        });
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('chapters')->willReturn(Result::successWithArray([['start' => 0.0, 'title' => 'From ffprobe']]));
        $ffprobe->method('streamData')->willReturnCallback(fn(): Result => Result::successWithArray([['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio'], ...$this->pictures]));
        $ffprobe->method('keyframeTimes')->willReturnCallback(function (string $path, float $from, float $to): Result {
            $this->windows[] = [$from, $to];

            return Result::successWithArray(['times' => array_values(array_filter($this->keyframes, static fn(float $time): bool => $time >= $from && $time <= $to)), 'frame' => 0.04]);
        });
        $ffprobe->method('videoTiming')->willReturnCallback(fn(string $path): Result => Result::successWithArray(['start' => dirname($path) === $this->folder || basename($path) === 'joined.mkv' ? $this->videoStart : $this->trimmedVideoStart, 'fileStart' => $this->fileStarts[basename($path)] ?? 0.0, 'frame' => 0.04]));
        // The packets from the keyframe before a time, in decoding order, which name the last keyframe before it.
        // A trimmed file is read around each mark instead.
        $ffprobe->method('videoPackets')->willReturnCallback(fn(string $path, ?float $from, float $to): Result => match (true) {
            basename($path) === 'joined.mkv' => Result::successWithArray(['start' => 0.0, 'frame' => 0.04, 'packets' => $this->packetsOfTheJoin($from ?? 0.0, $to)]),
            // A stretch cut on keyframes, or a trimmed file, as its start is read.
            $from === null => Result::successWithArray(['start' => 0.0, 'frame' => 0.04, 'packets' => [[0.0, true], [0.04, false]]]),
            $this->ranges !== '' => Result::successWithArray(['start' => 0.0, 'frame' => 0.04, 'packets' => array_values(array_filter($this->packetsOfTheStretches($this->ranges, $this->overlap), static fn(array $packet): bool => $packet[0] >= $from && $packet[0] <= $to))]),
            $this->stoppedReading === 'pictures' => self::stopped(),
            $this->trimmedPictures === null  => Result::commandFailure('ffprobe could not read the pictures'),
            default                          => Result::successWithArray(['start' => 0.0, 'frame' => 0.04, 'packets' => array_values(array_map(
                fn(float $time): array => [$time, $this->isTrimmedKeyframe($time)],
                array_filter($this->trimmedPictures, static fn(float $time): bool => $time >= $from && $time <= $to),
            ))]),
        });
        $ffprobe->method('pictureAndSoundPackets')->willReturnCallback(fn(): Result => Result::successWithArray(['video' => 0, 'audio' => [1], 'packets' => $this->trimmedPackets]));
        $tracks = self::createStub(MkvSourceTracks::class);
        $tracks->method('options')->willReturnCallback(fn(): Result => $this->tracksCanBeRead ? Result::successWithArray($this->options) : Result::commandFailure('unreadable'));
        $tracks->method('labeled')->willReturnCallback(fn(string $path, array $identified): Result => $this->tracksCanBeRead ? Result::successWithArray($identified) : Result::commandFailure('unreadable'));
        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('getMediaInfoForPathInMemory')->willReturnCallback(function (string $path): Result {
            if ($this->stoppedReading === 'length' && dirname($path) !== $this->folder) {
                return self::stopped();
            }
            $length = $this->lengths[dirname($path) === $this->folder ? basename($path) : 'output'] ?? null;

            return $length === null
                ? Result::commandFailure('unreadable')
                : Result::successWithObject(new MediaInfoRecord(
                    general: new MediaInfoGeneral(duration: $length),
                    videoTracks: array_fill(0, $this->videoTracks[basename($path)] ?? 0, new \App\MediaInfo\Models\MediaInfoVideo()),
                    textTracks: array_fill(0, $this->textTracks[basename($path)] ?? 0, new MediaInfoText(format: 'Timed Text', streamOrder: 3)),
                ));
        });

        $properties = self::createStub(\App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties::class);
        $properties->method('restore')->willReturnCallback(function (string $source, string $copy): Result {
            $this->restored[] = [basename($source), (string) file_get_contents($copy)];

            if ($this->stoppedReading === 'track properties') {
                return self::stopped();
            }

            return $this->tracksBreak ? Result::fileSystemFailure('mkvpropedit left a copy without its tracks') : Result::success();
        });

        $lineEnds = self::createStub(\App\MediaProcessing\Joining\StretchLineEnds::class);
        $lineEnds->method('endAt')->willReturnCallback(function (string $path, float $end): Result {
            $this->lineEnds[] = [substr($path, -29), round($end, 3)];

            return $this->linesCanBeEnded ? Result::successWithInt(1) : Result::fileSystemFailure('the disk is full');
        });

        return new PartJoiner(
            $mkvMerge,
            $ffprobe,
            $tracks,
            $mediaInfo,
            $this->scriptedTools(),
            ToolPaths::offPath(),
            $temps ?? OutputTempPaths::under($this->folder . '/.tmp'),
            FileTransferFactory::sameDevice(),
            $resultHandler,
            $logger,
            UnreadSourceFactory::reading(),
            $exact ?? \Tests\Support\ExactCutterFactory::unread(),
            $properties,
            $lineEnds,
            $this->videoEnd ?? Mp4VideoEndFactory::reading(),
            $this->takesOut ?? \Tests\Support\LeadingPicturesFactory::takingNone(),
            $this->leading ?? \Tests\Support\LeadingPicturesFactory::none(),
        );
    }

    /**
     * The packets of the joined file from the keyframe at or before `$from`, as FFprobe reads them: at each
     * keyframe itself, a picture shown after the one that follows it, and the last picture before the next.
     *
     * @return list<array{float, bool}>
     */
    private function packetsOfTheJoin(float $from, float $to): array
    {
        $packets = [];
        foreach ($this->keyframes as $index => $time) {
            if (($this->keyframes[$index + 1] ?? INF) > $from) {
                $packets = [...$packets, [$time, true], [round($time + 0.12, 3), false], [round($time + 0.04, 3), false], [round(($this->keyframes[$index + 1] ?? $time + 4.0) - 0.04, 3), false]];
            }
        }

        return array_values(array_filter($packets, static fn(array $packet): bool => $packet[0] <= $to));
    }

    /**
     * The packets of the file the stretches cut on keyframes were joined into, each stretch 0.03 seconds after
     * the last frame of the one before it, where its sound ends, or `$overlap` seconds back.
     *
     * @return list<array{float, bool}>
     */
    private function packetsOfTheStretches(string $ranges, float $overlap): array
    {
        preg_match_all('/(\d+)ms-(\d+)ms/', $ranges, $stretches, PREG_SET_ORDER);
        $packets = [];
        $place = 0.0;
        foreach ($stretches as $position => [, $from, $to]) {
            [$start, $end] = [$position === 0 && $from === '0' ? 0.0 : (int) $from / 1000 - $this->videoStart, (int) $to / 1000 - $this->videoStart];
            foreach ($this->packetsOfTheJoin($start, $end - 0.001) as [$time, $isKeyframe]) {
                $packets[] = [round($place + $time - $start, 3), $isKeyframe];
            }
            $place += $end - $start + 0.03 - $overlap;
        }

        return $packets;
    }

    /** Whether the picture at `$time` of a trimmed file is a keyframe: one the test names, or the first after a mark at 5 seconds. */
    private function isTrimmedKeyframe(float $time): bool
    {
        return in_array($time, $this->trimmedKeyframes ?? [array_find($this->trimmedPictures ?? [], static fn(float $picture): bool => $picture > 4.965)], true);
    }

    /** @return Result<never> */
    private static function stopped(): Result
    {
        return Result::commandFailure('The command was not started, because the time limit has passed', \App\Core\Models\LogLevel::Info)->withFailureReason(\App\Core\Models\RunStop::TimeLimit);
    }

    /** mkvmerge writes its output, mkvextract a file's chapter XML, and mkvpropedit is recorded. */
    private function scriptedTools(): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('returnCode')->willReturnCallback(fn(): int => $this->exitCode);
        $runner->method('output')->willReturnCallback(fn(): string => $this->toolOutput);
        $runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $arguments = array_slice($command->argv(), 1);
            $this->commands[] = $arguments;
            // FFmpeg writes a stretch cut at its marks, or the stretches joined.
            if ($arguments[0] === '-y') {
                file_put_contents((string) end($arguments), 'ffmpeg');

                return Result::success();
            }
            $this->ranges = ($arguments[2] ?? '') === '--split' ? substr($arguments[3], strlen('parts:')) : $this->ranges;
            if ($arguments[0] === '-o' && str_contains($arguments[3] ?? '', 'parts:') && preg_match('/,(?!\+)/', $arguments[3]) === 1) {
                // One file for each stretch, numbered before the last dot of the name.
                for ($number = 1; $number <= preg_match_all('/,(?!\+)/', $arguments[3]) + 1; $number++) {
                    file_put_contents((string) preg_replace('/(\.[^.]*)$/', sprintf('-%03d$1', $number), $arguments[1] ?? ''), 'stretch ' . $number);
                }

                return $this->mkvMergeResult ?? Result::success();
            }
            if ($arguments[0] === '-o') {
                file_put_contents($arguments[1] ?? '', 'joined');

                return $this->mkvMergeResult ?? Result::success();
            }
            if (($arguments[1] ?? '') === 'chapters') {
                $key = dirname($arguments[0] ?? '') === $this->folder ? basename($arguments[0] ?? '') : 'output';
                file_put_contents($arguments[2] ?? '', $this->chapters[$key] ?? '');

                return Result::success();
            }
            $this->writtenChapters = (string) file_get_contents($arguments[2] ?? '');

            return Result::success();
        });

        return $runner;
    }

    /**
     * With Exact Cuts each stretch kept is written by itself at its marks and mkvmerge appends them, the
     * stretches kept are the marks themselves, and the join says what each mark re-encoded.
     */
    public function testExactCutsKeepEachStretchFromMarkToMarkAndSayWhatEachReencoded(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 6.2, 30, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.8, 20, 6.96, 1, 5.9, frameBefore: 6.96),
        ])));
        $written = [];
        \Tests\Support\ExactCutterFactory::writesParts($cutter, $written);
        $this->pictures = [['index' => 2, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1]]];
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->lengths['output'] = 16.05;

        $result = $this->joiner($cutter)->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 5.0], [7.0, 18.05]], $result->getValue()->kept);
        // The mark at 5 seconds ends the first stretch kept and needs no frame past it, so it re-encoded
        // nothing, and the one at 7 starts the second, re-encoding the 0.8 seconds to its keyframe.
        self::assertSame(\App\Core\Utils\NameMark::of('Exact Cuts') . ' re-encoded 0.8 seconds at 0:07.0.', $result->getValue()->trimNote);
        self::assertSame(['part first to 0', 'part 1 to end'], $written);
        $append = array_values(array_filter($this->commands, static fn(array $arguments): bool => $arguments[0] === '-o'));
        self::assertCount(1, $append);
        self::assertSame(['--no-attachments', '--no-chapters'], array_slice($append[0], 2, 2));
        self::assertStringContainsString('-stretch0.mkv', $append[0][4]);
        self::assertSame(['+', '--no-attachments', '--no-chapters'], array_slice($append[0], 5, 3));
        self::assertStringContainsString('-stretch1.mkv', $append[0][8]);
        // The covers and the fonts come from the joined file, whose tracks were all written before.
        self::assertSame(['--no-audio', '--no-video', '--no-subtitles', '--no-buttons', '--no-track-tags', '--no-global-tags', '--no-chapters', $joined->tempPath], array_slice($append[0], 9));
        self::assertSame([['joined.mkv', 'joined']], $this->restored);
        self::assertSame([], glob($this->folder . '/.tmp/*-{piece,stretch}*', GLOB_BRACE) ?: [], 'nothing a stretch was made from is left');
        self::assertFalse(in_array('--split', array_merge(...$this->commands), true), 'mkvmerge cut nothing on keyframes');
        self::assertFileDoesNotExist($joined->tempPath);
    }

    /**
     * A trimmed file whose picture stands still where two stretches meet is thrown away and cut on
     * keyframes, and its row and the log say so, though the length of the file lets every case here
     * through. The sound's last packet may hold a picture for less than its own length, a picture the
     * parts themselves hold for long is no fault, and the sound past the first mark is not counted at
     * the second.
     *
     * @param list<float>|null $pictures
     * @param list<float> $keyframes The pictures the second and the third stretch start on.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('picturesAtTheMarks')]
    public function testAPictureThatStandsStillAtAMarkIsNoSuccess(?array $pictures, array $keyframes, float $frameBefore, string $row, string $log): void
    {
        $this->trimmedKeyframes = $keyframes;
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: $frameBefore),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.0, 0, 7.0, 0, 5.9, frameBefore: 6.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(9.0, 9.0, 0, 9.0, 0, 8.0, frameBefore: 8.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(11.0, 11.0, 0, 11.0, 0, 10.0, frameBefore: 10.96),
        ])));
        $this->trimmedPictures = $pictures;
        // Within a second a stretch of 14.05 seconds, the stretches at their marks, and of 18.05, those on keyframes.
        $this->lengths['output'] = 16.0;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))
            ->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000], [9000, 11000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($row, \App\Core\Utils\NameMark::plain($result->getValue()->trimNote));
        self::assertSame($row !== '', in_array('--split', array_merge(...$this->commands), true), 'mkvmerge cut the stretches on keyframes only where the check failed');
        self::assertSame($log === '' ? [] : [$log], array_map(\App\Core\Utils\NameMark::plain(...), $this->warnings));
        self::assertCount(1, self::namesIn($this->folder . '/.tmp'), 'only the trimmed file is left');
    }

    /** @return iterable<string, array{list<float>|null, list<float>, float, string, string}> */
    public static function picturesAtTheMarks(): iterable
    {
        $held = 'Exact Cuts left the picture standing still at a mark, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says for how long.';
        $said = static fn(string $time, string $mark): string => 'Exact Cuts wrote a trimmed file whose picture stands still for ' . $time . ' at the mark at ' . $mark . ', so the stretches are cut on keyframes.';
        yield 'the sound ends a packet after the picture at each mark' => [[4.92, 4.96, 5.12, 5.16, 7.08, 7.24, 7.28], [5.12, 7.24], 4.96, '', ''];
        yield 'the parts hold the last picture for three seconds' => [[2.0, 5.021, 5.061, 6.981, 7.021], [5.021, 7.021], 2.0, '', ''];
        yield 'a line of 0.8 seconds runs past the first mark' => [[4.92, 4.96, 5.8, 5.84, 7.76, 7.8], [5.8, 7.8], 4.96, $held, $said('0.8 s', '0:05.0')];
        yield 'a line of a fifth of a second runs past the second mark' => [[4.92, 4.96, 5.021, 5.061, 6.981, 7.221], [5.021, 7.221], 4.96, $held, $said('0.2 s', '0:09.0')];
        yield 'no picture follows near the mark' => [[4.92, 4.96, 30.0], [30.0], 4.96, $held, $said('at least 9.96 s', '0:05.0')];
        yield 'the pictures cannot be read' => [
            null, [], 4.96, 'Exact Cuts wrote a file that did not pass its check, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says why.',
            'Exact Cuts could not read the pictures of the trimmed file at the mark at 0:05.0, so the stretches are cut on keyframes.',
        ];
    }

    /** A trimmed file of another length than its stretches is cut on keyframes too, and its row blames no re-encode. */
    public function testATrimmedFileOfAnotherLengthDoesNotBlameTheReencode(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
        ])));
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        // The exact trim should be 13.05 seconds long and the one on keyframes, from 8 seconds, 10.05.
        $this->lengths['output'] = 10.05;

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[0, 5000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Exact Cuts wrote a file that did not pass its check, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says why.', \App\Core\Utils\NameMark::plain($result->getValue()->trimNote));
    }

    /**
     * A stretch kept that starts after the joined file's last keyframe starts on that keyframe, which
     * keeps a little more, because mkvmerge starts a part only on a keyframe and none follows the mark.
     * The trim then passes its own length check, and the join's row says where the stretch starts.
     */
    public function testAStretchKeptAfterTheLastKeyframeStartsOnTheLastKeyframeBeforeIt(): void
    {
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->lengths['output'] = 14.05;

        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 13300]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 8.0], [12.0, 18.05]], $result->getValue()->kept);
        $split = array_values(array_filter($this->commands, static fn(array $arguments): bool => in_array('--split', $arguments, true)));
        self::assertSame('parts:0ms-8000ms,12000ms-18050ms', $split[0][3] ?? '', 'a file for each stretch');
        self::assertSame('The stretch kept from 0:13.3 starts 1.3 seconds earlier, on the last keyframe before it, because no keyframe follows it.', $result->getValue()->trimNote);
    }

    /**
     * A stretch kept that ends after the last keyframe runs on to the end of the file, as mkvmerge cuts
     * it, so a stretch kept after it is part of the same one and the stretch between them stays.
     */
    public function testAStretchKeptThatEndsAfterTheLastKeyframeRunsToTheEnd(): void
    {
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->lengths['output'] = 18.05;

        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[1000, 2000], [13300, 15000]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 4.0], [4.0, 18.05]], $result->getValue()->kept);
        self::assertSame('The stretch kept up to 0:13.3 runs on to the end of the file, because no keyframe follows it.', $result->getValue()->trimNote);

        // The last stretch kept runs on to the end too, where mkvmerge ends it, when the stretch cut out
        // after it starts after the last keyframe.
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[13300, 18050]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 18.05]], $result->getValue()->kept);
    }

    /**
     * A mark whose next keyframe stands more than 30 seconds after it ends its stretch on that keyframe,
     * so the stretch cut out is left out, and the file is read a window at a time up to the keyframe
     * rather than to its end.
     */
    public function testAStretchKeptEndsOnTheNextKeyframeHoweverFarItStands(): void
    {
        $this->keyframes = [0.0, 60.0, 120.0, 180.0, 1200.0];
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 150.0], 1300.0, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->lengths['output'] = 220.0;

        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[61000, 185000]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 120.0], [1200.0, 1300.0]], $result->getValue()->kept);
        self::assertSame('', $result->getValue()->trimNote);
        // The keyframe at 120 seconds comes within the second window after the mark at 61, so nothing past that window is read for it.
        $first = array_values(array_filter($this->windows, static fn(array $window): bool => $window[0] < 184.0));
        self::assertNotEmpty($first);
        self::assertSame([], array_filter($first, static fn(array $window): bool => $window[1] >= 200.0));
    }

    /** An exactly trimmed file whose tracks an edit broke is thrown away, and the stretches are cut on keyframes. */
    public function testATrimmedFileWhoseTracksAnEditBrokeIsCutOnKeyframes(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
        ])));
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->tracksBreak = true;
        $this->keyframes = [8.0];
        $this->lengths['output'] = 10.05;

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[0, 5000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[8.0, 18.05]], $result->getValue()->kept);
        self::assertStringContainsString('could not re-encode the video', $result->getValue()->trimNote);
        self::assertCount(1, self::namesIn($this->folder . '/.tmp'), 'only the file cut on keyframes is left');
    }

    /**
     * A time limit or a Stop that ends a step of the exact cut is no failure of Exact Cuts, so the log says it
     * at Info, which makes no row on the Events page, and the join ends without cutting on keyframes.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stepsOfAnExactCut')]
    public function testAnExactCutThatAStopEndedStartsNoKeyframeCut(string $step): void
    {
        $plan = new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.0, 0, 7.0, 0, 5.9, frameBefore: 6.96),
        ]);
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn($step === 'plan' ? self::stopped() : Result::successWithObject($plan));
        if ($step === 'stretch') {
            $cutter->method('writePart')->willReturn(Result::commandFailure('Could not copy the video between the cuts')->withCause(self::stopped()));
        } else {
            \Tests\Support\ExactCutterFactory::writesParts($cutter);
        }
        $this->stoppedReading = $step;
        $this->lengths['output'] = 16.05;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner($cutter)->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\RunStop::TimeLimit, \App\Core\Models\WorkStops::in($result));
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame([], $this->warnings);
        self::assertSame([\App\Core\Utils\NameMark::of('Exact Cuts') . ' was stopped before it had cut the stretches at their marks.'], $this->notes);
        self::assertFalse(in_array('--split', array_merge(...$this->commands), true), 'mkvmerge cut nothing on keyframes');
        self::assertSame(['joined.mkv'], self::namesIn($this->folder . '/.tmp'));
    }

    /** @return iterable<string, array{string}> */
    public static function stepsOfAnExactCut(): iterable
    {
        foreach (['plan', 'stretch', 'track properties', 'pictures', 'length'] as $step) {
            yield $step => [$step];
        }
    }

    /**
     * mkvmerge marks a part at its first picture. The times in a part's chapters and subtitles count from the
     * start of its file, which comes half a second before that in a part whose video starts after its
     * sound, so its chapter at two seconds stands two seconds after its file starts and not after the mark.
     */
    public function testTheChaptersOfALaterPartStandOnItsPicturesWhereItsVideoStartsAfterItsSound(): void
    {
        $this->videoStart = 0.5;
        $this->chapters['M - cd2.mkv'] = self::chapterXml(['00:00:02.000000000']);

        $joined = $this->joined(['M - cd1.mkv', 'M - cd2.mkv'], [2]);

        self::assertSame([0.0, 10.026], $joined->starts, 'the dialog draws the join on the first picture of the part');
        self::assertEqualsWithDelta(9.526, $joined->ownStarts()[1], 0.0001);
        self::assertSame(0.0, $joined->ownStarts()[0]);
        self::assertSame([0.0, 10.026, 11.526], \App\MediaProcessing\Joining\JoinedChapters::startsIn($this->writtenChapters), 'Part 2 stays on the first picture');
    }

    /** The chapters and the subtitles of a trimmed file are placed by the first picture of each stretch, 0.061 seconds after the lengths alone would put it. */
    public function testAnExactTrimPlacesTheChaptersByTheFirstPictureOfEachStretch(): void
    {
        $this->chapters['output'] = self::chapterXml(['00:00:00.000000000', '00:00:06.000000000', '00:00:10.000000000']);
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.0, 0, 7.0, 0, 5.9, frameBefore: 6.96),
        ])));
        $this->trimmedVideoStart = 0.04;
        $this->lengths['output'] = 16.05;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // The picture after 4.96 is read at 5.021 seconds from the start of the video, which starts 0.04 seconds in.
        self::assertSame([0.0, 5.061], $result->getValue()->placed);
        self::assertSame([0.0, 5.061, 8.061], \App\MediaProcessing\Joining\JoinedChapters::startsIn($this->writtenChapters));
    }

    /** A file Exact Cuts does not cut is cut on keyframes as without it, and the join says why. */
    public function testAFileExactCutsDoesNotCutIsTrimmedOnKeyframesAndSaysWhy(): void
    {
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->lengths['output'] = 16.05;

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::refusing('because the video of this file is interlaced, which Exact Cuts does not re-encode'))
            ->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Each stretch starts and ends on a keyframe, because the video of this file is interlaced, which Exact Cuts does not re-encode.', $result->getValue()->trimNote);
        self::assertTrue(in_array('--split', array_merge(...$this->commands), true), 'mkvmerge cut the stretches on keyframes');
    }

    /**
     * @param list<string> $types
     * @return array<string, mixed>
     */
    private static function identification(array $types, bool $chapters, string $container = 'Matroska'): array
    {
        return [
            'container' => ['supported' => true, 'type' => $container],
            'chapters'  => $chapters ? [['num_entries' => 1]] : [],
            'tracks'    => array_map(static fn(string $type, int $id): array => ['id' => $id, 'type' => $type, 'codec' => 'x', 'properties' => []], $types, array_keys($types)),
        ];
    }

    /** @param list<string> $starts */
    private static function chapterXml(array $starts): string
    {
        $atoms = implode('', array_map(
            static fn(string $start): string => "<ChapterAtom><ChapterTimeStart>{$start}</ChapterTimeStart><ChapterDisplay><ChapterString>x</ChapterString></ChapterDisplay></ChapterAtom>",
            $starts,
        ));

        return "<Chapters><EditionEntry>{$atoms}</EditionEntry></Chapters>";
    }

    /** @return list<string> */
    private static function namesIn(string $folder): array
    {
        return array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
    }

    /**
     * Every stretch an exact trim keeps stands beside the joined file while mkvmerge joins them, so the
     * trim asks room for the stretches on top of the trimmed file, and a stretch at the file's start
     * counts the seconds re-encoded before its first keyframe.
     */
    public function testAnExactTrimAsksRoomForItsStretchesAndCountsTheSecondsAtTheStartOfTheFile(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.8, 20, 7.0, 0, 5.9, frameBefore: 6.96),
        ], null, new \App\MediaProcessing\Splitting\ExactCutPoint(0.0, 3.52, 88, 0.0, 0, -1.28), [300, 400])));
        \Tests\Support\ExactCutterFactory::writesParts($cutter);
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, str_repeat('x', 1000));
        $this->lengths['output'] = 16.05;
        $temps = new \Tests\Support\RecordingOutputTemps($this->folder . '/.tmp');

        $result = $this->joiner($cutter, $temps)->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // 300 bytes before the first mark and 600 after the second.
        self::assertSame([900], $temps->pieceBytes);
        self::assertSame(\App\Core\Utils\NameMark::of('Exact Cuts') . ' re-encoded 3.5 seconds at the start of the file and 0.8 seconds at 0:07.0.', $result->getValue()->trimNote);
    }

    /**
     * The marks and the keyframes count from the start of the video, and mkvmerge and the chapters from
     * the start of the file, which the sound starts half a second before the video here. The chapter on
     * the picture at 9 seconds of the video, 9.5 seconds into the file, stays on that picture.
     */
    public function testATrimOfAVideoThatStartsAfterItsSoundCutsAndMovesTheChaptersInTheFilesTimes(): void
    {
        $this->videoStart = 0.5;
        $this->chapters['output'] = self::chapterXml(['00:00:00.000000000', '00:00:09.500000000']);
        $this->lengths['output'] = 14.05;
        $parts = [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'];
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');
        $onKeyframes = $this->joiner()->trim($joined, $parts, [[0, 3900]]);

        self::assertTrue($onKeyframes->isSuccess(), $onKeyframes->getMessage());
        self::assertSame([[4.0, 18.05]], $onKeyframes->getValue()->kept);
        $split = array_values(array_filter($this->commands, static fn(array $arguments): bool => in_array('--split', $arguments, true)));
        self::assertSame('parts:4500ms-18050ms', $split[0][3] ?? '');
        self::assertSame([0.0, 5.0], \App\MediaProcessing\Joining\JoinedChapters::startsIn($this->writtenChapters));

        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.5, 0.0, [new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 6.2, 30, 5.0, 0, 4.0)])));
        $this->lengths['output'] = 13.05;
        file_put_contents($joined->tempPath, 'joined');
        $exactly = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, $parts, [[0, 5000]], true);

        self::assertTrue($exactly->isSuccess(), $exactly->getMessage());
        self::assertSame([[5.5, 18.05]], $exactly->getValue()->keptInFile());
        self::assertSame([0.0, 4.0], \App\MediaProcessing\Joining\JoinedChapters::startsIn($this->writtenChapters));
    }

    /**
     * Told to append the stretches of one file, mkvmerge moved each one back by a subtitle line that ran over its
     * start, 0.98 seconds on a lab guest. So each is written to a file of its own, its lines ended
     * where it ends, and mkvmerge appends the files. Its place is that of its first picture, which the
     * chapters and the subtitle files count from.
     */
    public function testATrimOnKeyframesWritesEachStretchByItselfAndPlacesItByItsPictures(): void
    {
        $this->videoStart = 0.5;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.55, []);
        file_put_contents($joined->tempPath, 'joined');
        $this->keyframes = [0.0, 4.0, 8.0, 12.0, 16.0];
        $this->chapters['output'] = self::chapterXml(['00:00:00.000000000', '00:00:09.000000000', '00:00:17.000000000']);
        $this->lengths['output'] = 8.55;
        $this->trimmedPackets = [[0, 3.96, false], [1, 3.95, true], [0, 4.03, true], [1, 3.99, true], [0, 4.07, false]];

        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[3000, 7000], [11000, 15000]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0.0, 4.0], [8.0, 12.0], [16.0, 18.55]], $result->getValue()->kept);
        [$split, $append] = $this->muxed();
        self::assertSame(['--split', 'parts:0ms-4500ms,8500ms-12500ms,16500ms-18550ms', '--no-chapters', $joined->tempPath], array_slice($split, 2));
        $stretch = static fn(int $number): string => substr((string) $split[1], 0, -strlen('.tabularr-part')) . sprintf('-%03d', $number) . '.tabularr-part';
        self::assertSame(['-o', $result->getValue()->tempPath, $stretch(1), '+', '--no-attachments', '--no-global-tags', $stretch(2), '+', '--no-attachments', '--no-global-tags', $stretch(3)], $append);
        // The first stretch ends 4 seconds after its first picture, and so does the second. The last ends with the file.
        self::assertSame([['stretch.mkv-001.tabularr-part', 4.0], ['stretch.mkv-002.tabularr-part', 4.0]], array_map(static fn(array $end): array => [substr($end[0], -29), $end[1]], $this->lineEnds));
        self::assertSame([0.0, 4.03, 8.06], $result->getValue()->placed);
        // The chapter at 9 seconds of the file stands half a second into the second stretch, which starts on the picture at 8.5.
        self::assertStringContainsString('00:00:04.530000000', $this->writtenChapters);
        self::assertSame([basename($result->getValue()->tempPath)], self::namesIn($this->folder . '/.tmp'), 'the files of the stretches are gone');
    }

    /**
     * The pictures the keyframe of a later stretch shows before itself belong to what was cut out and showed broken, so they are
     * taken out, and those before the keyframe a stretch ends on are lost, which the row says. The start of the file is left alone.
     */
    public function testAStretchOnKeyframesStartsWithoutBrokenPictures(): void
    {
        $taken = [];
        $this->takesOut = self::createStub(\App\MediaProcessing\Joining\StretchLeadingPictures::class);
        $this->takesOut->method('takeOut')->willReturnCallback(static function (string $path) use (&$taken): Result {
            $taken[] = substr($path, -29);

            return Result::successWithInt(4);
        });
        $this->leading = \Tests\Support\LeadingPicturesFactory::finding(before: [3.92, 3.84, 3.88, 3.96]);
        $trim = function (bool $exact, ?string $refusal): string {
            $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.55, []);
            file_put_contents($joined->tempPath, 'joined');
            $this->keyframes = [0.0, 4.0, 8.0, 12.0, 16.0];
            $this->lengths['output'] = 8.55;
            $this->trimmedPackets = [[0, 3.96, false], [1, 3.95, true], [0, 4.03, true], [1, 3.99, true], [0, 4.07, false]];
            $cutter = $refusal === null ? null : \Tests\Support\ExactCutterFactory::refusing($refusal);
            $result = $this->joiner(exact: $cutter)->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[3000, 7000], [11000, 15000]], $exact);
            self::assertTrue($result->isSuccess(), $result->getMessage());

            return $result->getValue()->trimNote;
        };
        $lost = 'The trimmed file leaves out about 4 frames before the mark at 0:04.0 and about 4 frames before the mark at 0:12.0, because such a frame cannot be shown without the keyframe after it, which was cut out.';

        self::assertSame($lost . ' ' . \App\Core\Utils\NameMark::of('Exact Cuts') . ' keeps such frames.', $trim(false, null));
        self::assertSame(['stretch.mkv-002.tabularr-part', 'stretch.mkv-003.tabularr-part'], $taken);
        // Exact Cuts is not named for a file it does not cut.
        self::assertSame($lost, $trim(false, 'because the video of this file is interlaced'));
        self::assertSame('Each stretch starts and ends on a keyframe, because the video of this file is interlaced. ' . $lost, $trim(true, 'because the video of this file is interlaced'));
    }

    /** @return list<list<string>> The commands that had mkvmerge write a file. */
    private function muxed(): array
    {
        return array_values(array_filter($this->commands, static fn(array $arguments): bool => $arguments[0] === '-o'));
    }

    /** One stretch, or stretches with nothing cut out between them, are one file, which mkvmerge writes at once. */
    public function testATrimThatKeepsOneStretchIsOneCommand(): void
    {
        foreach ([[[[5000, 18050]], 'parts:0ms-8000ms'], [[[1000, 2000]], 'parts:0ms-4000ms,+4000ms-18050ms']] as [$trims, $ranges]) {
            $this->commands = [];
            $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
            file_put_contents($joined->tempPath, 'joined');
            $this->lengths['output'] = $trims[0][0] === 5000 ? 8.0 : 18.05;

            $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], $trims);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            $written = $this->muxed();
            self::assertCount(1, $written);
            self::assertSame([$result->getValue()->tempPath, '--split', $ranges], array_slice($written[0], 1, 3));
            self::assertSame([], $this->lineEnds);
        }
    }

    /**
     * A trimmed file whose picture or sound steps back where two stretches meet is not kept, and nor is one whose stretches
     * could not be prepared. The join stays as it was.
     *
     * @param list<array{int, float, bool}> $packets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('trimsThatAreNotKept')]
    public function testATrimWhoseTimesStepBackIsNotKept(float $overlap, array $packets, bool $linesCanBeEnded, string $message): void
    {
        $this->overlap = $overlap;
        $this->trimmedPackets = $packets;
        $this->linesCanBeEnded = $linesCanBeEnded;
        $this->lengths['output'] = 14.0;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner()->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[3000, 7000]]);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame(['joined.mkv'], self::namesIn($this->folder . '/.tmp'));
    }

    /** @return iterable<string, array{float, list<array{int, float, bool}>, bool, string}> */
    public static function trimsThatAreNotKept(): iterable
    {
        yield 'the picture steps back' => [1.01, [], true, 'The trim wrote a file whose picture steps back by 0.94 s at the mark at 0:04.0'];
        yield 'the second stretch starts on the last picture of the first' => [0.07, [], true, 'The trim wrote a file whose picture steps back by 0.001 s at the mark at 0:04.0'];
        yield 'the sound steps back' => [0.0, [[1, 3.95, true], [1, 3.97, true], [0, 3.96, false], [0, 4.03, true], [1, 3.96, true], [1, 4.05, true]], true, 'The trim wrote a file whose sound steps back by 0.01 s at the mark at 0:04.0'];
        yield 'the lines cannot be ended' => [0.0, [], false, 'Could not end the subtitle lines at the end of a stretch'];
    }

    /** An exact trim is told by the same reading, and one whose picture steps back is cut on keyframes instead. */
    public function testAnExactTrimWhoseTimesStepBackIsCutOnKeyframes(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 5.0, 0, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 7.0, 0, 7.0, 0, 5.9, frameBefore: 6.96),
        ])));
        $this->trimmedPictures = [4.92, 4.96, 4.5, 4.54];
        $this->trimmedKeyframes = [4.5];
        $this->lengths['output'] = 16.05;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[5000, 7000]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringStartsWith('Exact Cuts wrote a file that did not pass its check', \App\Core\Utils\NameMark::plain($result->getValue()->trimNote));
        self::assertSame(['Exact Cuts wrote a file whose picture steps back by 0.46 s at the mark at 0:05.0, so the stretches are cut on keyframes.'], array_map(\App\Core\Utils\NameMark::plain(...), $this->warnings));
    }

    /** A stretch kept between two keyframes is re-encoded whole, and its seconds are counted once, at the mark that starts it. */
    public function testAStretchWithoutAKeyframeCountsWholeAtTheMarkThatStartsIt(): void
    {
        $cutter = self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->method('plan')->willReturn(Result::successWithObject(new \App\MediaProcessing\Splitting\ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, [
            new \App\MediaProcessing\Splitting\ExactCutPoint(5.0, 12.0, 175, 5.0, 0, 4.0, frameBefore: 4.96),
            new \App\MediaProcessing\Splitting\ExactCutPoint(7.0, 12.0, 125, 6.92, 2, 4.0, frameBefore: 6.96),
        ])));
        $this->lengths['output'] = 2.0;
        $joined = new JoinedParts($this->folder . '/.tmp/joined.mkv', [0.0, 10.026], 18.05, []);
        file_put_contents($joined->tempPath, 'joined');

        $result = $this->joiner(\Tests\Support\ExactCutterFactory::writesParts($cutter))->trim($joined, [$this->folder . '/M - cd1.mkv', $this->folder . '/M - cd2.mkv'], [[0, 5000], [7000, 18050]], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Exact Cuts re-encoded 2 seconds at 0:05.0.', \App\Core\Utils\NameMark::plain($result->getValue()->trimNote));
    }
}
