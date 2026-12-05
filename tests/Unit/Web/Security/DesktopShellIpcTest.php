<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\DesktopShellIpc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The address a page served to the desktop shell may call the shell on, which `connect-src` adds.
 *
 * In the Windows window every call the page made to the shell was first refused by
 * `connect-src 'self'`, 21 refusals in two page loads on guest 836 on 2026-12-03, before Tauri fell
 * back to another way. A browser keeps the strict policy, because in a browser `http://ipc.localhost`
 * is a server on this computer like any other.
 */
final class DesktopShellIpcTest extends TestCase
{
    private const string EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0';
    private const string SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko)';
    private const string WEBKITGTK = 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64) AppleWebKit/605.1.15 (KHTML, like Gecko)';

    /** @return array<string, array{string, bool, string}> */
    public static function clients(): array
    {
        return [
            'the Windows window' => [self::EDGE . ' TabularrDesktop', true, 'http://ipc.localhost'],
            'the Mac window' => [self::SAFARI . ' TabularrDesktop', true, 'ipc:'],
            'the Linux window' => [self::WEBKITGTK . ' TabularrDesktop', true, 'ipc:'],
            'Edge on this computer' => [self::EDGE, true, ''],
            'Safari on this computer' => [self::SAFARI . ' Version/27.0 Safari/605.1.15', true, ''],
            'the word inside another word' => [self::EDGE . ' NotTabularrDesktopAtAll', true, ''],
            'the word from another computer' => [self::EDGE . ' TabularrDesktop', false, ''],
            'no user agent' => ['', true, ''],
        ];
    }

    #[DataProvider('clients')]
    public function testOnlyTheShellOnThisComputerIsGivenItsAddress(string $userAgent, bool $onThisComputer, string $expected): void
    {
        self::assertSame($expected, DesktopShellIpc::connectSource($userAgent, $onThisComputer));
    }

    /** The shell adds the same word, which a test of the shell holds in step with this one. */
    public function testTheShellAddsTheWordTheServerReads(): void
    {
        $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/desktop/src/user_agent.rs');

        self::assertStringContainsString('pub const TOKEN: &str = "' . DesktopShellIpc::USER_AGENT_TOKEN . '";', $shell);
    }
}
