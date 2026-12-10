<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackChooser;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackReason;
use PHPUnit\Framework\TestCase;

/**
 * The audio track a speech profile reads is chosen by language, never by how well it lines up,
 * because a dub lines a subtitle up clearly and still wrongly. The tracks are the ffprobe streams
 * of the files the design and the corpus measured, with the languages and flags they carry.
 */
final class SpeechTrackChooserTest extends TestCase
{
    /**
     * Is This a Zombie?: an English dub first and flagged as the default, the Japanese original
     * second. The dub put the English subtitle 360 ms off at a higher ratio than the original.
     */
    public function testTheJapaneseOriginalIsReadOverTheEnglishDubThatComesFirst(): void
    {
        $tracks = self::tracks([
            self::stream('aac', 2, 'stereo', 'eng', 'English', default: true),
            self::stream('aac', 2, 'stereo', 'jpn', 'Japanese'),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'JA', 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertSame(SpeechTrackReason::OriginalLanguage, $choice->reason);
        self::assertTrue($choice->hasOriginalTrack);
        self::assertFalse($choice->isDubOnly());
    }

    /** The Walking Dead: the English track, and an English commentary the container marks only by its name. */
    public function testACommentaryNamedSoIsNeverRead(): void
    {
        $tracks = self::tracks([
            self::stream('eac3', 2, 'stereo', 'eng', 'Commentary with Robert Kirkman'),
            self::stream('eac3', 6, '5.1(side)', 'eng', ''),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'EN', 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertTrue($tracks[0]->isNarration());
    }

    public function testACommentaryOrADescriptionFlaggedSoIsNeverRead(): void
    {
        $tracks = self::tracks([
            self::stream('ac3', 2, 'stereo', 'eng', '', default: true, disposition: ['comment' => 1]),
            self::stream('ac3', 2, 'stereo', 'eng', '', disposition: ['visual_impaired' => 1]),
            self::stream('ac3', 2, 'stereo', 'eng', 'English AD'),
            self::stream('ac3', 2, 'stereo', 'eng', 'Stereo'),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'EN', null);

        self::assertSame(3, $choice->track?->index);
    }

    /**
     * The Office in the corpus: a Spanish track first and flagged as the default, the English
     * original second, with the English subtitles fitting the second track.
     */
    public function testAnEnglishOriginalBehindASpanishDefaultIsRead(): void
    {
        $tracks = self::tracks([
            self::stream('eac3', 2, 'stereo', 'spa', 'Español', default: true),
            self::stream('eac3', 6, '5.1', 'eng', 'English'),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'EN', 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertSame(SpeechTrackReason::OriginalLanguage, $choice->reason);
    }

    /** With the original language not known, the subtitle's language still finds the English track. */
    public function testWithNoOriginalLanguageTheSubtitlesLanguageChooses(): void
    {
        $tracks = self::tracks([
            self::stream('eac3', 2, 'stereo', 'spa', '', default: true),
            self::stream('eac3', 2, 'stereo', 'eng', ''),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, null, 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertSame(SpeechTrackReason::SubtitleLanguage, $choice->reason);
        self::assertNull($choice->hasOriginalTrack);
    }

    public function testATrackTheContainerFlagsAsTheOriginalComesBeforeTheSubtitlesLanguage(): void
    {
        $tracks = self::tracks([
            self::stream('aac', 2, 'stereo', 'eng', '', default: true),
            self::stream('aac', 2, 'stereo', 'kor', '', disposition: ['original' => 1]),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, null, 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertSame(SpeechTrackReason::FlaggedOriginal, $choice->reason);
    }

    /** A Japanese film whose file holds only the English dub has no track the sync can trust. */
    public function testAFileWithOnlyDubsChoosesNoTrackAndSaysSo(): void
    {
        $tracks = self::tracks([
            self::stream('aac', 2, 'stereo', 'eng', 'English', default: true),
            self::stream('aac', 2, 'stereo', 'spa', 'Spanish'),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'JA', 'EN');

        self::assertNull($choice->track);
        self::assertSame(SpeechTrackReason::OnlyDubs, $choice->reason);
        self::assertTrue($choice->isDubOnly());
    }

    /** The button to try that track: a person who asks for the dub gets it, and the choice still says it is a dub. */
    public function testAPersonMayAskForADubAndTheChoiceStillSaysTheFileHasOnlyDubs(): void
    {
        $tracks = self::tracks([self::stream('aac', 2, 'stereo', 'eng', 'English', default: true)]);

        $choice = SpeechTrackChooser::choose($tracks, 'JA', 'EN', 0);

        self::assertSame(0, $choice->track?->index);
        self::assertSame(SpeechTrackReason::Asked, $choice->reason);
        self::assertTrue($choice->isDubOnly());
    }

    /** A track that names no language may be the original, so the file is not called dubbed for it. */
    public function testATrackWithNoLanguageIsReadWhenNoTrackNamesTheOriginal(): void
    {
        $tracks = self::tracks([
            self::stream('aac', 2, 'stereo', 'eng', 'English dub'),
            self::stream('aac', 2, 'stereo', 'und', '', default: true),
        ]);

        $choice = SpeechTrackChooser::choose($tracks, 'JA', 'EN');

        self::assertSame(1, $choice->track?->index);
        self::assertNull($choice->hasOriginalTrack);
    }

    /** Of two tracks in the original language, the surround one is read for its center channel. */
    public function testOfTwoTracksInTheOriginalLanguageTheOneWithACenterChannelIsRead(): void
    {
        $tracks = self::tracks([
            self::stream('aac', 2, 'stereo', 'eng', '', default: true),
            self::stream('truehd', 8, '7.1', 'eng', 'TrueHD Atmos'),
        ]);

        self::assertSame(1, SpeechTrackChooser::choose($tracks, 'EN', 'EN')->track?->index);
    }

    public function testWithNothingToTellTracksApartTheDefaultAndThenTheFirstIsRead(): void
    {
        $default = self::tracks([self::stream('aac', 2, 'stereo', '', ''), self::stream('aac', 2, 'stereo', '', '', default: true)]);
        $plain = self::tracks([self::stream('aac', 2, 'stereo', '', ''), self::stream('aac', 2, 'stereo', '', '')]);

        self::assertSame(1, SpeechTrackChooser::choose($default, null, null)->track?->index);
        self::assertSame(SpeechTrackReason::DefaultTrack, SpeechTrackChooser::choose($default, null, null)->reason);
        self::assertSame(0, SpeechTrackChooser::choose($plain, null, null)->track?->index);
        self::assertSame(SpeechTrackReason::FirstTrack, SpeechTrackChooser::choose($plain, null, null)->reason);
    }

    public function testAFileWithNoSpokenTrackChoosesNone(): void
    {
        self::assertSame(SpeechTrackReason::NoAudio, SpeechTrackChooser::choose([], 'EN', 'EN')->reason);
        $commentaries = self::tracks([self::stream('ac3', 2, 'stereo', 'eng', 'Director\'s Commentary')]);
        self::assertSame(SpeechTrackReason::OnlyNarration, SpeechTrackChooser::choose($commentaries, 'EN', 'EN')->reason);
        self::assertNull(SpeechTrackChooser::choose($commentaries, 'EN', 'EN')->track);
    }

    /** ffprobe's streams carry the language as ISO 639-2 and the roles as dispositions. */
    public function testAStreamIsReadFromFfprobe(): void
    {
        $track = SpeechAudioTrack::fromFfprobeStream([
            'codec_name' => 'TrueHD',
            'channels' => 8,
            'channel_layout' => '7.1',
            'tags' => ['language' => 'jpn', 'handler_name' => 'SoundHandler'],
            'disposition' => ['default' => 1, 'original' => 1, 'comment' => 0, 'visual_impaired' => 0],
        ], 3, new LanguageUtils());

        self::assertSame(3, $track->index);
        self::assertSame('truehd', $track->codec);
        self::assertSame('JA', $track->language);
        self::assertSame('', $track->title, 'A generic MP4 handler name says nothing about the track.');
        self::assertTrue($track->isDefault);
        self::assertTrue($track->isOriginal);
        self::assertFalse($track->isNarration());
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @return list<SpeechAudioTrack>
     */
    private static function tracks(array $streams): array
    {
        $languages = new LanguageUtils();
        $tracks = [];
        foreach ($streams as $index => $stream) {
            $tracks[] = SpeechAudioTrack::fromFfprobeStream($stream, $index, $languages);
        }

        return $tracks;
    }

    /**
     * @param array<string, int> $disposition
     * @return array<string, mixed>
     */
    private static function stream(string $codec, int $channels, string $layout, string $language, string $title, bool $default = false, array $disposition = []): array
    {
        return [
            'codec_name' => $codec,
            'channels' => $channels,
            'channel_layout' => $layout,
            'tags' => array_filter(['language' => $language, 'title' => $title], static fn(string $value): bool => $value !== ''),
            'disposition' => ['default' => $default ? 1 : 0] + $disposition,
        ];
    }
}
