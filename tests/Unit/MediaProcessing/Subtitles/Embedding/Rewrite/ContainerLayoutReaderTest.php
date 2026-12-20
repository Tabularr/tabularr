<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;
use Tests\Support\TrackRewriteFixtures;

final class ContainerLayoutReaderTest extends TestCase
{
    public function testMatroskaIsReadWithMkvMergeIdentificationAndItsStreamsCountedWithFfprobe(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $commands = [];
        $runner->expects($this->exactly(2))->method('run')
            ->willReturnCallback(static function (CommandLine $command) use (&$commands): Result {
                $commands[] = $command->argv();

                return Result::success();
            });
        $runner->method('stdout')->willReturnOnConsecutiveCalls(
            TrackRewriteFixtures::text('mkv-interleaved.before'),
            self::streams(['video', 'subtitle', 'subtitle', 'audio', 'audio', 'subtitle']),
        );

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(6, $result->getValue()->tracks);
        $this->assertSame('10929894908679319855', $result->getValue()->track(0)?->uid);
        $this->assertSame([
            ['mkvmerge', '-J', '/media/film.mkv'],
            ['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type:stream_disposition=attached_pic', '-of', 'json', '/media/film.mkv'],
        ], $commands);
    }

    public function testATrackMkvMergeCannotReadRefusesTheLayout(): void
    {
        // mkvmerge leaves out a DVB track whose codec data has no headers, as ffmpeg writes one, and says so only in a warning.
        $runner = self::sequence(
            TrackRewriteFixtures::text('mkv-interleaved.before'),
            self::streams(['video', 'subtitle', 'subtitle', 'audio', 'audio', 'subtitle', 'subtitle']),
        );

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isFailure());
        $this->assertSame(
            "The MKV would lose a track mkvmerge cannot read, so nothing was changed\nmkvmerge does not list 1 subtitle track of the video that ffprobe finds: /media/film.mkv",
            $result->getMessage(),
        );
    }

    /**
     * A caller that writes with ffmpeg gets the layout ffprobe reads of a Matroska file mkvmerge
     * cannot read whole, with every track in its order, and each attachment, chapter, and file tag,
     * in place of the refusal.
     */
    public function testAMatroskaFileMkvMergeCannotReadWholeIsReadWithFfprobeForAWriterThatUsesFfmpeg(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $commands = [];
        $runner->expects($this->exactly(3))->method('run')->willReturnCallback(static function (CommandLine $command) use (&$commands): Result {
            $commands[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturnOnConsecutiveCalls(
            TrackRewriteFixtures::text('mkv-interleaved.before'),
            self::streams(['video', 'subtitle', 'subtitle', 'audio', 'audio', 'subtitle', 'subtitle']),
            TrackRewriteFixtures::text('mkv-dvb-ffprobe.before'),
        );

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska, ffmpegWrites: true);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $layout = $result->getValue();
        $this->assertTrue($layout->readWithFfprobe);
        $this->assertSame(
            [[0, 'video', 'hevc'], [1, 'subtitles', 'dvb_subtitle'], [2, 'subtitles', 'hdmv_pgs_subtitle'], [3, 'subtitles', 'ass'], [4, 'audio', 'aac']],
            array_map(static fn($track): array => [$track->index, $track->kind->value, $track->codecId], $layout->tracks),
        );
        $this->assertSame(['ger', 'Deutsch', true], [$layout->tracks[1]->isoLanguage, $layout->tracks[1]->properties->name, $layout->tracks[1]->properties->forced]);
        $this->assertSame(['CUSTOM' => 'kept', 'language' => 'eng'], $layout->tracks[3]->tags, 'A count of the old track is no tag the new one keeps.');
        $this->assertSame(['Font.ttf (font/ttf)', 'cover.jpg (image/jpeg)'], $layout->attachments);
        $this->assertSame([5], $layout->attachmentStreams);
        $this->assertSame([['index' => 6, 'name' => 'cover.jpg', 'mimetype' => 'image/jpeg']], $layout->covers, 'A cover is attached again from a file, because ffmpeg writes a mapped cover as a track.');
        $this->assertSame(['0.000000 Opening', '30.000000 Harbor'], $layout->chapters);
        $this->assertSame(['COMMENT' => 'Made in the lab', 'title' => 'Harbor Lights'], $layout->tags);
        $this->assertSame(['ffprobe', '-v', 'error', '-show_streams', '-show_chapters', '-show_format', '-of', 'json', '/media/film.mkv'], $commands[2]);
    }

    public function testACoverPictureAndAnAttachedFontAreNoTracks(): void
    {
        $runner = self::sequence(
            TrackRewriteFixtures::text('mkv-interleaved.before'),
            self::streams(['video', 'subtitle', 'subtitle', 'audio', 'audio', 'subtitle', 'attachment', 'video'], coverAt: 7),
        );

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isSuccess());
    }

    public function testAVideoFfprobeCannotCountIsNotChanged(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnOnConsecutiveCalls(Result::success(), Result::commandFailure('Command failed with return code: 1'));
        $runner->method('stdout')->willReturnOnConsecutiveCalls(TrackRewriteFixtures::text('mkv-interleaved.before'), 'Invalid data found when processing input');

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isFailure());
        $this->assertStringStartsWith("Could not count the tracks of the MKV with ffprobe, so nothing was changed\n", $result->getMessage());
    }

    public function testTheMp4FamilyIsReadWithFfprobe(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects($this->once())->method('run')
            ->with($this->callback(static fn(CommandLine $command): bool => $command->argv()
                === ['ffprobe', '-v', 'error', '-show_streams', '-show_chapters', '-of', 'json', '/media/film.mp4']), null, true)
            ->willReturn(Result::success());
        $runner->method('stdout')->willReturn(TrackRewriteFixtures::text('mp4-mov-text.before'));

        $result = self::reader($runner)->read('/media/film.mp4', ContainerFormat::Mp4);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(ContainerFormat::Mp4, $result->getValue()->format);
    }

    /** ffprobe 9.1 names a chapter track it cannot find on stderr, and lists every track all the same. */
    public function testWhatFfprobeSaysBesideTheListingIsNoPartOfIt(): void
    {
        $runner = self::runner(Result::success(), TrackRewriteFixtures::text('mp4-mov-text.before'), "[mov,mp4,m4a,3gp,3g2,mj2 @ 0x1] Referenced QT chapter track not found\n");

        $result = self::reader($runner)->read('/media/film.mp4', ContainerFormat::Mp4);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testAnMp4TrackTakesTheNameMediaInfoReads(): void
    {
        $runner = self::runner(Result::success(), TrackRewriteFixtures::text('mp4-mov-text.before'));

        $result = self::reader($runner, [4 => 'Signs & Songs'])->read('/media/film.mp4', ContainerFormat::Mp4);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('Signs & Songs', $result->getValue()->track(4)?->properties->name);
        $this->assertSame('', $result->getValue()->track(1)?->properties->name);
    }

    public function testAnMp4WhoseTitlesCannotBeReadIsRefused(): void
    {
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('read')->willReturn(Result::commandFailure('MediaInfo is missing'));
        $runner = self::runner(Result::success(), TrackRewriteFixtures::text('mp4-mov-text.before'));
        $reader = new ContainerLayoutReader($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), $titles);

        $result = $reader->read('/media/film.mp4', ContainerFormat::Mp4);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('MediaInfo is missing', $result->getMessage());
    }

    public function testAFailedToolRunFailsWithWhatTheToolSaid(): void
    {
        $runner = self::runner(Result::commandFailure('Command failed with return code: 2'), 'Error: not a Matroska file');

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::CommandFailure, $result->getSubtype());
        $this->assertStringContainsString('Error: not a Matroska file', $result->getMessage());
    }

    public function testOutputThatIsNotJsonFails(): void
    {
        $result = self::reader(self::runner(Result::success(), 'Segmentation fault'))->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::InvalidJsonFailure, $result->getSubtype());
    }

    /** A runner whose two runs succeed and print these outputs in turn. */
    private static function sequence(string $first, string $second): CommandRunner&Stub
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('stdout')->willReturnOnConsecutiveCalls($first, $second);

        return $runner;
    }

    /**
     * What ffprobe prints for streams of these codec types, the one at `$coverAt` a cover picture.
     *
     * @param list<string> $types
     */
    private static function streams(array $types, ?int $coverAt = null): string
    {
        $streams = [];
        foreach ($types as $index => $type) {
            $streams[] = ['index' => $index, 'codec_type' => $type, 'disposition' => ['attached_pic' => $index === $coverAt ? 1 : 0]];
        }

        return (string) json_encode(['programs' => [], 'stream_groups' => [], 'streams' => $streams]);
    }

    /** @param Result<null> $run */
    private static function runner(Result $run, string $output, string $said = ''): CommandRunner&Stub
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn($run);
        $runner->method('output')->willReturn($said . $output);
        $runner->method('stdout')->willReturn($output);

        return $runner;
    }

    /** @param array<int, string> $mp4Titles */
    private static function reader(CommandRunner $runner, array $mp4Titles = []): ContainerLayoutReader
    {
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('read')->willReturn(Result::successWithArray($mp4Titles));

        return new ContainerLayoutReader($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), $titles);
    }
}
