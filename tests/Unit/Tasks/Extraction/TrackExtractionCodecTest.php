<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Extraction;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Tasks\Extraction\TrackExtractionSelection;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Extract Audio matches encoder families against MediaInfo names. */
final class TrackExtractionCodecTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string}> */
    public static function codecs(): iterable
    {
        yield 'TrueHD' => ['MLP FBA', null, 'truehd'];
        yield 'MP3' => ['MPEG Audio', 'Layer 3', 'libmp3lame'];
    }

    #[DataProvider('codecs')]
    public function testAnEncoderSelectsItsMediaInfoTrack(string $format, ?string $profile, string $encoder): void
    {
        $track = new TrackSnapshot(null, StreamKind::Audio, 1, 0, 'en', 'eng', '', $format, 2, '', '', [], formatProfile: $profile);
        $snapshot = new TrackFileSnapshot(1, '/library/Movie.mkv', 'mkv', '', [$track]);
        $utils = new LanguageUtils();
        $selector = new TrackExtractionSelection(new LanguageMatcher($utils), $utils, new TrackRoleDetector(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils()));

        self::assertSame([$track], $selector->select($snapshot, false, [], [$encoder], false));
    }
}
