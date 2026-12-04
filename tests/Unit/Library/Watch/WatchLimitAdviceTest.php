<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\WatchLimitAdvice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The suggested limit leaves headroom and always passes the current one, and the commands set and keep it. */
final class WatchLimitAdviceTest extends TestCase
{
    /** @return iterable<string, array{int, int, int}> */
    public static function suggestions(): iterable
    {
        yield 'a small library over the old default' => [10_000, 8192, 65_536];
        yield 'a quarter of headroom crosses a multiple' => [60_000, 8192, 131_072];
        yield 'a large library' => [400_000, 65_536, 524_288];
        yield 'a need under the current limit still raises it' => [1_000, 524_288, 589_824];
    }

    #[DataProvider('suggestions')]
    public function testTheSuggestionLeavesHeadroomAndPassesTheCurrentLimit(int $needed, int $current, int $expected): void
    {
        self::assertSame($expected, WatchLimitAdvice::suggestedLimit($needed, $current));
    }

    public function testTheCommandsSetTheLimitNowAndAfterARestart(): void
    {
        self::assertSame([
            'sudo sysctl fs.inotify.max_user_watches=524288',
            'echo fs.inotify.max_user_watches=524288 | sudo tee /etc/sysctl.d/60-tabularr-inotify.conf',
        ], WatchLimitAdvice::commands(524288));
    }
}
