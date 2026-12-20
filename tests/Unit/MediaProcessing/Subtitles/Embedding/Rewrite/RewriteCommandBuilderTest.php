<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\MatroskaCover;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;
use Tests\Support\TrackRewriteFixtures;

/**
 * The argv lists here are the ones the Debian 13 lab run executed with mkvmerge v92.0 and
 * ffmpeg 7.1.5, whose outputs are the `*.after.json` fixtures.
 */
final class RewriteCommandBuilderTest extends TestCase
{
    private RewriteCommandBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new RewriteCommandBuilder(ToolPaths::offPath());
    }

    public function testATrackFileCarriesEveryPropertyOfTheSourceTrack(): void
    {
        $plan = $this->plan('mkv-interleaved.before', TrackRewrite::atStreamIndex(5)->withContent('/tmp/new.srt'));

        $argv = $this->builder->matroskaTrackFile($plan[5], '/tmp/new.srt.track.mkv')->argv();

        $this->assertSame([
            'mkvmerge', '-o', '/tmp/new.srt.track.mkv',
            '--sub-charset', '0:UTF-8',
            '--language', '0:en',
            '--track-name', '0:English',
            '--default-track-flag', '0:1',
            '--track-enabled-flag', '0:1',
            '--forced-display-flag', '0:0',
            '--hearing-impaired-flag', '0:0',
            '--visual-impaired-flag', '0:0',
            '--text-descriptions-flag', '0:0',
            '--original-flag', '0:0',
            '--commentary-flag', '0:0',
            '/tmp/new.srt',
        ], $argv);
    }

    /** A track that never had a flag gets none, because a player takes an Original flag written as off to mean a dubbed track. */
    public function testATrackFileNamesNoFlagTheSourceTrackLeftOut(): void
    {
        $source = TrackRewriteFixtures::parse(['container' => ['type' => 'Matroska', 'recognized' => true, 'supported' => true, 'properties' => ['container_type' => 17]], 'attachments' => [], 'chapters' => [], 'global_tags' => [], 'track_tags' => [], 'tracks' => [
            ['id' => 0, 'type' => 'subtitles', 'codec' => 'SubRip/SRT', 'properties' => ['codec_id' => 'S_TEXT/UTF8', 'uid' => '7', 'language' => 'eng', 'default_track' => false, 'enabled_track' => true, 'forced_track' => false, 'flag_hearing_impaired' => true]],
        ]]);
        $plan = PlannedTrack::forLayout($source, [TrackRewrite::atStreamIndex(0, '7')->withContent('/tmp/new.srt')])->getValue();

        $argv = $this->builder->matroskaTrackFile($plan[0], '/tmp/t.mkv')->argv();

        $this->assertSame(['--default-track-flag', '0:0', '--track-enabled-flag', '0:1', '--forced-display-flag', '0:0', '--hearing-impaired-flag', '0:1', '/tmp/new.srt'], array_slice($argv, -9));
    }

    public function testATrackFileWithNoNameOrLanguageSaysUndAndOmitsTheName(): void
    {
        $plan = $this->plan(
            'mkv-interleaved.before',
            TrackRewrite::atStreamIndex(5)->withContent('/tmp/new.vtt')->withProperties(new TrackProperties(language: '', name: '')),
        );

        $argv = $this->builder->matroskaTrackFile($plan[5], '/tmp/t.mkv')->argv();

        $this->assertSame(['mkvmerge', '-o', '/tmp/t.mkv', '--language', '0:und', '--default-track-flag'], array_slice($argv, 0, 6));
        $this->assertNotContains('--track-name', $argv);
        $this->assertNotContains('--sub-charset', $argv);
    }

    public function testTheUidIsSetOnTheOnlyTrackOfTheTrackFile(): void
    {
        $this->assertSame(
            ['mkvpropedit', '/tmp/t.mkv', '--edit', 'track:1', '--set', 'track-uid=2805634150003268186'],
            $this->builder->matroskaTrackUid('/tmp/t.mkv', '2805634150003268186')->argv(),
        );
    }

    public function testTheRemuxPutsTheReplacedTrackBackInItsPositionAndSetsOnlyChangedProperties(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $plan = $this->plan(
            'mkv-interleaved.before',
            TrackRewrite::atStreamIndex(5, '2805634150003268186')->withContent('/tmp/new.srt'),
            TrackRewrite::atStreamIndex(1)->withProperties(new TrackProperties(language: 'fr', default: true)),
        );

        $argv = $this->builder->matroskaRemux('/media/in.mkv', $layout, $plan, [5 => '/tmp/new.srt.track.mkv'], '/media/.tmp/out.mkv')->argv();

        $this->assertSame([
            'mkvmerge', '-o', '/media/.tmp/out.mkv',
            '--segment-uid', '241219e0be9e10efc3ef8f8f19a984ce',
            '--language', '1:fr',
            '--default-track-flag', '1:1',
            '--compression', '1:zlib',
            '--compression', '2:zlib',
            '--subtitle-tracks', '!5',
            '/media/in.mkv',
            '--compression', '0:none',
            '/tmp/new.srt.track.mkv',
            '--track-order', '0:0,0:1,0:2,0:3,0:4,1:0',
        ], $argv);
    }

    public function testTwoReplacedTracksEachTakeTheirOwnFileInTheirOwnPosition(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $plan = $this->plan(
            'mkv-interleaved.before',
            TrackRewrite::atStreamIndex(5)->withContent('/tmp/five.srt'),
            TrackRewrite::atStreamIndex(1)->withContent('/tmp/one.sup'),
        );

        $argv = $this->builder->matroskaRemux('/media/in.mkv', $layout, $plan, [1 => '/tmp/one.mkv', 5 => '/tmp/five.mkv'], '/out.mkv')->argv();

        $this->assertSame(
            ['--subtitle-tracks', '!1,5', '/media/in.mkv', '--compression', '0:zlib', '/tmp/one.mkv', '--compression', '0:none', '/tmp/five.mkv', '--track-order', '0:0,1:0,0:2,0:3,0:4,2:0'],
            array_slice($argv, 7),
        );
    }

    public function testAClearedNameIsWrittenAsAnEmptyName(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $plan = $this->plan('mkv-interleaved.before', TrackRewrite::atStreamIndex(5)->withProperties(new TrackProperties(name: '')));

        $argv = $this->builder->matroskaRemux('/media/in.mkv', $layout, $plan, [], '/out.mkv')->argv();

        $this->assertContains('5:', $argv);
        $this->assertNotContains('--subtitle-tracks', $argv);
        $this->assertSame(['--track-order', '0:0,0:1,0:2,0:3,0:4,0:5'], array_slice($argv, -2));
    }

    public function testAFileWithNoSegmentUidGetsNoSegmentUidOption(): void
    {
        $layout = TrackRewriteFixtures::parse(
            TrackRewriteFixtures::withContainer(TrackRewriteFixtures::json('mkv-interleaved.before'), 'segment_uid', null, property: true),
        );
        $plan = PlannedTrack::forLayout($layout, [TrackRewrite::atStreamIndex(5)->withContent('/tmp/new.srt')]);
        $this->assertTrue($plan->isSuccess());

        $argv = $this->builder->matroskaRemux('/media/in.mkv', $layout, $plan->getValue(), [5 => '/tmp/t.mkv'], '/out.mkv')->argv();

        $this->assertNotContains('--segment-uid', $argv);
    }

    public function testTheMp4RemuxMapsEveryStreamInOrderAndLetsFfmpegWriteTheChapterTrack(): void
    {
        $plan = $this->plan('mp4-mov-text.before', TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt'));

        $argv = $this->builder->mp4Remux('/media/in.mp4', $plan, '/media/.tmp/out.mp4', 'mp4')->argv();

        $this->assertSame([
            'ffmpeg', '-y', '-i', '/media/in.mp4', '-i', '/tmp/new.srt',
            '-map', '0:0', '-map', '1:0', '-map', '0:2', '-map', '0:3', '-map', '0:4',
            '-map_metadata', '0', '-map_chapters', '0', '-c', 'copy',
            '-c:1', 'mov_text', '-time_base:1', '1/1000',
            '-metadata:s:1', 'language=eng',
            '-metadata:s:1', 'handler_name=English',
            '-disposition:1', 'default',
            '-f', 'mp4', '/media/.tmp/out.mp4',
        ], $argv);
    }

    /**
     * A Matroska file mkvmerge cannot read whole is written with ffmpeg, with the times the file
     * holds, the replaced track copied as it is, each attachment mapped after the tracks, and the
     * cover attached again from its file under its name and MIME type.
     */
    public function testAMatroskaFileMkvMergeCannotReadWholeIsWrittenWithFfmpegWithItsAttachments(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-dvb-ffprobe.before');
        $plan = PlannedTrack::forLayout($layout, [TrackRewrite::atSubtitleOrdinal(2)->withContent('/tmp/new.ass')]);
        $this->assertTrue($plan->isSuccess(), $plan->getMessage());

        $argv = $this->builder->ffmpegMatroskaRemux('/media/in.mkv', $layout, $plan->getValue(), '/media/.tmp/out.mkv', [new MatroskaCover('/media/.tmp/out.mkv.cover0.jpg', 'cover.jpg', 'image/jpeg')])->argv();

        $this->assertSame([
            'ffmpeg', '-y', '-copyts', '-i', '/media/in.mkv', '-i', '/tmp/new.ass',
            '-map', '0:0', '-map', '0:1', '-map', '0:2', '-map', '1:0', '-map', '0:4', '-map', '0:5',
            '-map_metadata', '0', '-map_chapters', '0', '-c', 'copy',
            '-metadata:s:1', 'title=Deutsch',
            '-metadata:s:1', 'handler_name=',
            '-metadata:s:3', 'CUSTOM=kept',
            '-metadata:s:3', 'language=eng',
            '-disposition:3', '0',
            '-attach', '/media/.tmp/out.mkv.cover0.jpg', '-metadata:s:t:1', 'mimetype=image/jpeg', '-metadata:s:t:1', 'filename=cover.jpg',
            '-f', 'matroska', '/media/.tmp/out.mkv',
        ], $argv);
    }

    public function testAStreamNameIsWrittenBackAsTitleSoTheMuxerKeepsIt(): void
    {
        $layout = TrackRewriteFixtures::parse(
            TrackRewriteFixtures::withStream(TrackRewriteFixtures::json('mp4-mov-text.before'), 4, 'tags', 'name', 'Signs'),
            ffprobe: true,
        );
        $plan = PlannedTrack::forLayout($layout, [TrackRewrite::atSubtitleOrdinal(0)->withContent('/tmp/new.srt')]);
        $this->assertTrue($plan->isSuccess());

        $argv = $this->builder->mp4Remux('/media/in.mp4', $plan->getValue(), '/out.mp4', 'mp4')->argv();

        $this->assertSame(['-metadata:s:4', 'title=Signs', '-metadata:s:4', 'handler_name=', '-f', 'mp4', '/out.mp4'], array_slice($argv, -7));
    }

    public function testAnMp4PropertyChangeSetsTheLanguageNameAndDispositionOfThatStream(): void
    {
        $plan = $this->plan(
            'mp4-mov-text.before',
            TrackRewrite::atSubtitleOrdinal(1)->withProperties(new TrackProperties(language: 'fre', name: 'Forced', hearingImpaired: true)),
        );

        $argv = $this->builder->mp4Remux('/media/in.mp4', $plan, '/out.mp4', 'mov')->argv();

        $this->assertSame([
            '-metadata:s:4', 'title=Forced',
            '-metadata:s:4', 'handler_name=',
            '-metadata:s:4', 'language=fre',
            '-disposition:4', 'forced+hearing_impaired',
            '-f', 'mov', '/out.mp4',
        ], array_slice($argv, -11));
        $this->assertNotContains('mov_text', $argv);
    }

    /** @return list<PlannedTrack> */
    private function plan(string $fixture, TrackRewrite ...$rewrites): array
    {
        $result = PlannedTrack::forLayout(TrackRewriteFixtures::layout($fixture), array_values($rewrites));
        $this->assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
