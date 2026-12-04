<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Pipeline\Services;

use App\Config\Config;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\GeneratedMedia;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** A real mkvmerge run with the options writes the tracks a generated file holds. */
final class MkvSourceTracksToolsTest extends TestCase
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

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function containers(): iterable
    {
        $maps = ['-map', '0:v', '-map', '1:a', '-map', '2:a', '-metadata:s:v:0', 'title=Picture', '-metadata:s:a:0', 'language=eng', '-metadata:s:a:0', 'title=English', '-metadata:s:a:1', 'language=jpn', '-metadata:s:a:1', 'title=Japanese'];
        $h264 = ['-c:v', 'libx264', '-c:a', 'aac', ...$maps];
        $subtitles = ['-map', '3:s', '-map', '4:s', '-c:s', 'mov_text', '-metadata:s:s:0', 'language=eng', '-metadata:s:s:0', 'title=Signs', '-metadata:s:s:1', 'language=fra'];
        $flags = ['-disposition:a:0', 'comment', '-disposition:a:1', 'default', '-disposition:s:0', 'forced', '-disposition:s:1', 'default'];
        yield 'mp4' => ['mp4', [...$h264, ...$subtitles, ...$flags, '-f', 'mp4'], ['video und Picture D--', 'audio eng English --C', 'audio jpn Japanese D--', 'subtitles eng Signs -F-', 'subtitles fre  D--']];
        yield 'm4v' => ['m4v', [...$h264, ...$subtitles, ...$flags, '-f', 'mp4'], ['video und Picture D--', 'audio eng English --C', 'audio jpn Japanese D--', 'subtitles eng Signs -F-', 'subtitles fre  D--']];
        yield 'mp4 with no titles' => ['mp4', ['-c:v', 'libx264', '-c:a', 'aac', '-map', '0:v', '-map', '1:a', '-f', 'mp4'], ['video und  D--', 'audio und  D--']];
        // QuickTime holds no role, and no forced flag.
        yield 'mov' => ['mov', [...$h264, '-disposition:a:0', '0', '-disposition:a:1', 'default', '-f', 'mov'], ['video und Picture D--', 'audio eng English ---', 'audio jpn Japanese D--']];
        // AVI holds titles alone, so every track is a default one.
        yield 'avi' => ['avi', ['-c:v', 'mpeg4', '-c:a', 'mp2', ...$maps], ['video und Picture D--', 'audio und English D--', 'audio und Japanese D--']];
        // A transport stream holds languages alone.
        yield 'ts' => ['ts', [...$h264, '-f', 'mpegts'], ['video und  D--', 'audio eng  D--', 'audio jpn  D--']];
        yield 'webm' => ['webm', ['-c:v', 'libvpx', '-deadline', 'realtime', '-c:a', 'libvorbis', ...$maps, '-disposition:a:0', '0', '-disposition:a:1', 'default'], ['video und Picture ---', 'audio eng English ---', 'audio jpn Japanese D--']];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('containers')]
    public function testTheMkvHoldsWhatTheSourceHolds(string $extension, array $arguments, array $expected): void
    {
        $media = $this->media('mkv-source');
        $source = $media->root . '/source.' . $extension;
        $media->ffmpeg([...GeneratedMedia::PICTURE_AND_TONES, '-i', $media->subtitle(), '-i', $media->subtitle('second.srt'), ...$arguments, $source]);
        $probe = new FfprobeClient($media->runner, $media->handler, ToolPaths::offPath());
        $tracks = new MkvSourceTracks(
            new MkvMergeProvider(self::createStub(Config::class), $media->logger, $media->handler, self::createStub(MkvMergeMetadataCache::class), $media->runner, ToolPaths::offPath(), FixedWritePolicy::readAndWrite()),
            $probe,
            new Mp4TrackTitles($media->runner, ToolPaths::offPath(), $probe, $media->handler),
            new LanguageUtils(),
            $media->handler,
        );

        $options = $tracks->options($source);
        self::assertTrue($options->isSuccess(), $options->getMessage());
        $media->run(['mkvmerge', '-q', '-o', $media->root . '/out.mkv', ...$options->getValue(), $source]);

        self::assertSame($expected, $media->matroskaTracks($media->root . '/out.mkv'));
    }
}
