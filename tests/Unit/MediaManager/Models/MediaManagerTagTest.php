<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTag;
use PHPUnit\Framework\TestCase;

final class MediaManagerTagTest extends TestCase
{
    public function testFromRowWithNormalValues(): void
    {
        $row = [
            'id'            => 1,
            'connection_id' => 3,
            'service'       => 'sonarr',
            'remote_tag_id' => '42',
            'name'          => 'HDTV-1080p',
        ];

        $tag = MediaManagerTag::fromRow($row);

        $this->assertSame(1, $tag->id);
        $this->assertSame(3, $tag->connectionId);
        $this->assertSame('sonarr', $tag->service);
        $this->assertSame('42', $tag->remoteTagId);
        $this->assertSame('HDTV-1080p', $tag->name);
    }

    public function testFromRowWithTypeCoercion(): void
    {
        $row = [
            'id'            => '7',
            'connection_id' => '2',
            'service'       => 123,
            'remote_tag_id' => 99,
            'name'          => 456,
        ];

        $tag = MediaManagerTag::fromRow($row);

        $this->assertSame(7, $tag->id);
        $this->assertSame(2, $tag->connectionId);
        $this->assertSame('123', $tag->service);
        $this->assertSame('99', $tag->remoteTagId);
        $this->assertSame('456', $tag->name);
    }

    public function testFromRowWithNullValues(): void
    {
        $row = [
            'id'            => null,
            'connection_id' => null,
            'service'       => null,
            'remote_tag_id' => null,
            'name'          => null,
        ];

        $tag = MediaManagerTag::fromRow($row);

        $this->assertSame(0, $tag->id);
        $this->assertSame(0, $tag->connectionId);
        $this->assertSame('', $tag->service);
        $this->assertSame('', $tag->remoteTagId);
        $this->assertSame('', $tag->name);
    }

    public function testFromRowWithEmptyStrings(): void
    {
        $row = [
            'id'            => '',
            'connection_id' => '',
            'service'       => '',
            'remote_tag_id' => '',
            'name'          => '',
        ];

        $tag = MediaManagerTag::fromRow($row);

        $this->assertSame(0, $tag->id);
        $this->assertSame(0, $tag->connectionId);
        $this->assertSame('', $tag->service);
        $this->assertSame('', $tag->remoteTagId);
        $this->assertSame('', $tag->name);
    }
}
