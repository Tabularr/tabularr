<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsVideoMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HlsVideoModeTest extends TestCase
{
    /**
     * Unrecognized input falls back to stream copy, the option that spends nothing.
     *
     * The enum decides whether the server runs a live H.264 encode. A typo, a truncated
     * parameter, or a forged request must not commit the machine to that.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unrecognizedRequestValues(): iterable
    {
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'nonsense' => ['h265'];
        yield 'a height on its own' => ['720'];
        yield 'the resolution vocabulary, not the mode one' => ['720p'];
        yield 'an int' => [7];
    }

    #[DataProvider('unrecognizedRequestValues')]
    public function testAnUnrecognizedVcodecFallsBackToStreamCopy(mixed $raw): void
    {
        self::assertSame(HlsVideoMode::Copy, HlsVideoMode::fromRequestValue($raw));
    }

    public function testItParsesEveryModeItEmits(): void
    {
        foreach (HlsVideoMode::cases() as $mode) {
            self::assertSame($mode, HlsVideoMode::fromRequestValue($mode->value));
        }
    }

    public function testParsingIsCaseAndWhitespaceInsensitive(): void
    {
        self::assertSame(HlsVideoMode::H264At720, HlsVideoMode::fromRequestValue('  H264_720 '));
    }

    /** @return iterable<string, array{string, HlsVideoMode}> */
    public static function resolutionPreferences(): iterable
    {
        yield 'source' => ['source', HlsVideoMode::H264];
        yield '1080p' => ['1080p', HlsVideoMode::H264At1080];
        yield '720p' => ['720p', HlsVideoMode::H264At720];
        yield '480p' => ['480p', HlsVideoMode::H264At480];
    }

    #[DataProvider('resolutionPreferences')]
    public function testItResolvesTheStoredResolutionPreference(string $preference, HlsVideoMode $expected): void
    {
        self::assertSame($expected, HlsVideoMode::h264For($preference));
    }

    /**
     * An unreadable preference means do not shrink it, never a guessed size.
     *
     * A guess would degrade every conversion on the install with nothing on screen to
     * say why.
     */
    public function testAnUnknownResolutionLeavesTheSizeAlone(): void
    {
        self::assertSame(HlsVideoMode::H264, HlsVideoMode::h264For('potato'));
        self::assertSame(HlsVideoMode::H264, HlsVideoMode::h264For(null));
        self::assertSame(HlsVideoMode::H264, HlsVideoMode::h264For(''));
    }

    public function testOnlyStreamCopyPassesTheVideoThrough(): void
    {
        self::assertFalse(HlsVideoMode::Copy->reencodes());

        foreach (HlsVideoMode::cases() as $mode) {
            if ($mode !== HlsVideoMode::Copy) {
                self::assertTrue($mode->reencodes(), $mode->value . ' re-encodes');
            }
        }
    }

    public function testMaxHeightIsOnlySetOnTheCappedModes(): void
    {
        self::assertNull(HlsVideoMode::Copy->maxHeight());
        self::assertNull(HlsVideoMode::H264->maxHeight());
        self::assertSame(1080, HlsVideoMode::H264At1080->maxHeight());
        self::assertSame(720, HlsVideoMode::H264At720->maxHeight());
        self::assertSame(480, HlsVideoMode::H264At480->maxHeight());
    }

    /**
     * Copy contributes nothing to a URL.
     *
     * Session directories, session keys and playlist segment URIs are built from this
     * value. A non-empty Copy value would change the path of every stream-copied
     * session for no reason.
     */
    public function testStreamCopyContributesNothingToAUrl(): void
    {
        self::assertSame('', HlsVideoMode::Copy->urlValue());
        self::assertSame('h264', HlsVideoMode::H264->urlValue());
        self::assertSame('h264_480', HlsVideoMode::H264At480->urlValue());
    }

    public function testResolutionPreferenceTrimsWhitespaceAndCase(): void
    {
        self::assertSame(HlsVideoMode::H264At720, HlsVideoMode::h264For(" \t720P\n"));
    }
}
