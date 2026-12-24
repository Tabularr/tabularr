<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Splitting;

use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitOptions;
use App\MediaProcessing\Splitting\SplitPartWriter;
use App\MediaProcessing\Splitting\SplitSegment;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\GeneratedMedia;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** A real split of a generated file gives both parts what the file had. */
final class SplitPartWriterToolsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private function media(string $name): GeneratedMedia
    {
        $root = $this->createTemporaryDirectory($name);
        $logger = new SpyLogger();

        return new GeneratedMedia($root, $logger, new ResultHandler($logger), new CommandRunner(
            new SystemMonotonicClock(),
            $logger,
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($root . '/runtime'),
            new NoCommandDeadline(),
        ));
    }

    /** @return list<SplitSegment> */
    private function split(GeneratedMedia $media, string $source): array
    {
        mkdir($media->root . '/parts');
        $probe = new FfprobeClient($media->runner, $media->handler, ToolPaths::offPath());
        $copy = new Mp4StreamCopy(
            new Mp4ChapterStreams($probe, $media->handler),
            new Mp4TrackTitles($media->runner, ToolPaths::offPath(), $probe, $media->handler),
            new Mp4TrackLanguages(new LanguageUtils(), $probe),
            new \App\MediaProcessing\Pipeline\Services\Mp4DolbyVision($probe, $media->handler, new \App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords()),
            \Tests\Support\Mp4DolbyVisionFactory::finisher(),
        );
        $writer = new SplitPartWriter($probe, $media->runner, ToolPaths::offPath(), TempPathProviderFactory::under($media->root . '/scratch'), $copy, $media->handler, $media->logger);
        $splitter = new MediaSplitter(new SplitSegmentNamer(), $media->runner, $media->handler, $media->logger, ToolPaths::offPath(), FileTransferFactory::sameDevice(), OutputTempPaths::under($media->root . '/parts'), FixedLongNameConfig::policy(), $writer, \Tests\Support\ExactCutterFactory::unread(), \Tests\Support\TrackPropertiesFactory::none(), \Tests\Support\KeyframePartLinesFactory::none(), \Tests\Support\LeadingPicturesFactory::none());
        $result = $splitter->cut($source, [2.0], [
            ['season' => 'S01', 'number' => 'E01', 'title' => 'Pilot', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
            ['season' => 'S01', 'number' => 'E02', 'title' => 'Second', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
        ], 4.0, new SplitOptions());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $result->getValue());

        return $result->getValue();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAMatroskaFileSplits(bool $chaptered): void
    {
        $media = $this->media('split-mkv');
        file_put_contents($media->root . '/note.txt', 'attached');
        $media->ffmpeg([
            ...GeneratedMedia::PICTURE_AND_TONES, '-i', $media->subtitle(), '-i', $media->subtitle('second.srt'), '-f', 'ffmetadata', '-i', $media->chapters(),
            '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:s', '-map', '4:s', '-map_metadata', '5', '-map_chapters', $chaptered ? '5' : '-1',
            '-c:v', 'libx264', '-g', '25', '-bf', '0', '-c:a', 'aac', '-c:s', 'srt', '-metadata:s:a:0', 'language=eng', '-metadata:s:a:0', 'title=English', '-metadata:s:a:1', 'language=jpn',
            '-metadata:s:s:0', 'language=eng', '-metadata:s:s:1', 'language=fra',
            '-disposition:v:0', 'default', '-disposition:a:0', '0', '-disposition:a:1', 'comment', '-disposition:s:0', 'forced', '-disposition:s:1', '0',
            '-attach', $media->root . '/note.txt', '-metadata:s:t:0', 'mimetype=text/plain', '-attach', $media->cover(), '-metadata:s:t:1', 'mimetype=image/jpeg', $media->root . '/raw.mkv',
        ]);
        // mkvmerge measures each track, as it does in most files.
        $source = $media->root . '/source.mkv';
        $media->run(['mkvmerge', '-q', '-o', $source, $media->root . '/raw.mkv']);
        $expected = ['video und  D--', 'audio eng English ---', 'audio jpn  --C', 'subtitles eng  -F-', 'subtitles fre  ---'];
        self::assertSame($expected, $media->matroskaTracks($source));

        $chapters = [];
        foreach ($this->split($media, $source) as $part) {
            self::assertSame($expected, $media->matroskaTracks($part->tempPath));
            self::assertSame(['front.jpg image/jpeg', 'note.txt text/plain'], self::sorted($media->attachments($part->tempPath)));
            $chapters[] = $media->chapterNames($part->tempPath);
            foreach ($media->streams($part->tempPath) as $stream) {
                $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
                self::assertSame([], preg_grep('/^(BPS|NUMBER_OF|_STATISTICS)/i', array_map(strval(...), array_keys($tags))));
            }
        }
        self::assertSame($chaptered ? [['Opening 0.0-1.5', 'Ending 1.5-2.0'], ['Ending 0.0-2.0']] : [[], []], $chapters);
        self::assertSame([], glob($media->root . '/scratch/*/split-*') ?: []);
    }

    #[TestWith(['mp4', true])]
    #[TestWith(['mp4', false])]
    #[TestWith(['m4v', true])]
    public function testAnMp4Splits(string $extension, bool $chaptered): void
    {
        $media = $this->media('split-mp4');
        $source = $media->root . '/source.' . $extension;
        $media->ffmpeg([
            ...GeneratedMedia::PICTURE_AND_TONES, '-i', $media->subtitle(), '-f', 'ffmetadata', '-i', $media->chapters(), '-i', $media->cover(),
            '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:s', '-map', '5:v', '-map_metadata', '4', '-map_chapters', $chaptered ? '4' : '-1',
            '-c:v:0', 'libx264', '-g', '25', '-bf', '0', '-c:v:1', 'copy', '-disposition:v:1', 'attached_pic', '-c:a', 'aac', '-c:s', 'mov_text',
            '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=jpn', '-metadata:s:s:0', 'language=eng',
            '-disposition:a:0', '0', '-disposition:a:1', 'default+comment', '-disposition:s:0', 'default+forced', '-f', 'mp4', $source,
        ]);
        $expected = ['video default', 'audio ', 'audio default+comment', 'subtitle default+forced', 'video attached_pic'];
        self::assertSame($expected, self::flags($media->streams($source)));

        $chapters = [];
        foreach ($this->split($media, $source) as $part) {
            self::assertSame($expected, self::flags($media->streams($part->tempPath)));
            $chapters[] = $media->chapterNames($part->tempPath);
        }
        self::assertSame($chaptered ? [['Opening 0.0-1.5', 'Ending 1.5-2.0'], ['Ending 0.0-2.0']] : [[], []], $chapters);
    }

    /**
     * Each stream with its dispositions, without the chapter text.
     *
     * @param list<array<array-key, mixed>> $streams
     * @return list<string>
     */
    private static function flags(array $streams): array
    {
        $flags = [];
        foreach ($streams as $stream) {
            $type = $stream['codec_type'] ?? null;
            if (is_string($type) && $type !== 'data' && is_array($stream['disposition'] ?? null)) {
                $flags[] = $type . ' ' . implode('+', array_keys(array_filter($stream['disposition'])));
            }
        }

        return $flags;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
