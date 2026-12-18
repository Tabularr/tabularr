<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every video whose stored stream sizes the per-file check refuses. */
final class RebuildTrackSizeMetadataSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    private const int FILE_SIZE = 100000;

    /** Video sizes on and around the 2.5% and 10% bounds of a 100,000-byte file. */
    private const array VIDEO = [null, 0, 50000, 89000, 90000, 95000, 95500, 97500, 98000, 100500, 102500, 103000];

    /** Muxing applications of an MKV, as MediaInfo names them, those of other programs and mkvmerge's. */
    private const array MUXERS = ['Lavf61.7.100', 'HandBrake 1.9.2 2025022400', "mkvmerge v92.0 ('Everglow') 64-bit", 'MakeMKV v1.17.7 linux(x64-release)', 'DVDFab13 13.0.6.2', "  \tLAVF61.7.100 ", null];

    /** Writers of the statistics tags as ffprobe names them, '' for none named and null for not read. */
    private const array WRITERS = [null, '', "mkvmerge v92.0 ('Everglow') 64-bit", "mkvpropedit v92.0 ('Everglow') 64-bit", 'MakeMKV v1.17.7 linux(x64-release)', 'DVDFab13 13.0.6.2', "\tMKVMERGE\fv74.0.0 ", ' ', 'Lavf61.7.100'];

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        $texts = [
            'no text' => [],
            'zlib PGS' => [['S_HDMV/PGS', 4000, ['MuxingMode' => 'zlib']]],
            'whole PGS' => [['S_HDMV/PGS', 4000, []]],
            'zlib VobSub' => [['S_VOBSUB', 4000, ['MuxingMode' => 'zlib']]],
            'unsized PGS and SRT' => [['S_HDMV/PGS', null, ['MuxingMode' => 'zlib']], ['S_TEXT/UTF8', 2000, []]],
        ];
        foreach ([null, 500] as $general) {
            foreach (self::VIDEO as $video) {
                foreach ([null, 2000] as $audio) {
                    foreach ($texts as $textName => $text) {
                        $name = 'general ' . var_export($general, true) . ' video ' . var_export($video, true) . ' audio ' . var_export($audio, true) . ' ' . $textName;
                        $this->files[$name] = $this->seedVideo($general, $video, $audio, $text, self::FILE_SIZE);
                    }
                }
            }
        }
        $this->files['MediaInfo of an older size'] = $this->seedVideo(null, 100000, null, [], 90000);
        foreach (self::MUXERS as $muxer) {
            foreach (self::WRITERS as $writer) {
                $this->files['muxer ' . var_export($muxer, true) . ' writer ' . var_export($writer, true)] = $this->seedTaggedVideo($muxer, $writer);
            }
        }
        $this->files['no video track'] = $this->seedPrefilterFile('No Video.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, sourceSize: self::FILE_SIZE, streamSize: 100000),
        ));
        foreach ($this->files as $id) {
            self::writeFileOfSize($this->prefilterFilePath($id), self::FILE_SIZE);
        }
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'defaults' => [[]];
        yield 'ten percent' => [['size_diff_ratio' => 0.1]];
        yield 'no tolerance' => [['size_diff_ratio' => 0.0]];
        yield 'rebuild the container' => [['force_remux' => true, 'size_diff_ratio' => 0.04]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('options')]
    public function testTheQueryKeepsEveryVideoTheCheckActsOn(array $options): void
    {
        $task = $this->task($options);

        $counts = $this->assertQueryKeepsEveryActedOnFile(
            $task->getSearchQuery(),
            $this->files,
            static fn(string $path) => $task->processItem(new TaskRunFile($path)),
            'The track sizes are already right',
        );

        self::assertGreaterThan(0, $counts['acted']);
    }

    public function testTheQueryLeavesOutAVideoWhoseSizesAddUp(): void
    {
        $selected = $this->prefilterSelection($this->task([])->getSearchQuery());

        self::assertSame([false, false, true, true], [
            in_array($this->prefilterFilePath($this->files['general NULL video 98000 audio NULL no text']), $selected, true),
            in_array($this->prefilterFilePath($this->files['general 500 video 95500 audio 2000 zlib PGS']), $selected, true),
            in_array($this->prefilterFilePath($this->files['general NULL video 95500 audio NULL zlib PGS']), $selected, true),
            in_array($this->prefilterFilePath($this->files['MediaInfo of an older size']), $selected, true),
        ]);
    }

    /**
     * An MKV whose statistics tags the stored writer says another
     * program wrote is found and taken as one with wrong track sizes, though its sizes add up, and
     * one whose tags mkvpropedit or the program that wrote the file wrote, whose tags name no writer,
     * or whose writer was not read yet, is not.
     */
    public function testAnMkvWhoseTagsAnotherProgramWroteIsFoundThoughItsSizesAddUp(): void
    {
        $task = $this->task([]);
        $selected = $this->prefilterSelection($task->getSearchQuery());
        $found = [];
        $acted = [];
        foreach (self::MUXERS as $muxer) {
            foreach (self::WRITERS as $writer) {
                $name = 'muxer ' . var_export($muxer, true) . ' writer ' . var_export($writer, true);
                $path = $this->prefilterFilePath($this->files[$name]);
                if (in_array($path, $selected, true)) {
                    $found[] = $name;
                }
                $outcome = $task->processItem(new TaskRunFile($path));
                if ($outcome->isSuccess() && !str_contains($outcome->getMessage(), 'already right') && !str_contains((string) json_encode($outcome->getValue()), 'already right')) {
                    $acted[] = $name;
                }
            }
        }

        // The simple answer: the first word of each, in lowercase, after any white space.
        $program = static fn(?string $text): string => strtolower((string) (preg_split('/\s+/', trim((string) $text, " \t\n\r\v\f")) ?: [''])[0]);
        $expected = [];
        foreach (self::MUXERS as $muxer) {
            foreach (self::WRITERS as $writer) {
                if ($program($muxer) !== 'mkvmerge' && !in_array($program($writer), ['', 'mkvpropedit', $program($muxer)], true)) {
                    $expected[] = 'muxer ' . var_export($muxer, true) . ' writer ' . var_export($writer, true);
                }
            }
        }
        self::assertCount(26, $expected);
        sort($expected);
        sort($found);
        sort($acted);
        self::assertSame($expected, $found, 'the query finds exactly the files whose tags another program wrote');
        self::assertSame($expected, $acted, 'and the check acts on exactly them');
    }

    /**
     * 762 4, OPEN_PICKS 749 1 option A: an MKV that FFmpeg wrote from an MKV whose statistics tags
     * mkvpropedit refreshed keeps those tags, writer and all, and its sizes add up with MediaInfo's
     * general remainder, as "PE FF High" of 749 on lab guest 1458 did. Its video's bitrate from the
     * tags lies far from the file's, the Bitrate column's file_far, so it is found and taken as one
     * with wrong track sizes. The same file whose bitrate lies near the file's is not, and neither is
     * an MKV mkvmerge wrote, whose tags are its own whatever its bitrate lies from, as an MKV whose
     * fonts are attached does.
     */
    public function testAnFfmpegMkvWhoseTagBitrateLiesFarFromTheFileIsFound(): void
    {
        $mkvpropedit = "mkvpropedit v92.0 ('Everglow') 64-bit";
        $files = [
            'ffmpeg far' => $this->seedTaggedVideoAt('Lavf61.7.103', $mkvpropedit, 999_901),
            'ffmpeg near' => $this->seedTaggedVideoAt('Lavf61.7.103', $mkvpropedit, 7_800_000),
            'mkvmerge far' => $this->seedTaggedVideoAt("mkvmerge v92.0 ('Everglow') 64-bit", $mkvpropedit, 999_901),
        ];
        foreach ($files as $id) {
            self::writeFileOfSize($this->prefilterFilePath($id), self::FILE_SIZE);
        }
        $task = $this->task([]);
        $selected = $this->prefilterSelection($task->getSearchQuery());
        $found = [];
        $acted = [];
        foreach ($files as $name => $id) {
            $path = $this->prefilterFilePath($id);
            if (in_array($path, $selected, true)) {
                $found[] = $name;
            }
            $outcome = $task->processItem(new TaskRunFile($path));
            if ($outcome->isSuccess() && !str_contains((string) json_encode($outcome->getValue()), 'already right')) {
                $acted[] = $name;
            }
        }

        self::assertSame(['ffmpeg far'], $found, 'the query finds the FFmpeg MKV whose tag bitrate lies far from the file');
        self::assertSame(['ffmpeg far'], $acted, 'and the check acts on it alone');
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param list<array{0: string, 1: ?int, 2: array<string, mixed>}> $text */
    private function seedVideo(?int $general, ?int $video, ?int $audio, array $text, int $readSize): int
    {
        return $this->seedPrefilterFile('Video ' . count($this->files) . '.mkv', static function (int $id) use ($general, $video, $audio, $text, $readSize): MediaInfoRecord {
            $textTracks = [];
            foreach ($text as [$codec, $size, $misc]) {
                $textTracks[] = new MediaInfoText(mediaFileId: $id, codecId: $codec, streamSize: $size, misc: $misc);
            }

            return new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id, sourceSize: $readSize, streamSize: $general),
                videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC', streamSize: $video)],
                audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC', streamSize: $audio)],
                textTracks: $textTracks,
            );
        }, self::FILE_SIZE);
    }

    /**
     * An MKV muxed by `$muxer` whose AVC and AAC tracks hold stream sizes that add up to the file,
     * with the writer of its statistics tags `$writer`.
     */
    private function seedTaggedVideo(?string $muxer, ?string $writer): int
    {
        return $this->seedPrefilterFile('Tagged ' . count($this->files) . '.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, format: 'Matroska', sourceSize: self::FILE_SIZE, streamSize: 500, overallBitRate: 2_000_000, encodedApplication: $muxer),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'AVC', bitRate: 1_800_000, streamSize: 95500, statisticsWriter: $writer)],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC', bitRate: 128_000, streamSize: 2000)],
        ), self::FILE_SIZE);
    }

    /**
     * An MKV muxed by `$muxer` at 8 Mbps whose video's statistics tags, written by `$writer`, give it
     * `$bitRate`, and whose stream sizes add up to the file with MediaInfo's general remainder.
     */
    private function seedTaggedVideoAt(string $muxer, string $writer, int $bitRate): int
    {
        return $this->seedPrefilterFile('Tagged by ' . strtok($muxer, ' ') . ' at ' . $bitRate . '.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, format: 'Matroska', sourceSize: self::FILE_SIZE, streamSize: 2500, overallBitRate: 8_000_000, encodedApplication: $muxer),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'AVC', bitRate: $bitRate, width: 1920, height: 1080, streamSize: 95500, statisticsWriter: $writer)],
            audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC', bitRate: 128_000, streamSize: 2000)],
        ), self::FILE_SIZE);
    }

    /** @param int<0, max> $size */
    private static function writeFileOfSize(string $path, int $size): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, $size);
        fclose($handle);
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RebuildTrackSizeMetadata
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);

        return new RebuildTrackSizeMetadata(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            self::createStub(RemuxProcessorResolver::class),
            new MediaInfoAnalyzer(),
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(TaskRunFileFactory::class),
            $taskOptions,
            LiveFileQueryFactory::create(),
        );
    }
}
