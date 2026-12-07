<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use PHPUnit\Framework\TestCase;

final class ServarrContextTest extends TestCase
{
    private function makeContext(string $type = 'sonarr'): ServarrContext
    {
        return new ServarrContext(
            /* @phpstan-ignore argument.type */
            meta     : ServarrTypeMeta::forType($type),
            titlePath: '/Shows/MyShow',
            baseUrl  : 'http://localhost:8989',
            apiKey   : 'abc123',
            dbId     : 42,
        );
    }

    public function testGetType(): void
    {
        $this->assertSame('sonarr', $this->makeContext('sonarr')->getType());
        $this->assertSame('radarr', $this->makeContext('radarr')->getType());
    }

    public function testIsSonarr(): void
    {
        $this->assertTrue($this->makeContext('sonarr')->isSonarr());
        $this->assertFalse($this->makeContext('radarr')->isSonarr());
    }

    public function testIsRadarr(): void
    {
        $this->assertTrue($this->makeContext('radarr')->isRadarr());
        $this->assertFalse($this->makeContext('sonarr')->isRadarr());
    }

    public function testGetApiPrefixAppendsApiV3(): void
    {
        $ctx = $this->makeContext();
        $this->assertSame('http://localhost:8989/api/v3', $ctx->getApiPrefix());
    }

    public function testGetApiPrefixWithTrailingSlash(): void
    {
        $ctx = new ServarrContext(
            /* @phpstan-ignore argument.type */
            meta     : ServarrTypeMeta::forType('radarr'),
            titlePath: '/Movies',
            baseUrl  : 'http://localhost:7878/',
            apiKey   : 'key',
        );
        // Base URL has trailing slash. Documents that the class does NOT strip it
        $this->assertSame('http://localhost:7878//api/v3', $ctx->getApiPrefix());
    }

    public function testGetTitlePath(): void
    {
        $this->assertSame('/Shows/MyShow', $this->makeContext()->getTitlePath());
    }

    public function testGetBaseUrl(): void
    {
        $this->assertSame('http://localhost:8989', $this->makeContext()->getBaseUrl());
    }

    public function testGetApiKey(): void
    {
        $this->assertSame('abc123', $this->makeContext()->getApiKey());
    }

    public function testGetIdType(): void
    {
        // sonarr uses 'tvdb' per ServarrTypeMeta
        $this->assertSame('tvdb', $this->makeContext()->getIdType());
    }

    public function testGetEndpoint(): void
    {
        // sonarr uses 'series' per ServarrTypeMeta
        $this->assertSame('series', $this->makeContext()->getEndpoint());
    }

    public function testGetIdField(): void
    {
        // sonarr uses 'seriesId' per ServarrTypeMeta
        $this->assertSame('seriesId', $this->makeContext()->getIdField());
    }

    public function testGetDbId(): void
    {
        $this->assertSame(42, $this->makeContext()->getDbId());
    }

    public function testNotifiesOnChangesDefaultsToOff(): void
    {
        $this->assertFalse($this->makeContext()->notifiesOnChanges());
    }

    public function testNotifiesOnChangesCanBeOptedIn(): void
    {
        $ctx = new ServarrContext(
            /* @phpstan-ignore argument.type */
            meta: ServarrTypeMeta::forType('sonarr'),
            titlePath: '/Shows',
            baseUrl: 'http://localhost:8989',
            apiKey: 'key',
            scanRequests: \App\Connections\Registry\ScanRequests::All,
        );
        $this->assertTrue($ctx->notifiesOnChanges());
    }

    public function testGetDbIdDefaultsToNull(): void
    {
        $ctx = new ServarrContext(
            /* @phpstan-ignore argument.type */
            meta     : ServarrTypeMeta::forType('sonarr'),
            titlePath: '/Shows',
            baseUrl  : 'http://localhost:8989',
            apiKey   : 'key',
        );
        $this->assertNull($ctx->getDbId());
    }

    /**
     * SERVARR-RENAME-PATH-SPLITS-BACKSLASH: the remote side of a path mapping says the media
     * manager's system, a drive or a share for Windows, and a connection with no mapping runs
     * where this host's paths are named the same, so it is read as this host's system.
     */
    public function testUsesWindowsPathsFollowsTheRemoteSideOfThePathMappings(): void
    {
        $this->assertTrue(self::withMappings([['remote' => 'D:\\TV', 'local' => '/tv']])->usesWindowsPaths());
        $this->assertTrue(self::withMappings([['remote' => '\\\\nas\\tv', 'local' => '/tv']])->usesWindowsPaths());
        $this->assertFalse(self::withMappings([['remote' => '/data/tv', 'local' => 'T:/tv']])->usesWindowsPaths());
        $this->assertSame(PHP_OS_FAMILY === 'Windows', self::withMappings([])->usesWindowsPaths());
    }

    /**
     * A Sonarr context with the given path mappings.
     *
     * @param list<array{remote: string, local: string}> $mappings
     */
    private static function withMappings(array $mappings): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext(
            meta        : $meta,
            titlePath   : '/Shows/MyShow',
            baseUrl     : 'http://localhost:8989',
            apiKey      : 'abc123',
            pathMappings: $mappings,
        );
    }
}
