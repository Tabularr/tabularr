<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Setup\SetupStep;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The claim gate through the real kernel, on a fresh data root.
 *
 * With the claim code turned on, as config.json keeps it once provisioning minted a code, an
 * unclaimed install serves its claim page and the probes, and holds every other request, the
 * Security page and its save included. A claimed or upgraded install is served as before, and so
 * is every install while the claim code is off.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelClaimTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('kernel-claim');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(ClaimCodeSwitch::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe
        // this separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_FORWARDED']);
        // The kernel keeps a writable php.ini session folder, such as Debian's
        // /var/lib/php/sessions, over the data root's. The bundled runtime has no php.ini, so
        // its sessions go under the data root, where the assertions look.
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

    public function testAnUnclaimedInstallHoldsALocalVisitorAtTheClaimPage(): void
    {
        $kernel = $this->boot([]);
        $this->mintClaimCode();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';

        foreach (['/', '/media', '/settings/security'] as $path) {
            $page = $kernel->handle(new Request('GET', $path));
            self::assertSame(302, $page->getStatusCode(), $path);
            self::assertSame('/claim', $page->getHeaders()['Location'] ?? '', $path);
        }

        $save = $kernel->handle(new Request('POST', '/settings/security/save', [], [], [
            'authentication_method' => 'forms',
            'network_access'        => 'anywhere',
        ]));
        self::assertSame(303, $save->getStatusCode());
        self::assertSame('/claim', $save->getHeaders()['Location'] ?? '');
    }

    public function testAnUnclaimedInstallServesItsClaimPageAndTheUptimeProbe(): void
    {
        $kernel = $this->boot([]);
        $this->mintClaimCode();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $claim = $kernel->handle(new Request('GET', '/claim'));
        self::assertSame(200, $claim->getStatusCode());
        self::assertStringContainsString('name="code"', $claim->getBody());
        self::assertStringContainsString('name="_csrf"', $claim->getBody());

        self::assertSame(200, $kernel->handle(new Request('GET', '/api/health'))->getStatusCode());
    }

    /** The network gate still comes first, so a refused client learns nothing about a claim. */
    public function testAnUnclaimedInstallStillRefusesAClientOutsideTheNetwork(): void
    {
        $kernel = $this->boot([]);
        $this->mintClaimCode();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $page = $kernel->handle(new Request('GET', '/claim', [], ['Accept' => 'application/json']));

        self::assertSame(403, $page->getStatusCode());
        self::assertSame('remote_access_refused', $this->code($page));
    }

    /** An install with no claim code, which is every upgraded install, serves the app as before. */
    public function testAnInstallWithoutAClaimCodeIsServedAsBefore(): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/security'))->getStatusCode());
        $claim = $kernel->handle(new Request('GET', '/claim'));
        self::assertSame(302, $claim->getStatusCode());
        self::assertSame('/', $claim->getHeaders()['Location'] ?? '');
    }

    /**
     * With the claim code off, as it is by default, the first page visit of a new install from
     * another computer on the network lands on Setup's Welcome, and the Media Table still opens.
     */
    public function testANewInstallWithTheClaimCodeOffOpensSetupsWelcome(): void
    {
        $kernel = $this->boot([ClaimCodeSwitch::SETTING => '0']);
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';

        $home = $kernel->handle(new Request('GET', '/'));
        self::assertSame(302, $home->getStatusCode());
        self::assertSame(SetupStep::Welcome->url(firstRun: true), $home->getHeaders()['Location'] ?? '');
        self::assertSame(200, $kernel->handle(new Request('GET', SetupStep::Welcome->url()))->getStatusCode());
        self::assertSame(200, $kernel->handle(new Request('GET', '/media'))->getStatusCode());
    }

    /** With the claim code off, a code file nobody entered holds nothing, and the claim page sends the visitor in. */
    public function testAnInstallWithTheClaimCodeOffIsNeverHeld(): void
    {
        $kernel = $this->boot([ClaimCodeSwitch::SETTING => '0']);
        $this->mintClaimCode();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';

        foreach (['/', '/settings/security'] as $path) {
            $page = $kernel->handle(new Request('GET', $path));
            self::assertNotSame('/claim', $page->getHeaders()['Location'] ?? '', $path);
        }
        self::assertSame(200, $kernel->handle(new Request('GET', '/settings/security'))->getStatusCode());
        $claim = $kernel->handle(new Request('GET', '/claim'));
        self::assertSame(302, $claim->getStatusCode());
        self::assertSame('/', $claim->getHeaders()['Location'] ?? '');
    }

    /**
     * A claimed install's claim page redirects and leaves no session file, so asking for it
     * cannot fill the disk with them.
     */
    public function testAClaimedInstallsClaimPageLeavesNoSession(): void
    {
        $kernel = $this->boot([]);
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';

        foreach ([[], ['Cookie' => \App\Web\WebKernel::sessionCookieName() . '=madeup']] as $headers) {
            $claim = $kernel->handle(new Request('GET', '/claim', [], $headers));
            self::assertSame(302, $claim->getStatusCode());
            self::assertSame('/', $claim->getHeaders()['Location'] ?? '');
        }

        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'The claim page started a session.');
        self::assertSame([], $this->sessionFiles(), 'The claim page left a session file.');
    }

    /** A request an unclaimed install holds at the claim page leaves no session file. */
    public function testARequestHeldForTheClaimLeavesNoSession(): void
    {
        $kernel = $this->boot([]);
        $this->mintClaimCode();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';

        foreach (['/', '/media'] as $path) {
            self::assertSame(302, $kernel->handle(new Request('GET', $path))->getStatusCode(), $path);
        }
        session_write_close();

        self::assertSame([], $this->sessionFiles(), 'A held request left a session file.');
    }

    /**
     * The session files under the data root.
     *
     * @return list<string>
     */
    private function sessionFiles(): array
    {
        $found = glob($this->root . '/runtime/sessions/sess_*');

        return is_array($found) ? $found : [];
    }

    private function mintClaimCode(): void
    {
        $minted = ClaimCodeFile::atDataRoot()->mint();
        self::assertTrue($minted->isSuccess(), $minted->getMessage());
    }

    /**
     * Boots a kernel on a fresh data root whose config.json holds `$global` over the template,
     * with the claim code turned on unless `$global` says otherwise.
     *
     * @param array<string, string> $global
     */
    private function boot(array $global): WebKernel
    {
        $this->writeConfig($global);
        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();

        return $kernel;
    }

    private function code(Response $response): string
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body, $response->getBody());

        return is_string($body['code'] ?? null) ? $body['code'] : '';
    }

    /** @param array<string, string> $overrides */
    private function writeConfig(array $overrides): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = array_merge($global, [ClaimCodeSwitch::SETTING => '1'], $overrides);
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }
}
