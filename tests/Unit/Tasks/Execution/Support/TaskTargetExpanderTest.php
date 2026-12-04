<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\Support\TaskTargetExpander;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskTargetExpanderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('targetresolver');
    }

    private function resolver(): TaskTargetExpander
    {
        return new TaskTargetExpander(self::createStub(LoggerInterface::class));
    }

    private function touch(string $relative): string
    {
        $path = $this->tempRoot . '/' . $relative;
        file_put_contents($path, 'x');
        return $path;
    }

    public function testReturnsPathsUnchangedWhenSidecarResolutionIsOff(): void
    {
        $video = $this->touch('Show.S01E01.mkv');
        $this->touch('Show.S01E01.srt');

        $result = $this->resolver()->resolve([$video], false, ['srt', 'ass']);

        $this->assertSame([$video], $result);
    }

    public function testExpandsRejectedVideoTargetToBasenameStemSidecars(): void
    {
        $video = $this->touch('Show.S01E01.mkv');
        $srt = $this->touch('Show.S01E01.en.srt');
        $ass = $this->touch('Show.S01E01.ass');
        // Unrelated sidecar of a different episode must NOT be pulled in.
        $this->touch('Show.S01E02.srt');
        // Prefix collision must NOT match (stem boundary requires a following ".").
        $this->touch('Show.S01E010.srt');

        $result = $this->resolver()->resolve([$video], true, ['srt', 'ass']);

        sort($result);
        $expected = [$ass, $srt, $video];
        sort($expected);
        $this->assertSame($expected, $result);
    }

    public function testAcceptedSubtitleTargetIsPassedThroughUntouched(): void
    {
        // A caller selected the .srt directly. It already matches include_extensions,
        // so no expansion happens and no other siblings are substituted in.
        $srt = $this->touch('Show.S01E01.en.srt');
        $this->touch('Show.S01E01.ass');
        $this->touch('Show.S01E01.mkv');

        $result = $this->resolver()->resolve([$srt], true, ['srt', 'ass']);

        $this->assertSame([$srt], $result);
    }

    public function testMissingOptionalSidecarIsDebugOnlyAndDropsNothing(): void
    {
        $video = $this->touch('Lonely.S01E01.mkv');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->once())->method('debug');

        $result = (new TaskTargetExpander($logger))->resolve([$video], true, ['srt', 'ass']);

        // The original target is retained even when no sidecars are found.
        $this->assertSame([$video], $result);
    }

    public function testUnreadableSidecarDirectoryStillWarns(): void
    {
        $video = $this->touch('Unreadable.S01E01.mkv');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Could not inspect'));

        $resolver = new TaskTargetExpander(
            $logger,
            static fn(string $directory): false => false,
        );

        self::assertSame([$video], $resolver->resolve([$video], true, ['srt']));
    }

    public function testExistingUnreadableSidecarStillWarns(): void
    {
        $video = $this->touch('Unreadable.S01E01.mkv');
        $this->touch('Unreadable.S01E01.en.srt');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('exists but cannot be read'));

        $resolver = new TaskTargetExpander(
            $logger,
            null,
            static fn(string $path): bool => false,
        );

        self::assertSame([$video], $resolver->resolve([$video], true, ['srt']));
    }

    public function testMalformedDirectoryEntryWarnsWithoutBreakingExpansion(): void
    {
        $video = $this->touch('Malformed.S01E01.mkv');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('malformed directory entry'));

        $resolver = new TaskTargetExpander(
            $logger,
            static fn(string $directory): array => [123],
        );

        self::assertSame([$video], $resolver->resolve([$video], true, ['srt']));
    }

    public function testEmptyIncludeExtensionsDisablesExpansion(): void
    {
        $video = $this->touch('Show.S01E01.mkv');
        $this->touch('Show.S01E01.srt');

        $result = $this->resolver()->resolve([$video], true, []);

        $this->assertSame([$video], $result);
    }

    public function testDeduplicatesWhenSiblingIsAlsoAnExplicitTarget(): void
    {
        $video = $this->touch('Show.S01E01.mkv');
        $srt = $this->touch('Show.S01E01.srt');

        $result = $this->resolver()->resolve([$video, $srt], true, ['srt', 'ass']);

        $this->assertCount(2, $result);
        $this->assertContains($video, $result);
        $this->assertContains($srt, $result);
    }

    public function testPassThroughTargetsDoNotStopLaterExpansion(): void
    {
        $accepted = $this->touch('First.srt');
        $video = $this->touch('Second.mkv');
        $sidecar = $this->touch('Second.SRT');
        $missing = $this->tempRoot . '/missing.mkv';
        $paths = [$accepted, $missing, $this->tempRoot, $video];

        self::assertSame([...$paths, $sidecar], $this->resolver()->resolve($paths, true, [' SRT ']));
        self::assertSame($paths, $this->resolver()->resolve($paths, false, ['srt']));
        self::assertSame([...$paths, $video], $this->resolver()->resolve([...$paths, $video], true, []));
    }

    public function testAcceptedUppercaseSubtitleDoesNotExpand(): void
    {
        $accepted = $this->touch('Episode.SRT');
        $this->touch('Episode.ass');

        self::assertSame([$accepted], $this->resolver()->resolve([$accepted], true, ['srt', 'ass']));
    }

    public function testMissingSidecarsDoNotStopLaterTargets(): void
    {
        $lonely = $this->touch('Lonely.mkv');
        $video = $this->touch('Episode.mkv');
        $sidecar = $this->touch('Episode.srt');

        self::assertSame([$lonely, $video, $sidecar], $this->resolver()->resolve([$lonely, $video], true, ['srt']));
    }

    public function testMalformedAndUnreadableEntriesDoNotHideLaterSidecars(): void
    {
        $video = $this->touch('Episode.mkv');
        $unreadable = $this->touch('Episode.en.srt');
        $sidecar = $this->touch('Episode.fr.srt');
        $resolver = new TaskTargetExpander(
            self::createStub(LoggerInterface::class),
            static fn(string $directory): array => [123, 'Episode.en.srt', 'Episode.fr.srt'],
            static fn(string $path): bool => $path !== $unreadable,
        );

        self::assertSame([$video, $sidecar], $resolver->resolve([$video], true, ['srt']));
    }

}
