<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use PHPUnit\Framework\TestCase;

/**
 * How long a track plays comes from the stream's own duration, which an MP4 gives, or from the
 * DURATION tag MKVToolNix writes into a Matroska file, and is unknown when neither says.
 */
final class SpeechAudioTrackTest extends TestCase
{
    public function testAnMp4StreamGivesItsOwnDuration(): void
    {
        self::assertSame(2_580.5, $this->track(['duration' => '2580.500000'])->durationSeconds);
    }

    public function testAMatroskaStreamGivesItsDurationTagWhateverItsLanguageSuffix(): void
    {
        self::assertSame(19_830.25, $this->track(['tags' => ['language' => 'eng', 'DURATION-eng' => '05:30:30.250000000']])->durationSeconds);
    }

    public function testAStreamThatSaysNothingHasNoDuration(): void
    {
        self::assertNull($this->track(['tags' => ['language' => 'eng']])->durationSeconds);
        self::assertNull($this->track(['duration' => 'N/A', 'tags' => ['DURATION' => 'not a time']])->durationSeconds);
    }

    /** @param array<string, mixed> $stream */
    private function track(array $stream): SpeechAudioTrack
    {
        return SpeechAudioTrack::fromFfprobeStream(['codec_name' => 'eac3', 'channels' => 6, 'channel_layout' => '5.1(side)', ...$stream], 0, new LanguageUtils());
    }
}
