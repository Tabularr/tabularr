<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRewriteFixtures;
use Tests\Support\TrackRewriteFixtures as F;

/**
 * Each `*.after.json` fixture is the real output of the plan its test builds, so a pass here
 * is the verifier accepting a correct rewrite. Each damaged copy is one way a mux can go wrong.
 */
final class RewriteVerifierTest extends TestCase
{
    public function testTheInterleavedMatroskaRewritePasses(): void
    {
        $result = $this->verify('mkv-interleaved', self::interleavedRewrites(), TrackRewriteFixtures::layout('mkv-interleaved.after'));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testAConvertedCodecAndNewFlagsPassOnTheReplacedTrack(): void
    {
        $rewrites = [
            TrackRewrite::atStreamIndex(0, '3495562575494902953')
                ->withContent('/tmp/new.ass')
                ->withProperties(new TrackProperties(forced: true, name: 'English Signs')),
        ];
        $after = F::parse(F::withTrackProperty(F::json('mkv-ass-first.after'), 0, 'codec_id', 'S_TEXT/UTF8'));

        $result = $this->verify('mkv-ass-first', $rewrites, $after);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A Matroska file ffmpeg wrote passes when it keeps every track, attachment, chapter, and tag, whatever counts ffmpeg writes again. */
    public function testAMatroskaFileFfmpegWroteWithEverythingKeptPasses(): void
    {
        $result = $this->verify('mkv-dvb-ffprobe', [TrackRewrite::atSubtitleOrdinal(2)->withContent('/tmp/new.ass')], TrackRewriteFixtures::layout('mkv-dvb-ffprobe.after'));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A Matroska file ffmpeg wrote that lost an attachment, a chapter, or a tag is refused with what it would lose. */
    public function testAMatroskaFileFfmpegWroteThatLostAnythingIsRefusedWithWhatItWouldLose(): void
    {
        // The output of the same run without the font, the second chapter, the file's comment, and the ASS track's own tag.
        $layout = TrackRewriteFixtures::layout('mkv-dvb-ffprobe.lost');

        $result = $this->verify('mkv-dvb-ffprobe', [TrackRewrite::atSubtitleOrdinal(2)->withContent('/tmp/new.ass')], $layout);

        $this->assertTrue($result->isFailure());
        $this->assertSame(
            RewriteVerifier::FFMPEG_WOULD_LOSE . "\nIt would lose the attachment Font.ttf (font/ttf); "
            . 'it would lose the chapter 30.000000 Harbor; the file would lose its tag COMMENT; track 3 would lose its tag CUSTOM.',
            $result->getMessage(),
        );
    }

    public function testTheMp4RewritePassesWithItsChapterTrackWrittenAgain(): void
    {
        $rewrites = [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')];

        $result = $this->verify('mp4-mov-text', $rewrites, TrackRewriteFixtures::layout('mp4-mov-text.after'));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return iterable<string, array{callable(array<mixed>): array<mixed>, string}> */
    public static function damage(): iterable
    {
        yield 'a dropped track' => [
            static fn(array $json): array => F::withOrder($json, 'tracks', [0, 1, 3, 4, 5]),
            'it has 5 tracks where the source has 6',
        ];
        yield 'a moved track' => [
            static fn(array $json): array => F::withOrder($json, 'tracks', [0, 1, 2, 5, 4, 3]),
            'track 3 is subtitles',
        ];
        yield 'a copied track with a new codec' => [
            static fn(array $json): array => F::withTrackProperty($json, 2, 'codec_id', 'S_VOBSUB'),
            'track 2 has codec S_VOBSUB',
        ];
        yield 'a new UID' => [
            static fn(array $json): array => F::withTrackProperty($json, 5, 'uid', '77'),
            'track 5 has UID 77',
        ];
        yield 'lost compression' => [
            static fn(array $json): array => F::withTrackProperty($json, 2, 'content_encoding_algorithms', null),
            'track 2 lost its zlib compression',
        ];
        yield 'an unchanged language that changed' => [
            static fn(array $json): array => F::withTrackProperty($json, 3, 'language', 'ger'),
            'track 3 has language ger',
        ];
        yield 'a planned language that was not written' => [
            static fn(array $json): array => F::withTrackProperty(F::withTrackProperty($json, 1, 'language', 'eng'), 1, 'language_ietf', 'en'),
            'track 1 has language eng where the plan has fr',
        ];
        yield 'a flag that flipped' => [
            static fn(array $json): array => F::withTrackProperty($json, 4, 'default_track', false),
            'track 4 has a different default property',
        ];
        yield 'a lost track name' => [
            static fn(array $json): array => F::withTrackProperty($json, 5, 'track_name', null),
            'track 5 has a different name property',
        ];
        yield 'a lost attachment count' => [static function (array $json): array {
            $json['attachments'] = [['file_name' => 'font.ttf']];
            return $json;
        }, 'it has 1 attachments where the source has 0'];
        yield 'lost chapters' => [static function (array $json): array {
            $json['chapters'] = [['num_entries' => 2]];
            return $json;
        }, 'it has 2 chapters where the source has 0'];
        yield 'a new segment UID' => [
            static fn(array $json): array => F::withContainer($json, 'segment_uid', 'ffff', property: true),
            'its segment UID is ffff',
        ];
    }

    /** @param callable(array<mixed>): array<mixed> $damage */
    #[DataProvider('damage')]
    public function testADamagedRewriteFailsWithWhatIsWrong(callable $damage, string $problem): void
    {
        $after = F::parse($damage(F::json('mkv-interleaved.after')));

        $result = $this->verify('mkv-interleaved', self::interleavedRewrites(), $after);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::UnexpectedValueFailure, $result->getSubtype());
        $this->assertStringContainsString($problem, $result->getMessage());
    }

    public function testAnMp4StreamThatLostItsDispositionFails(): void
    {
        $after = F::parse(F::withStream(F::json('mp4-mov-text.after'), 4, 'disposition', 'forced', 0), ffprobe: true);

        $result = $this->verify('mp4-mov-text', [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')], $after);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('track 4 has a different forced property', $result->getMessage());
    }

    /**
     * FFmpeg's MOV muxer writes `und` as no language, so a MOV whose video track says `und` reads
     * back with none after any subtitle rewrite. In an MP4 or a MOV no language is `und`, so the
     * rewrite passes, either way round.
     */
    public function testAnMp4TrackWhoseUndIsWrittenAsNoLanguagePasses(): void
    {
        $rewrites = [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')];
        $und = F::parse(F::withStream(F::json('mp4-mov-text.before'), 0, 'tags', 'language', 'und'), ffprobe: true);
        $none = F::parse(F::withStream(F::json('mp4-mov-text.after'), 0, 'tags', 'language', null), ffprobe: true);

        $written = $this->verifyLayouts($und, $rewrites, $none);
        $read = $this->verifyLayouts(
            F::parse(F::withStream(F::json('mp4-mov-text.before'), 0, 'tags', 'language', null), ffprobe: true),
            $rewrites,
            F::parse(F::withStream(F::json('mp4-mov-text.after'), 0, 'tags', 'language', 'und'), ffprobe: true),
        );

        $this->assertTrue($written->isSuccess(), $written->getMessage());
        $this->assertTrue($read->isSuccess(), $read->getMessage());
    }

    /** A language that changed to another one in an MP4 still fails, whether or not the other is `und`. */
    public function testAnMp4TrackWhoseLanguageChangedStillFails(): void
    {
        $rewrites = [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')];
        $before = F::parse(F::withStream(F::json('mp4-mov-text.before'), 0, 'tags', 'language', 'und'), ffprobe: true);

        $result = $this->verifyLayouts($before, $rewrites, F::parse(F::json('mp4-mov-text.after'), ffprobe: true));

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('track 0 has language eng where the plan has und', $result->getMessage());
    }

    /**
     * A track the plan gives another language is written with it, so one planned as English and
     * written with no language fails, and so does one planned as `und` and written as English.
     */
    public function testAnMp4TrackWrittenWithoutItsPlannedLanguageFails(): void
    {
        $before = F::json('mp4-mov-text.before');
        $after = F::json('mp4-mov-text.after');
        $english = [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')->withProperties(new TrackProperties(language: 'eng'))];
        $und = [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')->withProperties(new TrackProperties(language: 'und'))];

        $lost = $this->verifyLayouts(F::parse(F::withStream($before, 1, 'tags', 'language', 'ger'), ffprobe: true), $english, F::parse(F::withStream($after, 1, 'tags', 'language', null), ffprobe: true));
        $gained = $this->verifyLayouts(F::parse(F::withStream($before, 1, 'tags', 'language', 'ger'), ffprobe: true), $und, F::parse(F::withStream($after, 1, 'tags', 'language', 'eng'), ffprobe: true));

        $this->assertTrue($lost->isFailure());
        $this->assertStringContainsString('track 1 has language', $lost->getMessage());
        $this->assertTrue($gained->isFailure());
        $this->assertStringContainsString('track 1 has language eng where the plan has und', $gained->getMessage());
        // FFmpeg writes `und` as no language, so a track planned as `und` and read back with none is as planned.
        $blank = $this->verifyLayouts(F::parse(F::withStream($before, 1, 'tags', 'language', 'ger'), ffprobe: true), $und, F::parse(F::withStream($after, 1, 'tags', 'language', null), ffprobe: true));
        $this->assertStringNotContainsString('track 1 has language', $blank->getMessage());
    }

    /** In Matroska a track with no language is English, so a lost `und` still fails there. */
    public function testAMatroskaTrackThatLostItsUndStillFails(): void
    {
        $before = F::parse(F::withTrackProperty(F::withTrackProperty(F::json('mkv-interleaved.before'), 3, 'language', 'und'), 3, 'language_ietf', 'und'));
        $after = F::parse(F::withTrackProperty(F::withTrackProperty(F::json('mkv-interleaved.after'), 3, 'language', null), 3, 'language_ietf', null));

        $result = $this->verifyLayouts($before, self::interleavedRewrites(), $after);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('track 3 has language', $result->getMessage());
    }

    /**
     * @param list<TrackRewrite> $rewrites
     * @return Result<null>
     */
    private function verifyLayouts(ContainerLayout $before, array $rewrites, ContainerLayout $after): Result
    {
        $plan = PlannedTrack::forLayout($before, $rewrites);
        $this->assertTrue($plan->isSuccess(), $plan->getMessage());

        return new RewriteVerifier()->verify($before, $plan->getValue(), $after);
    }

    /** @return list<TrackRewrite> */
    private static function interleavedRewrites(): array
    {
        return [
            TrackRewrite::atStreamIndex(5, '2805634150003268186')->withContent('/tmp/new.srt'),
            TrackRewrite::atStreamIndex(1)->withProperties(new TrackProperties(language: 'fr', default: true)),
        ];
    }

    /**
     * @param list<TrackRewrite> $rewrites
     * @return Result<null>
     */
    private function verify(string $fixture, array $rewrites, ContainerLayout $after): Result
    {
        $before = TrackRewriteFixtures::layout($fixture . '.before');
        $plan = PlannedTrack::forLayout($before, $rewrites);
        $this->assertTrue($plan->isSuccess(), $plan->getMessage());

        return new RewriteVerifier()->verify($before, $plan->getValue(), $after);
    }
}
