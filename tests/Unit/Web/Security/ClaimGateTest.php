<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Web\Http\Request;
use App\Web\Security\ClaimGate;
use App\Web\Security\PublicRouteRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An unclaimed install answers nothing but its claim page and the public probes.
 */
final class ClaimGateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('claim-gate') . '/claim-code.txt';
    }

    /** A gate whose claim code was turned on, which is how every test below but the last ones sees it. */
    private function gate(bool $pending, bool $switchOn = true): ClaimGate
    {
        $file = new ClaimCodeFile($this->path);
        if ($pending) {
            self::assertTrue($file->mint()->isSuccess());
        }

        return new ClaimGate(
            $file,
            self::createStub(\App\Core\Logging\LoggerInterface::class),
            new ClaimCodeSwitch(static fn(): bool => $switchOn),
        );
    }

    /** With the claim code off, a code file nobody entered holds nothing, and the gate leaves it alone. */
    public function testAnInstallWithTheClaimCodeOffServesEverythingWhateverTheFileSays(): void
    {
        $gate = $this->gate(true, false);

        self::assertFalse($gate->isPending());
        self::assertNull($gate->holdingResponse(self::request('/')));
        self::assertNull($gate->holdingResponse(self::request('/settings/security/save', 'POST')));
        self::assertNull($gate->holdingResponse(self::request('/api/v1/system/status')));
        self::assertNull($gate->holdingResponse(self::request('/media', 'GET', ['HX-Request' => 'true'])));
        self::assertFileExists($this->path);
    }

    /** @param array<string, string> $headers */
    private static function request(string $path, string $method = 'GET', array $headers = []): Request
    {
        return new Request($method, $path, [], $headers);
    }

    public function testAnInstallWithNoClaimCodeServesEverything(): void
    {
        $gate = $this->gate(false);

        self::assertNull($gate->holdingResponse(self::request('/')));
        self::assertNull($gate->holdingResponse(self::request('/settings/security/save', 'POST')));
        self::assertNull($gate->holdingResponse(self::request('/api/v1/system/status')));
    }

    /** @return list<array{string}> */
    public static function heldPaths(): array
    {
        return [['/'], ['/media'], ['/settings/security'], ['/login'], ['/hooks/servarr']];
    }

    #[DataProvider('heldPaths')]
    public function testAnUnclaimedInstallSendsAPageVisitToTheClaimPage(string $path): void
    {
        $response = $this->gate(true)->holdingResponse(self::request($path));

        self::assertNotNull($response);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/claim', $response->getHeaders()['Location']);
    }

    public function testAnUnclaimedInstallRefusesASettingsSave(): void
    {
        $response = $this->gate(true)->holdingResponse(self::request('/settings/security/save', 'POST'));

        self::assertNotNull($response);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/claim', $response->getHeaders()['Location']);
    }

    public function testAnUnclaimedInstallAnswersAPartialAndAFetchWithoutTheApp(): void
    {
        $gate = $this->gate(true);

        $htmx = $gate->holdingResponse(self::request('/settings/security', 'GET', ['HX-Request' => 'true']));
        self::assertNotNull($htmx);
        self::assertSame(403, $htmx->getStatusCode());
        self::assertSame('/claim', $htmx->getHeaders()['HX-Redirect']);

        $json = $gate->holdingResponse(self::request('/ui/system/status', 'GET', ['Accept' => 'application/json']));
        self::assertNotNull($json);
        self::assertSame(403, $json->getStatusCode());
        self::assertStringContainsString('claim_required', $json->getBody());

        $api = $gate->holdingResponse(self::request('/api/v1/system/status', 'GET', ['Authorization' => 'Bearer x']));
        self::assertNotNull($api);
        self::assertSame(403, $api->getStatusCode());
    }

    public function testAnUnclaimedInstallStillAnswersTheClaimPageAndThePublicProbes(): void
    {
        $gate = $this->gate(true);

        foreach (ClaimGate::ANSWERED_WHILE_HELD as $path) {
            self::assertNull($gate->holdingResponse(self::request($path)), $path);
        }
        self::assertNull($gate->holdingResponse(self::request('/claim', 'POST')));
    }

    /** Each path a held install answers is public, so the claim gate opens nothing AuthGuard closes. */
    public function testEveryPathAnsweredWhileHeldIsAPublicPath(): void
    {
        $registry = new PublicRouteRegistry();

        foreach (ClaimGate::ANSWERED_WHILE_HELD as $path) {
            self::assertTrue($registry->isPublic($path), $path);
        }
    }

    public function testEnteringTheCodeOpensTheAppToTheSameGate(): void
    {
        $gate = $this->gate(true);
        self::assertTrue($gate->isPending());

        self::assertTrue((new ClaimCodeFile($this->path))->complete()->isSuccess());

        self::assertFalse($gate->isPending());
        self::assertNull($gate->holdingResponse(self::request('/')));
    }

    public function testAClaimedInstallStaysClaimedForTheLifeOfTheServer(): void
    {
        $gate = $this->gate(false);
        self::assertFalse($gate->isPending());

        self::assertTrue((new ClaimCodeFile($this->path))->mint()->isSuccess());

        self::assertFalse($gate->isPending());
    }
}
