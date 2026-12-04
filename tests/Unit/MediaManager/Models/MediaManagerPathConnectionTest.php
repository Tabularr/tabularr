<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\Connections\Registry\Connection;
use App\MediaManager\Models\MediaManagerPathConnection;
use PHPUnit\Framework\TestCase;

final class MediaManagerPathConnectionTest extends TestCase
{
    public function testFromRowWithNormalValues(): void
    {
        $row = [
            'path'       => '/media/tv',
            'id'         => 5,
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr',
            'type'       => 'sonarr',
            'address'    => '10.0.0.2',
            'port'       => 8989,
            'ssl'        => 1,
            'base_url'   => '/sonarr',
            'api_key'    => 'abc123',
            'media_type' => 'tv',
        ];

        $entry = MediaManagerPathConnection::fromRow($row);

        $this->assertSame('/media/tv', $entry->candidatePath);
        $this->assertSame(5, $entry->id);
        $this->assertSame('sonarr-main', $entry->configKey);
        $this->assertSame('Sonarr', $entry->name);
        $this->assertSame('sonarr', $entry->type);
        $this->assertSame('10.0.0.2', $entry->address);
        $this->assertSame(8989, $entry->port);
        $this->assertTrue($entry->ssl);
        $this->assertSame('/sonarr', $entry->baseUrl);
        $this->assertSame('abc123', $entry->apiKey);
        $this->assertSame('tv', $entry->mediaType);
    }

    public function testFromRowNormalizesBackslashesAndTrailingSlashInCandidatePath(): void
    {
        $row = [
            'path' => 'D:\\Media\\Movies\\',
            'id'   => 1,
        ];

        $entry = MediaManagerPathConnection::fromRow($row);

        $this->assertSame('D:/Media/Movies', $entry->candidatePath);
    }

    public function testFromRowWithTypeCoercion(): void
    {
        $row = [
            'path'       => '/media/movies',
            'id'         => '9',
            'config_key' => 'radarr',
            'name'       => 'Radarr',
            'type'       => 'radarr',
            'address'    => '127.0.0.1',
            'port'       => '7878',
            'ssl'        => '0',
            'base_url'   => '',
            'api_key'    => 'key',
            'media_type' => 'movie',
        ];

        $entry = MediaManagerPathConnection::fromRow($row);

        $this->assertSame(9, $entry->id);
        $this->assertSame(7878, $entry->port);
        $this->assertFalse($entry->ssl);
    }

    public function testFromRowDefaultsMediaTypeWhenNullOrAbsent(): void
    {
        $withNull = MediaManagerPathConnection::fromRow(['path' => '/a', 'id' => 1, 'media_type' => null]);
        $this->assertSame('unknown', $withNull->mediaType);

        $absent = MediaManagerPathConnection::fromRow(['path' => '/a', 'id' => 1]);
        $this->assertSame('unknown', $absent->mediaType);
    }

    public function testFromRowWithNullValues(): void
    {
        $row = [
            'path'       => null,
            'id'         => null,
            'config_key' => null,
            'name'       => null,
            'type'       => null,
            'address'    => null,
            'port'       => null,
            'ssl'        => null,
            'base_url'   => null,
            'api_key'    => null,
            'media_type' => null,
        ];

        $entry = MediaManagerPathConnection::fromRow($row);

        $this->assertSame('', $entry->candidatePath);
        $this->assertSame(0, $entry->id);
        $this->assertSame('', $entry->configKey);
        $this->assertSame('', $entry->name);
        $this->assertSame('', $entry->type);
        $this->assertSame('', $entry->address);
        $this->assertSame(0, $entry->port);
        $this->assertFalse($entry->ssl);
        $this->assertSame('', $entry->baseUrl);
        $this->assertSame('', $entry->apiKey);
        $this->assertSame('unknown', $entry->mediaType);
    }

    public function testToConnectionBridgesToConnectionValueObject(): void
    {
        $entry = MediaManagerPathConnection::fromRow([
            'path'       => '/media/tv',
            'id'         => 5,
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr',
            'type'       => 'sonarr',
            'address'    => '10.0.0.2',
            'port'       => 8989,
            'ssl'        => 1,
            'base_url'   => '/sonarr',
            'api_key'    => 'abc123',
            'media_type' => 'tv',
        ]);

        $connection = $entry->toConnection();

        $this->assertInstanceOf(Connection::class, $connection);
        // config_key becomes the VO id; the connection is always enabled and has no web_url.
        $this->assertSame('sonarr-main', $connection->id);
        $this->assertSame('Sonarr', $connection->name);
        $this->assertSame('sonarr', $connection->type);
        $this->assertTrue($connection->enabled);
        $this->assertSame('10.0.0.2', $connection->address);
        $this->assertSame(8989, $connection->port);
        $this->assertTrue($connection->ssl);
        $this->assertSame('/sonarr', $connection->baseUrl);
        $this->assertSame('abc123', $connection->apiKey);
        $this->assertSame('', $connection->webUrl);
    }
}
