<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The policy a page gets through the real kernel: the desktop shell on this computer may call its
 * own address, and a plain browser, here or elsewhere, keeps `connect-src 'self'`, and so does a
 * visitor a relay on this computer brings in.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelDesktopShellPolicyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0';
    private const string WEBKITGTK = 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64) AppleWebKit/605.1.15 (KHTML, like Gecko)';

    private string $root;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('kernel-desktop-shell-policy');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        $savePath = ini_get('session.save_path');
        $this->savePathBefore = $savePath === false ? '' : $savePath;
        ini_set('session.save_path', '');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testThePageForTheShellMayCallTheShellAndABrowserMayNot(): void
    {
        $kernel = $this->boot();

        self::assertSame("connect-src 'self' http://ipc.localhost", $this->connectSrc($kernel, '127.0.0.1', self::EDGE . ' TabularrDesktop'), 'the Windows window');
        self::assertSame("connect-src 'self' ipc:", $this->connectSrc($kernel, '127.0.0.1', self::WEBKITGTK . ' TabularrDesktop'), 'the Linux window');
        self::assertSame("connect-src 'self'", $this->connectSrc($kernel, '127.0.0.1', self::EDGE), 'Edge on this computer');
        self::assertSame("connect-src 'self'", $this->connectSrc($kernel, '192.168.1.20', self::EDGE . ' TabularrDesktop'), 'the word from another computer');
        self::assertSame("connect-src 'self'", $this->connectSrc($kernel, '127.0.0.1', self::EDGE . ' TabularrDesktop', 'debian13:8090'), 'the word through a relay on this computer');
    }

    /** The `connect-src` directive of the page the kernel answers `/login` with. */
    private function connectSrc(WebKernel $kernel, string $address, string $userAgent, string $host = '127.0.0.1:7676'): string
    {
        $_SERVER['REMOTE_ADDR'] = $address;
        $response = $kernel->handle(new Request('GET', '/login', [], ['Accept' => 'text/html', 'User-Agent' => $userAgent, 'Host' => $host]));
        $policy = $response->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '';
        self::assertStringContainsString("script-src 'self' 'nonce-", $policy, 'The answer is a page with the page policy.');
        if (preg_match('/connect-src [^;]*/', $policy, $match) !== 1) {
            self::fail('The page policy has no connect-src directive: ' . $policy);
        }

        return $match[0];
    }

    private function boot(): WebKernel
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }
        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];
        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();

        return $kernel;
    }
}
