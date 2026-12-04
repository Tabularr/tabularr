<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackSourceMatcherTest extends TestCase
{
    /** @return iterable<string, array{list<TrackSourceRef>, list<TrackSourceRef>, string|null}> */
    public static function comparisons(): iterable
    {
        $video = self::ref(0, 'v', StreamKind::Video, '', '');
        $audio = self::ref(1, 'a', StreamKind::Audio, 'en', 'Stereo');
        $text = self::ref(2, 't', StreamKind::Text, 'en', 'English');
        yield 'the same file' => [[$video, $audio, $text], [$text, $audio, $video], null];
        yield 'a title and a language edited since' => [[$video, $audio], [$video, self::ref(1, 'a', StreamKind::Audio, 'ja', 'Japanese')], null];
        yield 'a track gained' => [[$video, $audio], [$video, $audio, $text], TrackSourceMatcher::OTHER_COUNT];
        yield 'a track lost' => [[$video, $audio, $text], [$video, $audio], TrackSourceMatcher::OTHER_COUNT];
        yield 'another track in its place' => [[$video, $audio], [$video, self::ref(1, 'b', StreamKind::Audio, 'en', 'Stereo')], sprintf(TrackSourceMatcher::OTHER_TRACK, 1)];
        yield 'a track of another type' => [[$video, $audio], [$video, self::ref(1, 'a', StreamKind::Text, 'en', 'Stereo')], sprintf(TrackSourceMatcher::OTHER_TRACK, 1)];
        yield 'a track at another place' => [[$video, $audio], [$video, self::ref(5, 'a', StreamKind::Audio, 'en', 'Stereo')], sprintf(TrackSourceMatcher::OTHER_TRACK, 1)];

        $english = self::ref(1, '', StreamKind::Audio, 'en', 'English');
        $japanese = self::ref(2, '', StreamKind::Audio, 'ja', 'Japanese');
        yield 'an MP4 is unchanged, in either spelling of a language' => [[$english, $japanese], [self::ref(1, '', StreamKind::Audio, 'eng', 'English '), self::ref(2, '', StreamKind::Audio, 'jpn', 'Japanese')], null];
        yield 'an MP4 was replaced by one in another order' => [[$english, $japanese], [self::ref(1, '', StreamKind::Audio, 'ja', 'Japanese'), self::ref(2, '', StreamKind::Audio, 'en', 'English')], sprintf(TrackSourceMatcher::OTHER_TRACK, 1)];
        yield 'an MP4 with no language' => [[self::ref(1, '', StreamKind::Audio, 'und', '')], [self::ref(1, '', StreamKind::Audio, '', '')], null];
        yield 'a plan that lists no tracks' => [[], [$video, $audio], TrackSourceMatcher::OTHER_COUNT];

        $surround = new TrackSourceRef(1, '', StreamKind::Audio, 'en', '', 'E-AC-3', 6);
        $stereo = new TrackSourceRef(2, '', StreamKind::Audio, 'en', '', 'AAC', 2);
        yield 'an MP4 replaced by one with its untitled English tracks swapped' => [
            [$surround, $stereo],
            [new TrackSourceRef(1, '', StreamKind::Audio, 'en', '', 'AAC', 2), new TrackSourceRef(2, '', StreamKind::Audio, 'en', '', 'E-AC-3', 6)],
            sprintf(TrackSourceMatcher::OTHER_TRACK, 1),
        ];
        yield 'an MP4 whose stereo track became a mono one' => [
            [$stereo],
            [new TrackSourceRef(2, '', StreamKind::Audio, 'en', '', 'AAC', 1)],
            sprintf(TrackSourceMatcher::OTHER_TRACK, 2),
        ];
        yield 'a codec one side does not know' => [[$surround, $stereo], [self::ref(1, '', StreamKind::Audio, 'en', ''), self::ref(2, '', StreamKind::Audio, 'en', '')], null];
    }

    /**
     * @param list<TrackSourceRef> $planned
     * @param list<TrackSourceRef> $current
     */
    #[DataProvider('comparisons')]
    public function testAFileIsComparedWithThePlansTracks(array $planned, array $current, ?string $expected): void
    {
        self::assertSame($expected, (new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())))->mismatch($planned, $current));
    }

    /** A run that is repeated finds its own edits in an MP4, and leaves the file as it is. */
    public function testAnMp4ThePlanEditedIsStillItsFile(): void
    {
        $matcher = new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils()));
        $planned = [self::ref(1, '', StreamKind::Audio, 'en', 'Stereo')];
        $edits = [new TrackSpec(1, null, StreamKind::Audio, 'ja', new TrackTitleEdit('set', 'Japanese'), [])];

        self::assertNull($matcher->mismatch($planned, [self::ref(1, '', StreamKind::Audio, 'jpn', 'Japanese')], $edits));
        self::assertSame(sprintf(TrackSourceMatcher::OTHER_TRACK, 1), $matcher->mismatch($planned, [self::ref(1, '', StreamKind::Audio, 'fr', 'French')], $edits));
        self::assertSame(
            sprintf(TrackSourceMatcher::OTHER_TRACK, 1),
            $matcher->mismatch([self::ref(1, 'a', StreamKind::Audio, 'en', 'Stereo')], [self::ref(1, 'b', StreamKind::Audio, 'ja', 'Japanese')], $edits),
            'A UID that differs is another track.',
        );
    }

    private static function ref(int $order, string $uid, StreamKind $kind, string $language, string $title): TrackSourceRef
    {
        return new TrackSourceRef($order, $uid, $kind, $language, $title);
    }
}
