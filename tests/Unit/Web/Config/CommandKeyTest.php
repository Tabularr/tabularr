<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\CommandKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The browser's computer decides which key a text names, whatever computer Tabularr runs on. */
#[CoversClass(CommandKey::class)]
final class CommandKeyTest extends TestCase
{
    /** @return iterable<string, array{string, CommandKey}> */
    public static function browsers(): iterable
    {
        yield 'Safari on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Safari/605.1.15', CommandKey::Cmd];
        yield 'Chrome on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', CommandKey::Cmd];
        yield 'Firefox on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:140.0) Gecko/20100101 Firefox/140.0', CommandKey::Cmd];
        yield 'the window of the Mac app' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) TabularrDesktop', CommandKey::Cmd];
        yield 'an iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', CommandKey::Cmd];
        yield 'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', CommandKey::Ctrl];
        yield 'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', CommandKey::Ctrl];
        yield 'no browser named' => ['', CommandKey::Ctrl];
    }

    #[DataProvider('browsers')]
    public function testTheComputerOfTheBrowserDecidesTheKey(string $userAgent, CommandKey $key): void
    {
        self::assertSame($key, CommandKey::ofUserAgent($userAgent));
    }

    public function testTheKeyIsReadFromEachRequestAnew(): void
    {
        $before = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $read = [];
        try {
            foreach (['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'Mozilla/5.0 (Windows NT 10.0)', null] as $userAgent) {
                $_SERVER['HTTP_USER_AGENT'] = $userAgent;
                $read[] = CommandKey::current();
            }
            self::assertSame([CommandKey::Cmd, CommandKey::Ctrl, CommandKey::Ctrl], $read);
        } finally {
            unset($_SERVER['HTTP_USER_AGENT']);
            if ($before !== null) {
                $_SERVER['HTTP_USER_AGENT'] = $before;
            }
        }
    }

    public function testAKeyAMacKeepsForItselfIsNamedWithCtrlThere(): void
    {
        self::assertSame(CommandKey::Ctrl, CommandKey::Cmd->with('Space'));
        self::assertSame(CommandKey::Cmd, CommandKey::Cmd->with('A'));
        self::assertSame(CommandKey::Ctrl, CommandKey::Ctrl->with('A'));
    }

    public function testAssistiveTechnologyReadsTheKeyByItsOwnName(): void
    {
        self::assertSame('Meta', CommandKey::Cmd->aria());
        self::assertSame('Control', CommandKey::Ctrl->aria());
    }
}
