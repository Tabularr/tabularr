<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\BootError;
use App\Web\Services\StartupFailurePage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The 500 web/index.php sends when a request failed before the kernel could answer.
 */
final class StartupFailurePageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('startup-failed');
        mkdir($this->dir . '/logs');
        file_put_contents($this->dir . '/config.json', (string) json_encode(['global_config' => ['log_dir' => $this->dir . '/logs']]));
        BootError::setConfigPath($this->dir . '/config.json');
    }

    protected function tearDown(): void
    {
        BootError::setConfigPath(null);
    }

    public function testNamesTheLogAndKeepsTheExceptionOut(): void
    {
        $response = StartupFailurePage::response('index');
        $html = $response->getBody();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('could not start', $html);
        self::assertStringContainsString('app.log', $html);
        self::assertStringContainsString('Try Again', $html);
        self::assertStringContainsString('before it could show the page you opened', $html);
        self::assertStringContainsString('If this page comes back, restart Tabularr.', $html);
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    /** The page answers before the network rule, and the folder names an account on some installs. */
    public function testOnlyABrowserOnThisComputerReadsTheLogsFolder(): void
    {
        $before = $_SERVER;
        try {
            $visitors = [
                ['127.0.0.1', 'localhost:7676', '', true],
                ['192.168.1.40', '192.168.1.56:7676', '', false],
                ['203.0.113.9', 'tabularr.example.com', '', false],
                ['127.0.0.1', 'localhost:7676', '203.0.113.9', false],
                ['127.0.0.1', '192.168.1.56:8090', '', false],
            ];
            foreach ($visitors as [$peer, $host, $forwardedFor, $seesFolder]) {
                $_SERVER['REMOTE_ADDR'] = $peer;
                $_SERVER['HTTP_HOST'] = $host;
                $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwardedFor;
                $html = StartupFailurePage::response('index')->getBody();

                self::assertSame($seesFolder, str_contains($html, 'startup-failed'), $peer . ' ' . $host . ' ' . $forwardedFor);
                self::assertStringContainsString('app.log', $html);
            }
        } finally {
            $_SERVER = $before;
        }
    }

    public function testCarriesTheHeaderPolicyWithTheNonceItsStylesUse(): void
    {
        $response = StartupFailurePage::response('index');
        $policy = $response->getHeaders()['Content-Security-Policy'] ?? '';

        self::assertSame(1, preg_match("/'nonce-([^']+)'/", $policy, $match), $policy);
        self::assertStringContainsString('nonce="' . ($match[1] ?? '') . '"', $response->getBody());
    }

    public function testMainLogPathFollowsConfigJson(): void
    {
        self::assertSame($this->dir . '/logs/app.log', str_replace('\\', '/', BootError::mainLogPath('index')));
    }
}
