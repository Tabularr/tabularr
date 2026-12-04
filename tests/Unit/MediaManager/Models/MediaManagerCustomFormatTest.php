<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerCustomFormat;
use PHPUnit\Framework\TestCase;

final class MediaManagerCustomFormatTest extends TestCase
{
    public function testFromRowWithNormalValues(): void
    {
        $row = [
            'id'                       => 10,
            'remote_id'         => 5,
            'connection_id'            => 2,
            'name'                     => 'Bluray-1080p',
            'include_when_renaming'    => 1,
        ];

        $format = MediaManagerCustomFormat::fromRow($row);

        $this->assertSame(10, $format->id);
        $this->assertSame(5, $format->customFormatId);
        $this->assertSame(2, $format->connectionId);
        $this->assertSame('Bluray-1080p', $format->name);
        $this->assertSame(1, $format->includeWhenRenaming);
    }

    public function testFromRowWithTypeCoercion(): void
    {
        $row = [
            'id'                       => '3',
            'remote_id'         => '17',
            'connection_id'            => '9',
            'name'                     => 777,
            'include_when_renaming'    => '1',
        ];

        $format = MediaManagerCustomFormat::fromRow($row);

        $this->assertSame(3, $format->id);
        $this->assertSame(17, $format->customFormatId);
        $this->assertSame(9, $format->connectionId);
        $this->assertSame('777', $format->name);
        $this->assertSame(1, $format->includeWhenRenaming);
    }

    public function testFromRowWithNullValues(): void
    {
        $row = [
            'id'                       => null,
            'remote_id'         => null,
            'connection_id'            => null,
            'name'                     => null,
        ];

        $format = MediaManagerCustomFormat::fromRow($row);

        $this->assertSame(0, $format->id);
        $this->assertSame(0, $format->customFormatId);
        $this->assertSame(0, $format->connectionId);
        $this->assertSame('', $format->name);
        $this->assertSame(0, $format->includeWhenRenaming);
    }

    public function testFromRowWithEmptyStrings(): void
    {
        $row = [
            'id'                       => '',
            'remote_id'         => '',
            'connection_id'            => '',
            'name'                     => '',
        ];

        $format = MediaManagerCustomFormat::fromRow($row);

        $this->assertSame(0, $format->id);
        $this->assertSame(0, $format->customFormatId);
        $this->assertSame(0, $format->connectionId);
        $this->assertSame('', $format->name);
        $this->assertSame(0, $format->includeWhenRenaming);
    }
}
