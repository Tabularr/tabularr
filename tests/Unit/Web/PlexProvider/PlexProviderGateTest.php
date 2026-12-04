<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\Config;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LoggerInterface;
use App\Web\Http\Request;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\Security\ClaimGate;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlexProvider\PlexProviderCallersFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The gate alone, because the kernel's other guards refuse some of these requests as well. */
final class PlexProviderGateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $runtime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = $this->createTemporaryDirectory('plex-provider-gate');
    }

    public function testAClaimedInstallAcceptsItsOwnAddressAndAnUnclaimedOneNone(): void
    {
        self::assertTrue($this->accepts(on: true));
        self::assertFalse($this->accepts(on: false));

        self::assertTrue($this->claimCode()->mint()->isSuccess());
        self::assertFalse($this->accepts(on: true), 'Nobody has claimed the install.');
    }

    private function accepts(bool $on): bool
    {
        $keyFile = new PlexProviderKeyFile($this->runtime . '/' . PlexProviderKeyFile::FILE_NAME, new PrivateDataFile());
        $key = $keyFile->readOrMake();
        self::assertTrue($key->isSuccess());
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturn($on);
        $request = new Request('GET', '/plex-provider/' . $key->getValue()->secret);
        $claim = new ClaimGate($this->claimCode(), self::createStub(LoggerInterface::class), new ClaimCodeSwitch(static fn(): bool => true));
        (new PlexProviderGate($config, $keyFile, $claim, new PlexProviderActivity($this->runtime . '/' . PlexProviderActivity::FILE_NAME), PlexProviderCallersFactory::withoutConnections()))->admit($request);

        return $request->hasAcceptedSecretPath();
    }

    private function claimCode(): ClaimCodeFile
    {
        return new ClaimCodeFile($this->runtime . '/claim-code.txt');
    }
}
