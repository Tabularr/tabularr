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
    public function testMatroskaIsReadWithMkvMergeIdentification(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects($this->once())->method('run')
            ->with($this->callback(static fn(CommandLine $command): bool => $command->argv() === ['mkvmerge', '-J', '/media/film.mkv']), null, false)
            ->willReturn(Result::success());
        $runner->method('output')->willReturn(TrackRewriteFixtures::text('mkv-interleaved.before'));

        $result = self::reader($runner)->read('/media/film.mkv', ContainerFormat::Matroska);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(6, $result->getValue()->tracks);
        $this->assertSame('10929894908679319855', $result->getValue()->track(0)?->uid);
    }

    public function testTheMp4FamilyIsReadWithFfprobe(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects($this->once())->method('run')
            ->with($this->callback(static fn(CommandLine $command): bool => $command->argv()
                === ['ffprobe', '-v', 'error', '-show_streams', '-show_chapters', '-of', 'json', '/media/film.mp4']), null, true)
            ->willReturn(Result::success());
        $runner->method('output')->willReturn(TrackRewriteFixtures::text('mp4-mov-text.before'));

        $result = self::reader($runner)->read('/media/film.mp4', ContainerFormat::Mp4);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(ContainerFormat::Mp4, $result->getValue()->format);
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

    /** @param Result<null> $run */
    private static function runner(Result $run, string $output): CommandRunner&Stub
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn($run);
        $runner->method('output')->willReturn($output);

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
