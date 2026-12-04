<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackCompilationPreviewTest extends TestCase
{
    public function testKeptTracksExcludesRemovedAndReindexes(): void
    {
        $first = $this->stream('a');
        $removed = $this->stream('b');
        $removed->removed = true;
        $last = $this->stream('c');

        $preview = new TrackCompilationPreview(1, 'D:/m.mkv', 'mkv', [$first, $removed, $last]);
        $kept = $preview->keptTracks();

        self::assertCount(2, $kept);
        self::assertSame('a', $kept[0]->source->uid);
        // array_values reindexes so the removed slot leaves no gap at index 1.
        self::assertSame('c', $kept[1]->source->uid);
    }

    public function testKeptTracksReturnsEmptyWhenEverythingRemoved(): void
    {
        $only = $this->stream('a');
        $only->removed = true;
        $preview = new TrackCompilationPreview(1, 'D:/m.mkv', 'mkv', [$only]);
        self::assertSame([], $preview->keptTracks());
    }

    public function testKeptTracksReturnsAllWhenNothingRemoved(): void
    {
        $preview = new TrackCompilationPreview(1, 'D:/m.mkv', 'mkv', [$this->stream('a'), $this->stream('b')]);
        self::assertCount(2, $preview->keptTracks());
    }

    public function testToEntryProjectsPreviewIntoPlanEntry(): void
    {
        $preview = new TrackCompilationPreview(7, 'D:/m.mkv', 'mkv', [$this->stream('a')]);
        $entry = $preview->toEntry();
        self::assertSame(7, $entry->mediaFileId);
        self::assertSame('D:/m.mkv', $entry->targetPath());
        self::assertCount(1, $entry->tracks);
    }

    public function testAPreviewIsNotSkippedAndHasNoNotesUnlessTheCompilerSaysSo(): void
    {
        $preview = new TrackCompilationPreview(1, 'D:/m.mkv', 'mkv', [$this->stream('a')]);

        self::assertFalse($preview->skipped);
        self::assertSame('', $preview->skipReason);
        self::assertSame([], $preview->notes);
    }

    // --- helpers -----------------------------------------------------------

    private function stream(string $uid): TrackCompiledStream
    {
        $snapshot = TrackSnapshotFactory::create($uid, StreamKind::Audio, 0, 0, 'en', 'en', '', 'AAC', 2, 'stereo', '', []);
        return new TrackCompiledStream($snapshot);
    }
}
