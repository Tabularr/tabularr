<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackCompiledPlanFactory;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackCompiledPlanFactoryTest extends TestCase
{
    public function testUnchangedTrackEmitsLeaveTitleAndNullLanguageEdit(): void
    {
        $track = $this->stream(language: 'en', sourceTitle: 'Main', title: 'Main');
        $entry = TrackCompiledPlanFactory::entry($this->preview([$track]));

        self::assertCount(1, $entry->tracks);
        $spec = $entry->tracks[0];
        self::assertSame('leave', $spec->titleEdit->operation);
        self::assertNull($spec->titleEdit->value);
        self::assertNull($spec->languageEdit);
    }

    public function testChangedTitleEmitsSetOperationWithNewValue(): void
    {
        $track = $this->stream(language: 'en', sourceTitle: 'Old', title: 'New');
        $spec = TrackCompiledPlanFactory::entry($this->preview([$track]))->tracks[0];

        self::assertSame('set', $spec->titleEdit->operation);
        self::assertSame('New', $spec->titleEdit->value);
    }

    public function testTitleDifferingOnlyByWhitespaceIsTreatedAsLeave(): void
    {
        // The factory compares trimmed titles, so surrounding whitespace is not a change.
        $track = $this->stream(language: 'en', sourceTitle: 'Main', title: '  Main  ');
        $spec = TrackCompiledPlanFactory::entry($this->preview([$track]))->tracks[0];

        self::assertSame('leave', $spec->titleEdit->operation);
    }

    public function testChangedLanguageIsCarriedAsLanguageEdit(): void
    {
        $track = $this->stream(language: 'de', sourceLanguage: 'en', sourceTitle: 'x', title: 'x');
        $spec = TrackCompiledPlanFactory::entry($this->preview([$track]))->tracks[0];

        self::assertSame('de', $spec->languageEdit);
    }

    public function testRemovedTracksAreExcludedFromThePlan(): void
    {
        $kept = $this->stream(language: 'en', sourceTitle: 'Keep', title: 'Keep', uid: 'keep');
        $dropped = $this->stream(language: 'en', sourceTitle: 'Drop', title: 'Drop', uid: 'drop');
        $dropped->removed = true;

        $entry = TrackCompiledPlanFactory::entry($this->preview([$kept, $dropped]));

        self::assertCount(1, $entry->tracks);
        self::assertSame('keep', $entry->tracks[0]->uid);
    }

    public function testEntryCarriesFileIdentityAndTrackAttributes(): void
    {
        $track = $this->stream(language: 'en', sourceTitle: 'x', title: 'x', uid: 'u1');
        $track->flags['default'] = TrackFlagEdit::On;

        $entry = TrackCompiledPlanFactory::entry($this->preview([$track]));

        self::assertSame(42, $entry->mediaFileId);
        self::assertSame('D:/movie.mkv', $entry->path);
        self::assertSame('mkv', $entry->container);
        $spec = $entry->tracks[0];
        self::assertSame('u1', $spec->uid);
        self::assertSame(StreamKind::Audio, $spec->streamKind);
        self::assertSame(TrackFlagEdit::On, $spec->flags['default']);
    }

    // --- helpers -----------------------------------------------------------

    /**
 * @param list<TrackCompiledStream> $tracks
 */
    private function preview(array $tracks): TrackCompilationPreview
    {
        return new TrackCompilationPreview(42, 'D:/movie.mkv', 'mkv', $tracks);
    }

    private function stream(
        string $language,
        string $sourceTitle,
        string $title,
        string $sourceLanguage = 'en',
        string $uid = 'a',
    ): TrackCompiledStream {
        $snapshot = TrackSnapshotFactory::create(
            $uid,
            StreamKind::Audio,
            0,
            0,
            $sourceLanguage,
            $sourceLanguage,
            $sourceTitle,
            'AAC',
            2,
            'stereo',
            '',
            [],
        );
        $track = new TrackCompiledStream($snapshot);
        $track->language = $language;
        $track->title = $title;
        return $track;
    }
}
