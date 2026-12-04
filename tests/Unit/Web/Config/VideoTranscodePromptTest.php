<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\VideoTranscodePrompt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoTranscodePromptTest extends TestCase
{
    public function testItReadsTheThreeStoredValues(): void
    {
        self::assertSame(VideoTranscodePrompt::Ask, VideoTranscodePrompt::fromSetting('ask'));
        self::assertSame(VideoTranscodePrompt::Always, VideoTranscodePrompt::fromSetting('always'));
        self::assertSame(VideoTranscodePrompt::Never, VideoTranscodePrompt::fromSetting('never'));
    }

    public function testItToleratesCasingAndPadding(): void
    {
        self::assertSame(VideoTranscodePrompt::Never, VideoTranscodePrompt::fromSetting('  NEVER '));
    }

    /**
     * Drift lands on "ask", never on "always".
     *
     * The value can arrive from a hand-edited `app_settings` row, a settings bundle
     * written by a later version, or a key that was never seeded at all. Every one of
     * those has to end at the option that spends no server CPU without permission.
     * falling back to {@see VideoTranscodePrompt::Always} would mean an unreadable row
     * silently authorises a live H.264 encode per viewer, which is precisely the thing
     * the setting was added to stop happening unasked.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableValues(): iterable
    {
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'a boolean-ish yes' => ['yes'];
        yield 'a stale spelling' => ['auto'];
        yield 'an int' => [1];
        yield 'whitespace' => ['   '];
    }

    #[DataProvider('unreadableValues')]
    public function testAnythingUnreadableAsksRatherThanConverts(mixed $raw): void
    {
        self::assertSame(VideoTranscodePrompt::Ask, VideoTranscodePrompt::fromSetting($raw));
    }
}
