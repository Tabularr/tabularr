<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\LoginAttemptRepository;
use App\Config\Config;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Model\Library;
use App\Config\Registry\LibraryRegistry;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\StartedContainer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\ClaimController;
use App\Web\Http\Request;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClaimGate;
use App\Web\Security\CsrfService;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\LoopbackRelay;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The claim page: only the right code ends the claim state, and wrong codes are throttled.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[AllowMockObjectsWithoutExpectations]
final class ClaimControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path = '';
    private string $code = '';
    private int $recentFailures = 0;

    /** @var list<Library> */
    private array $libraries = [];
    private LoginAttemptRepository&MockObject $attempts;
    private CsrfService&MockObject $csrfService;

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $infos = [];

    protected function setUp(): void
    {
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '192.168.1.40';
        $this->path = $this->createTemporaryDirectory('claim-controller') . '/claim-code.txt';
        $minted = (new ClaimCodeFile($this->path))->mint();
        self::assertTrue($minted->isSuccess(), $minted->getMessage());
        $this->code = $minted->getValue();

        $this->attempts = $this->createMock(LoginAttemptRepository::class);
        $this->attempts->method('countRecentFailures')->willReturnCallback(fn(): Result => Result::successWithInt($this->recentFailures));
        $this->attempts->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $this->attempts->method('record')->willReturn(Result::successWithInt(1));
        $this->attempts->method('clearFor')->willReturn(Result::successWithInt(0));
        $this->csrfService = $this->createMock(CsrfService::class);
        $this->csrfService->method('ensureSessionToken')->willReturn('csrf-token');
    }

    private function controller(): ClaimController
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn('none');
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('fileSettingInt')->willReturn(7676);

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $logger->method('info')->willReturnCallback(function (string $message): void {
            $this->infos[] = $message;
        });
        $resultHandler = self::createStub(ResultHandler::class);
        // The claim form renders for real, so a test reads what the visitor reads.
        $views = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $vars = []) use ($views): string {
                return $template === 'pages/claim.php'
                    ? $views->render($template, \App\Core\Utils\Cast::toStringKeyedArray($vars))
                    : $template . ' ' . \App\Core\Utils\Cast::toString($vars['contentHtml'] ?? '');
            },
        );
        $file = new ClaimCodeFile($this->path);
        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getLibraries')->willReturnCallback(fn(): array => $this->libraries);

        return new ClaimController(
            new ClaimGate($file, $logger, new ClaimCodeSwitch(static fn(): bool => true)),
            $file,
            new LoginRateLimiter($this->attempts, $resultHandler, $logger),
            new AuthPolicyFactory($config),
            $this->csrfService,
            $viewRenderer,
            $resultHandler,
            $logger,
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['claimbox']), $config, false),
            $libraryRegistry,
        );
    }

    private static function post(string $code): Request
    {
        return new Request('POST', '/claim', [], [], ['_csrf' => 'csrf-token', 'code' => $code]);
    }

    public function testTheClaimPageAsksForTheCode(): void
    {
        $response = $this->controller()->show(new Request('GET', '/claim'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('layout-auth.php', $response->getBody());
        self::assertStringContainsString('name="code"', $response->getBody());
        self::assertStringNotContainsString($this->code, $response->getBody());
    }

    /**
     * The note is one span inside its callout. A callout is a flex row, so bare text beside
     * the code element would lay out as three narrow columns.
     */
    public function testTheClaimNoteIsOneFlowInsideItsCallout(): void
    {
        $body = $this->controller()->show(new Request('GET', '/claim'))->getBody();

        self::assertMatchesRegularExpression('~<p class="callout[^"]*auth-note">\s*<span>\s*Tabularr opens~', $body);
        self::assertMatchesRegularExpression('~it shows the command that prints the code\.\s*</span>\s*</p>~', $body);
    }

    /** A container nothing keeps the data of says so above the code, with the line to add. */
    public function testTheClaimPageSaysThatTheDataIsLost(): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        try {
            $body = $this->controller()->show(new Request('GET', '/claim'))->getBody();
        } finally {
            putenv(ContainerData::ENV);
        }

        self::assertStringContainsString('id="claim-data-lost"', $body);
        self::assertStringContainsString('is on a volume without a name, which Docker made because this container was started with no volume for', $body);
        self::assertStringNotContainsString('No folder or volume is mounted at', $body);
        self::assertStringContainsString('<code class="auth-command">- ./data:', $body);
        self::assertStringContainsString('<code class="auth-command">docker compose up -d</code>', $body);
        self::assertLessThan(strpos($body, 'name="code"'), strpos($body, 'claim-data-lost'));
    }

    /**
     * A Podman container from a plain run, or from a tabularr.container file without the quadlet's
     * line, is told to remove the container and start it again with a volume, and what a file that
     * starts it takes instead: both lines, as the log says.
     */
    public function testTheClaimPageGivesAPodmanContainerFromAPlainRunTheStepsTheLogGives(): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . '=podman');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');
        try {
            $body = $this->controller()->show(new Request('GET', '/claim'))->getBody();
        } finally {
            putenv(ContainerData::ENV);
            putenv(ContainerRuntime::ENV);
            putenv(StartedContainer::ID_ENV);
        }

        self::assertStringContainsString('<code class="auth-command">podman rm -f -v 6349f15d0ae8</code>', $body);
        self::assertStringContainsString('If a tabularr.container file starts this container, add these two lines under [Container] in that file instead', $body);
        self::assertStringContainsString('<code class="auth-command">' . StartedContainer::QUADLET_LINE . '</code>', $body);
        self::assertStringNotContainsString('add this line under [Container]', $body);
    }

    /** A container's visitor reads the command for the computer that runs it, wherever the browser is. */
    public function testEveryVisitorOfAContainerReadsTheCommandOfItsEngine(): void
    {
        foreach (['' => 'docker', '=podman' => 'podman'] as $runtime => $engine) {
            putenv(ContainerData::ENV . '=kept');
            putenv(ContainerRuntime::ENV . $runtime);
            try {
                $body = $this->controller()->show(new Request('GET', '/claim'))->getBody();
            } finally {
                putenv(ContainerData::ENV);
                putenv(ContainerRuntime::ENV);
            }

            self::assertStringContainsString('the computer that runs the container, run this command', $body);
            self::assertMatchesRegularExpression('~<code class="auth-command">' . $engine . ' exec tabularr cat [^<]*claim-code\.txt</code>~', $body);
        }
    }

    public function testTheClaimPageSaysNothingOfTheDataOtherwise(): void
    {
        foreach (['', '=kept', '=unknown'] as $value) {
            putenv(ContainerData::ENV . $value);
            try {
                $body = $this->controller()->show(new Request('GET', '/claim'))->getBody();
            } finally {
                putenv(ContainerData::ENV);
            }

            self::assertStringNotContainsString('claim-data-lost', $body, $value);
        }
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function visitors(): iterable
    {
        yield 'a browser on this computer' => ['127.0.0.1', ['Host' => '127.0.0.1:7676'], true];
        yield 'a browser on this computer by its name' => ['::1', ['Host' => 'claimbox:7676'], true];
        yield 'a device on the local network' => ['192.168.1.40', ['Host' => '192.168.1.10:7676'], false];
        yield 'a relay on this computer, by the port its visitors ask for' => ['127.0.0.1', ['Host' => 'claimbox:8090'], false];
        yield 'a proxy nobody listed, naming its visitor' => ['127.0.0.1', ['Host' => '127.0.0.1:7676', 'X-Forwarded-For' => '127.0.0.1'], false];
    }

    /**
     * The claim file's full path is shown only to a browser on the computer the app runs on.
     *
     * @param array<string, string> $headers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('visitors')]
    public function testOnlyAVisitorOnThisComputerSeesTheClaimFilesPath(string $peer, array $headers, bool $seesPath): void
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $body = $this->controller()->show(new Request('GET', '/claim', [], $headers))->getBody();

        self::assertSame($seesPath, str_contains($body, htmlspecialchars(PathNormalizer::forDisplay($this->path), ENT_QUOTES)), $body);
        self::assertStringContainsString('claim-code.txt', $body);
        if (!$seesPath) {
            self::assertStringContainsString('code is in the file claim-code.txt in Tabularr', $body);
            self::assertStringContainsString('this page in a browser on that computer', $body);
            self::assertStringNotContainsString('<code', $body);
        }
    }

    /** A wrong code shows the same page, so it keeps the path from a visitor on another computer too. */
    public function testAWrongCodeFromAnotherComputerKeepsThePathHidden(): void
    {
        $body = $this->controller()->claim(self::post('2222-2222-2222-2222'))->getBody();

        self::assertStringContainsString('not this install', $body);
        self::assertStringNotContainsString(htmlspecialchars($this->path, ENT_QUOTES), $body);
    }

    public function testTheRightCodeOnAFreshInstallLeadsToTheSetupWelcome(): void
    {
        $this->csrfService->expects($this->once())->method('rotate');

        $response = $this->controller()->claim(self::post($this->code));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/setup/welcome?run=first', $response->getHeaders()['Location']);
        self::assertFileDoesNotExist($this->path);
    }

    public function testTheRightCodeOnAnInstallWithALibraryLeadsToItsSecuritySettings(): void
    {
        $this->csrfService->expects($this->once())->method('rotate');
        $this->libraries = [new Library('tv', 'TV Shows', '', [])];

        $response = $this->controller()->claim(self::post(strtolower($this->code)));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/settings/security', $response->getHeaders()['Location']);
        self::assertFileDoesNotExist($this->path);
        self::assertSame(['This install was claimed from 192.168.1.40.'], $this->infos);
    }

    public function testAWrongCodeLeavesTheInstallUnclaimedAndIsRecorded(): void
    {
        $this->attempts->expects($this->once())->method('record')->with('192.168.1.40', '', false)
            ->willReturn(Result::successWithInt(1));

        $response = $this->controller()->claim(self::post('2222-2222-2222-2222'));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('not this install', $response->getBody());
        self::assertFileExists($this->path);
        self::assertSame(['A wrong claim code was entered from 192.168.1.40.'], $this->warnings);
    }

    public function testAThrottledAddressCannotTryEvenTheRightCode(): void
    {
        $this->recentFailures = 50;

        $response = $this->controller()->claim(self::post($this->code));

        self::assertSame(429, $response->getStatusCode());
        self::assertArrayHasKey('Retry-After', $response->getHeaders());
        self::assertStringContainsString('Too many wrong codes were entered.', $response->getBody());
        self::assertStringNotContainsString('sign-in', $response->getBody(), 'A new install has nobody to sign in.');
        self::assertFileExists($this->path);
    }

    public function testAClaimedInstallSendsTheClaimPageToTheApp(): void
    {
        self::assertTrue((new ClaimCodeFile($this->path))->complete()->isSuccess());

        self::assertSame('/', $this->controller()->show(new Request('GET', '/claim'))->getHeaders()['Location']);
        self::assertSame('/', $this->controller()->claim(self::post($this->code))->getHeaders()['Location']);
    }
}
