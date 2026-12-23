<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\TrackRemoval;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackRemoval\ImageTrackRemovalSelection;
use App\Tasks\User\Convert\RemoveImageTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Tasks\ProvidesTaskFileInstaller;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** Verifies generated media through real probes, remuxers, the writer and the installer. */
final class RemoveImageTracksToolsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesTaskFileInstaller;

    /** @param list<string> $arguments */
    private function command(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(30);
        $code = $process->run();
        self::assertContains($code, $arguments[0] === 'mkvmerge' ? [0, 1] : [0], $process->getErrorOutput() . $process->getOutput());
        return $process->getOutput();
    }

    /**
     * Validates a tool's JSON object before its fields enter the test.
     * @return array<string, mixed>
     */
    private function document(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $document = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $document[$key] = $value;
        }
        return $document;
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $value): array
    {
        self::assertIsArray($value);
        $rows = [];
        foreach ($value as $row) {
            self::assertIsArray($row);
            $fields = [];
            foreach ($row as $key => $field) {
                self::assertIsString($key);
                $fields[$key] = $field;
            }
            $rows[] = $fields;
        }
        return $rows;
    }

    /** @return array{tracks: list<array<string, mixed>>, attachments: list<array<string, mixed>>, chapters: list<array<string, mixed>>} */
    private function inventory(string $path): array
    {
        $document = $this->document($this->command(['mkvmerge', '-J', $path]));
        return ['tracks' => $this->rows($document['tracks']), 'attachments' => $this->rows($document['attachments']), 'chapters' => $this->rows($document['chapters'])];
    }

    /** @param list<string> $arguments */
    private function ffmpeg(array $arguments): void
    {
        $this->command(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$arguments]);
    }

    private function fixture(string $root, string $kind): string
    {
        $this->ffmpeg(['-f', 'lavfi', '-i', 'color=c=blue:s=64x64:r=25:d=1', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-c:v', 'libx264', '-c:a', 'aac', $root . '/video.mkv']);
        file_put_contents($root . '/sub.srt', "1\n00:00:00,000 --> 00:00:00,800\nSubtitle\n");
        file_put_contents($root . '/chapters.txt', "CHAPTER01=00:00:00.000\nCHAPTER01NAME=Opening\n");
        $this->command(['mkvmerge', '-o', $root . '/base.mkv', '--chapters', $root . '/chapters.txt', $root . '/video.mkv', $root . '/sub.srt']);
        if ($kind === 'plain') {
            return $root . '/base.mkv';
        }
        $codec = $kind === 'png' ? 'png' : 'mjpeg';
        $this->ffmpeg(['-f', 'lavfi', '-i', 'color=c=red:s=64x64:r=1:d=1', '-c:v', $codec, $root . '/image.mkv']);
        if ($kind === 'only') {
            return $root . '/image.mkv';
        }
        $this->ffmpeg(['-f', 'lavfi', '-i', 'color=c=red:s=64x64', '-frames:v', '1', $root . '/cover.jpg']);
        if ($kind === 'mp4' || $kind === 'm4v') {
            $path = $root . '/source.' . $kind;
            $this->ffmpeg(['-i', $root . '/base.mkv', '-i', $root . '/cover.jpg', '-map', '0:v', '-map', '0:a', '-map', '0:s', '-map', '1:v', '-c', 'copy', '-c:s', 'mov_text', '-disposition:v:1', 'attached_pic', $path]);
            return $path;
        }
        if ($kind === 'mov') {
            $path = $root . '/source.mov';
            $this->ffmpeg(['-i', $root . '/base.mkv', '-i', $root . '/cover.jpg', '-map', '0:v', '-map', '0:a', '-map', '0:s', '-map', '1:v', '-c', 'copy', '-c:s', 'mov_text', $path]);
            return $path;
        }
        file_put_contents($root . '/one.ttf', pack('Nnnnn', 0x00010000, 0, 0, 0, 0));
        file_put_contents($root . '/two.ttf', pack('Nnnnn', 0x00010000, 0, 0, 0, 0) . 'second');
        $path = $root . '/source.mkv';
        $this->command([
            'mkvmerge', '-o', $path,
            ...($kind === 'attachments' ? [] : ['--track-order', '0:0,1:0,0:1,0:2']),
            '--attachment-mime-type', 'image/jpeg', '--attach-file', $root . '/cover.jpg',
            '--attachment-mime-type', 'font/ttf', '--attach-file', $root . '/one.ttf',
            '--attachment-mime-type', 'application/x-truetype-font', '--attach-file', $root . '/two.ttf',
            $root . '/base.mkv',
            ...($kind === 'attachments' ? [] : [$root . '/image.mkv']),
        ]);
        return $path;
    }

    /** @return iterable<string, array{string, bool, bool, bool}> */
    public static function cases(): iterable
    {
        yield 'native MJPEG preserves attachments' => ['mjpeg', false, false, false];
        yield 'PNG preserves streams chapters and fonts' => ['png', false, false, false];
        yield 'image attachments removed' => ['mjpeg', true, false, false];
        yield 'attachment only removal' => ['attachments', true, false, false];
        yield 'MP4 cover removed' => ['mp4', false, false, false];
        yield 'M4V cover removed' => ['m4v', false, false, false];
        yield 'MOV image track removed' => ['mov', false, false, false];
        yield 'image only unchanged' => ['only', true, false, false];
        yield 'no image unchanged' => ['plain', true, false, false];
        yield 'dry run unchanged' => ['mjpeg', true, true, false];
        yield 'held output preserves source' => ['mjpeg', true, false, true];
    }

    #[DataProvider('cases')]
    public function testGeneratedMedia(string $kind, bool $attachments, bool $dry, bool $hold): void
    {
        $root = $this->createTemporaryDirectory('image-removal-tools');
        $source = $this->fixture($root, $kind);
        $before = hash_file('sha256', $source);
        $extension = pathinfo($source, PATHINFO_EXTENSION);
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $tempPaths = TempPathProviderFactory::under($root . '/runtime');
        $runner = new CommandRunner(new SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), $tempPaths, new NoCommandDeadline());
        $tools = ToolPaths::offPath();
        $mkvmerge = new MkvMergeProvider($config, $logger, $handler, self::createStub(MkvMergeMetadataCache::class), $runner, $tools, FixedWritePolicy::readAndWrite());
        $ffprobe = new FfprobeClient($runner, $handler, $tools);
        $json = $this->document($this->command(['mediainfo', '--Output=JSON', $source]));
        $record = (new MediaInfoJsonParser($logger, new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 0, (int) filemtime($source), (int) filesize($source));
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(\App\Core\Models\Result::successWithObject($record));
        $output = $root . '/edited.' . $extension;
        $temps = new LedgeredOutputTempPaths($root . '/remux.' . $extension);
        $installer = $this->taskFileInstaller($output, $root . '/original.' . $extension, $run, FileTransferFactory::sameDevice(), $temps);
        $ffmpeg = new FfmpegProcessor($logger, $handler, $installer, $temps, $tempPaths, $runner, self::createStub(SubtitleContainerAnalyzer::class), $tools, new TrackEditOutputVerifier($ffprobe, $handler), streamCopy: new \App\MediaProcessing\Pipeline\Services\Mp4StreamCopy(new \App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams($ffprobe, $handler), new \App\MediaProcessing\Pipeline\Services\Mp4TrackTitles($runner, $tools, $ffprobe, $handler), new \App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages(new LanguageUtils(), $ffprobe), new \App\MediaProcessing\Pipeline\Services\Mp4DolbyVision($ffprobe, $handler, new \App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords()), \Tests\Support\Mp4DolbyVisionFactory::finisher()));
        $writer = new TrackRemovalWriter($handler, $installer, $temps, $runner, $tools, $ffmpeg, $run, UnreadSourceFactory::reading());
        $options = new TaskRunOptions();
        $options->initialize(['remove_image_attachments' => $attachments]);
        $task = new RemoveImageTracks($config, $logger, $handler, $media, new ImageTrackRemovalSelection($mkvmerge, $ffprobe, $handler), $writer, $installer, $options, \Tests\Support\Tasks\LiveFileQueryFactory::create());
        $file = new TaskRunFile($source);
        $file->setHoldsOutput($hold);
        $beforeProbe = $this->inventory($source);
        $result = $task->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage() . json_encode($logger->entries));
        $outcome = $result->getValue();
        if ($dry || in_array($kind, ['only', 'plain'], true)) {
            self::assertSame($before, hash_file('sha256', $source));
            self::assertFileDoesNotExist($output);
            self::assertSame($dry, $outcome->wouldChange);
            self::assertFalse($outcome->changed);
            self::assertSame($kind === 'only', $outcome->isSkipped());
            return;
        }
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        if ($hold) {
            self::assertSame($before, hash_file('sha256', $source));
            $held = $file->takeHeldOutput();
            self::assertNotNull($held);
            $output = $held->tempPath;
        } else {
            self::assertNotNull($file->getReplacement());
            self::assertSame($output, $file->getEffectivePath());
        }
        $afterProbe = $this->inventory($output);
        $retained = array_values(array_filter($beforeProbe['tracks'], static fn(array $track): bool => $track['type'] !== 'video' || $track['id'] === 0));
        self::assertSame(array_column($retained, 'type'), array_column($afterProbe['tracks'], 'type'));
        self::assertCount(1, array_filter($afterProbe['tracks'], static fn(array $track): bool => $track['type'] === 'video'));
        self::assertSame(array_column(array_values(array_filter($beforeProbe['tracks'], static fn(array $track): bool => $track['type'] !== 'video' || $track['id'] === 0)), 'codec'), array_column($afterProbe['tracks'], 'codec'));
        self::assertSame($beforeProbe['chapters'], $afterProbe['chapters']);
        if ($extension === 'mkv') {
            self::assertSame($attachments ? ['one.ttf', 'two.ttf'] : ['cover.jpg', 'one.ttf', 'two.ttf'], array_column($afterProbe['attachments'], 'file_name'));
            $kept = array_values(array_filter($beforeProbe['tracks'], static fn(array $track): bool => $track['type'] !== 'video' || $track['id'] === 0));
            self::assertSame(array_column(array_column($kept, 'properties'), 'uid'), array_column(array_column($afterProbe['tracks'], 'properties'), 'uid'));
        } else {
            $probe = $this->document($this->command(['ffprobe', '-v', 'error', '-show_streams', '-of', 'json', $output]));
            $streams = $this->rows($probe['streams']);
            self::assertSame(['video', 'audio', 'subtitle', 'data'], array_column($streams, 'codec_type'));
            self::assertSame([], $afterProbe['attachments']);
        }
        $task->processItemCleanup($file);
    }
}
