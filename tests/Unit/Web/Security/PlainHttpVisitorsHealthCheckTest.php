<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Core\Health\HealthSeverity;
use App\Web\Security\PlainHttpVisitorsHealthCheck;
use App\Web\Security\PlainHttpVisitorSighting;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/** The health check for a visitor from outside the local network served over plain HTTP. */
final class PlainHttpVisitorsHealthCheckTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('plain-http-visitor-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    public function testSaysNothingWithoutASighting(): void
    {
        self::assertSame([], (new PlainHttpVisitorsHealthCheck($this->sighting('100')))->issues());
    }

    public function testNamesTheVisitorAndTheWayToEncrypt(): void
    {
        $this->sighting('100')->record('203.0.113.9');

        $issues = (new PlainHttpVisitorsHealthCheck($this->sighting('100')))->issues();

        self::assertCount(1, $issues);
        self::assertSame(PlainHttpVisitorsHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Visitors from outside reach Tabularr unencrypted', $issues[0]->title);
        self::assertStringStartsWith('203.0.113.9 reached Tabularr over plain HTTP', $issues[0]->message);
        self::assertStringContainsString('reverse proxy with HTTPS', $issues[0]->message);
        self::assertSame('/settings/security#security-access-policy', $issues[0]->actionUrl);
    }

    public function testARestartClearsTheRow(): void
    {
        $this->sighting('100')->record('203.0.113.9');

        self::assertSame([], (new PlainHttpVisitorsHealthCheck($this->sighting('101')))->issues());
    }

    private function sighting(string $launch): PlainHttpVisitorSighting
    {
        return new PlainHttpVisitorSighting($this->path, $launch);
    }
}
