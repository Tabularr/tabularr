<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\BrowserFloor;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * One floor in every place that states it, and the message an older browser gets.
 */
final class BrowserFloorTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%s Safari/537.36';

    public function testTheGuardReadsTheSameVersions(): void
    {
        $contract = json_decode((string) file_get_contents(self::ROOT . '/tools/browser-floor.json'), true);
        self::assertIsArray($contract);

        self::assertSame([
            'chrome'  => BrowserFloor::CHROME,
            'edge'    => BrowserFloor::CHROME,
            'firefox' => BrowserFloor::FIREFOX,
            'safari'  => BrowserFloor::SAFARI,
        ], $contract['floor'] ?? null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function statements(): iterable
    {
        yield 'the coding rules' => ['docs/CODING_STANDARDS.md', 'Chrome or Edge %d, Firefox %d, or Safari %d, or a later version'];
        yield 'the readme' => ['README.md', 'Chrome and Edge %d or later, Firefox %d or later, and Safari %d or later'];
        yield 'the website' => ['site/content/guides/getting-started/your-first-hour.md', 'Chrome or Edge %d, Firefox %d, or Safari %d, or a later version'];
    }

    #[DataProvider('statements')]
    public function testEveryPageStatesTheFloor(string $page, string $statement): void
    {
        self::assertStringContainsString(
            sprintf($statement, BrowserFloor::CHROME, BrowserFloor::FIREFOX, BrowserFloor::SAFARI),
            (string) file_get_contents(self::ROOT . '/' . $page),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function userAgents(): iterable
    {
        yield 'Chrome 122' => [sprintf(self::CHROME, '122.0.0.0'), true];
        yield 'Chrome 123' => [sprintf(self::CHROME, '123.0.0.0'), false];
        yield 'Edge 122' => [sprintf(self::CHROME, '122.0.0.0') . ' Edg/122.0.0.0', true];
        yield 'Edge 123' => [sprintf(self::CHROME, '123.0.0.0') . ' Edg/123.0.0.0', false];
        yield 'an app on Electron 27' => [sprintf(self::CHROME, '118.0.5993.129') . ' Electron/27.0.4', true];
        yield 'Firefox 127' => ['Mozilla/5.0 (X11; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0', true];
        yield 'Firefox 128' => ['Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0', false];
        yield 'Safari 16' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.6 Safari/605.1.15', true];
        yield 'Safari 17' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15', false];
        yield 'Chrome on iOS 16' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 16_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0.0.0 Mobile/15E148 Safari/604.1', true];
        yield 'Safari on iPadOS 17' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', false];
        yield 'Internet Explorer' => ['Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko', true];
        yield 'the Mac window' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko)', false];
        yield 'the Linux window' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.0 Safari/605.1.15', false];
        yield 'no user agent' => ['', false];
    }

    #[DataProvider('userAgents')]
    public function testTheUserAgentIsRead(string $userAgent, bool $below): void
    {
        self::assertSame($below, BrowserFloor::isBelow($userAgent));
    }

    public function testTheMessageIsForAnOldBrowserAlone(): void
    {
        self::assertStringContainsString('needs ' . BrowserFloor::names() . '.', $this->message(sprintf(self::CHROME, '118.0.0.0')));
        self::assertSame('', trim($this->message(sprintf(self::CHROME, '150.0.0.0'))));
    }

    /** The message comes before the page, for a browser that reads no stylesheet. */
    public function testEveryLayoutStartsItsBodyWithTheMessage(): void
    {
        $layouts = glob(self::ROOT . '/src/Web/Views/layout*.php') ?: [];
        self::assertCount(3, $layouts);
        foreach ($layouts as $layout) {
            $source = (string) file_get_contents($layout);
            $body = strpos($source, '<body ');
            self::assertIsInt($body, basename($layout));
            $message = strpos($source, "<?php require __DIR__ . '/partials/old-browser.php'; ?>", $body);
            self::assertIsInt($message, basename($layout));
            self::assertDoesNotMatchRegularExpression('/<(?!body\b)[a-z]/', substr($source, $body, $message - $body), basename($layout));
        }
    }

    private function message(string $userAgent): string
    {
        $before = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        try {
            return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('partials/old-browser.php', []);
        } finally {
            if ($before === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $before;
            }
        }
    }
}
