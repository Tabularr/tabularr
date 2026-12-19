<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Utils\NameMark;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\RelayedVisitors;
use App\Web\Security\RelayedVisitorsHealthCheck;
use PHPUnit\Framework\TestCase;

/** Pins when the health list says an install that cannot tell its visitors apart has no password. */
final class RelayedVisitorsHealthCheckTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ContainerRuntime::ENV);
    }

    public function testDockerDesktopWithNoPasswordRaisesTheRow(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);

        $issues = $this->check('none')->issues();

        self::assertCount(1, $issues);
        self::assertSame(RelayedVisitorsHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringStartsWith('Docker Desktop gives every visitor the same address', $issues[0]->message);
        self::assertStringContainsString('cannot tell them apart', $issues[0]->message);
        self::assertStringContainsString('Publish the port on 127.0.0.1', $issues[0]->message);
        self::assertStringContainsString('or set a password', $issues[0]->message);
        self::assertFalse($issues[0]->dismissable);
    }

    public function testPodmansSlirp4netnsNetworkWithNoPasswordRaisesTheRow(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::PodmanSlirp4netns->value);

        $issues = $this->check('none')->issues();

        self::assertCount(1, $issues);
        self::assertStringStartsWith("Podman's slirp4netns network gives every visitor the same address", $issues[0]->message);
        self::assertStringContainsString('Set a password', $issues[0]->message);
        self::assertStringNotContainsString('127.0.0.1', $issues[0]->message);
        self::assertSame([], $this->check('forms')->issues());
    }

    public function testPodmanOnANetworkThatKeepsAddressesNeverRaisesTheRow(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::Podman->value);

        self::assertSame([], $this->check('none')->issues());
    }

    public function testDockerDesktopWithAPasswordUnderLocalNetworkOnlyRaisesADismissableRow(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);

        $issues = $this->check('forms')->issues();

        self::assertCount(1, $issues);
        self::assertSame(RelayedVisitorsHealthCheck::LOCAL_ONLY_KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertTrue($issues[0]->dismissable);
        self::assertNotSame('', $issues[0]->fingerprint);
        self::assertSame($issues[0]->fingerprint, $this->check('forms')->issues()[0]->fingerprint);
        self::assertStringContainsString(NameMark::fromStars('*Local Network Only* refuses none of them'), $issues[0]->message);
        self::assertStringContainsString('publish the port on 127.0.0.1', $issues[0]->message);
    }

    public function testDockerDesktopWithAPasswordUnderAnywhereRaisesNothing(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);

        self::assertSame([], $this->check('forms', 'anywhere')->issues());
    }

    public function testAnUnreadableNetworkAccessCountsAsLocalNetworkOnly(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);

        self::assertCount(1, $this->check('forms', 'everywhere')->issues());
    }

    public function testAPasswordEndsTheRowOnPodmansSlirp4netnsNetwork(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::PodmanSlirp4netns->value);

        self::assertSame([], $this->check('forms')->issues());
        self::assertSame([], $this->check('forms', 'anywhere')->issues());
    }

    public function testAnyOtherInstallNeverRaisesTheRow(): void
    {
        putenv(ContainerRuntime::ENV);

        self::assertSame([], $this->check('none')->issues());
    }

    private function check(string $method, string $networkAccess = 'local_only'): RelayedVisitorsHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityNetworkAccess')->willReturn($networkAccess);

        return new RelayedVisitorsHealthCheck(new RelayedVisitors(), new AuthPolicyFactory($config), $config);
    }
}
