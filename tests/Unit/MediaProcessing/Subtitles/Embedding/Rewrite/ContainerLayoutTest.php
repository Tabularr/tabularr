<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Models\ResultSubtype;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRewriteFixtures;

final class ContainerLayoutTest extends TestCase
{
    public function testMkvMergeListsEveryTrackInFileOrder(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $this->assertSame(ContainerFormat::Matroska, $layout->format);
        $this->assertSame(
            [TrackKind::Video, TrackKind::Subtitles, TrackKind::Subtitles, TrackKind::Audio, TrackKind::Audio, TrackKind::Subtitles],
            array_map(static fn($track) => $track->kind, $layout->tracks),
        );
        $this->assertSame([0, 1, 2, 3, 4, 5], array_map(static fn($track) => $track->index, $layout->tracks));
        $this->assertSame('241219e0be9e10efc3ef8f8f19a984ce', $layout->segmentUid);
        $this->assertSame(0, $layout->attachmentCount);
        $this->assertSame(0, $layout->chapterCount);
    }

    public function testAUidPastTheIntegerRangeKeepsEveryDigit(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $this->assertSame('10929894908679319855', $layout->track(0)?->uid);
        $this->assertSame('2805634150003268186', $layout->track(5)?->uid);
    }

    public function testATrackCarriesItsPropertiesAndCompression(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $srt = $layout->track(5);
        $pgs = $layout->track(1);

        $this->assertNotNull($srt);
        $this->assertNotNull($pgs);
        $this->assertSame('S_TEXT/UTF8', $srt->codecId);
        $this->assertSame('eng', $srt->isoLanguage);
        $this->assertSame('en', $srt->properties->language);
        $this->assertSame('English', $srt->properties->name);
        $this->assertTrue($srt->properties->default);
        $this->assertTrue($srt->properties->enabled);
        $this->assertFalse($srt->properties->forced);
        $this->assertFalse($srt->zlibCompressed);
        $this->assertTrue($pgs->zlibCompressed);
        $this->assertSame('', $pgs->properties->name);
    }

    public function testChaptersAreCountedAcrossEditions(): void
    {
        $this->assertSame(13, TrackRewriteFixtures::layout('mkv-ass-first.before')->chapterCount);
    }

    public function testATrackWithOnlyAnIsoLanguageHandsThatCodeBack(): void
    {
        $before = TrackRewriteFixtures::layout('mkv-ass-first.before')->track(2);
        $after = TrackRewriteFixtures::layout('mkv-ass-first.after')->track(2);

        $this->assertSame('jpn', $before?->properties->language);
        $this->assertSame('ja', $after?->properties->language);
        $this->assertSame('jpn', $after->isoLanguage);
    }

    public function testAFileMkvMergeDoesNotCallMatroskaIsRefused(): void
    {
        $json = TrackRewriteFixtures::withContainer(TrackRewriteFixtures::json('mkv-interleaved.before'), 'type', 'QuickTime/MP4');

        $result = ContainerLayout::fromMkvMergeJson($json);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::InvalidMetadataFailure, $result->getSubtype());
        $this->assertStringContainsString('QuickTime/MP4', $result->getMessage());
    }

    public function testFfprobeListsStreamsWithTheirTagsAndDispositions(): void
    {
        $layout = TrackRewriteFixtures::layout('mp4-mov-text.before');
        $english = $layout->track(1);
        $signs = $layout->track(4);

        $this->assertSame(ContainerFormat::Mp4, $layout->format);
        $this->assertSame(2, $layout->chapterCount);
        $this->assertNotNull($english);
        $this->assertNotNull($signs);
        $this->assertSame('mov_text', $english->codecId);
        $this->assertSame('eng', $english->properties->language);
        $this->assertTrue($english->properties->default);
        $this->assertSame(['language' => 'eng', 'handler_name' => 'English'], $english->tags);
        $this->assertTrue($signs->properties->forced);
        $this->assertFalse($signs->properties->default);
        $this->assertSame('', $english->uid);
    }

    public function testTheChapterTextStreamIsAChapterTrackOnlyWhenTheFileHasChapters(): void
    {
        $json = TrackRewriteFixtures::json('mp4-mov-text.before');

        $withChapters = ContainerLayout::fromFfprobeJson($json);
        $json['chapters'] = [];
        $withoutChapters = ContainerLayout::fromFfprobeJson($json);

        $this->assertTrue($withChapters->isSuccess());
        $this->assertTrue($withoutChapters->isSuccess());
        $this->assertSame(TrackKind::Chapters, $withChapters->getValue()->track(5)?->kind);
        $this->assertSame(TrackKind::Data, $withoutChapters->getValue()->track(5)?->kind);
    }

    /** A timecode is made again by ffmpeg, so a copy maps it no more than the chapters, and the check of the copy asks only that it is there. */
    public function testATimecodeIsATrackFfmpegMakesAgain(): void
    {
        $json = TrackRewriteFixtures::json('mp4-mov-text.before');
        $without = ContainerLayout::fromFfprobeJson($json)->getValue();
        $json['streams'] = [...is_array($json['streams'] ?? null) ? $json['streams'] : [], ['index' => 6, 'codec_type' => 'data', 'codec_tag_string' => 'tmcd', 'tags' => ['timecode' => '01:00:00:00']]];
        $with = ContainerLayout::fromFfprobeJson($json)->getValue();
        $plan = array_map(\App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack::unchanged(...), $with->tracks);
        $verifier = new \App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier();

        $this->assertSame(TrackKind::Timecode, $with->track(6)?->kind);
        $this->assertTrue($verifier->verify($with, $plan, $with)->isSuccess());
        $lost = $verifier->verify($with, $plan, $without);
        $this->assertTrue($lost->isFailure());
        $this->assertStringContainsString('it has no timecode where the source has one', $lost->getMessage());
    }

    public function testAnFfprobeListingWithNoStreamsIsRefused(): void
    {
        $result = ContainerLayout::fromFfprobeJson(['streams' => []]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::InvalidMetadataFailure, $result->getSubtype());
    }

    public function testASubtitleIsFoundByItsPositionAmongTheSubtitles(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $this->assertSame(1, $layout->subtitle(0)?->index);
        $this->assertSame(2, $layout->subtitle(1)?->index);
        $this->assertSame(5, $layout->subtitle(2)?->index);
        $this->assertNull($layout->subtitle(3));
        $this->assertNull($layout->track(6));
    }
}
