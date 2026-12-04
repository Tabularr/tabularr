<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleEditConnection;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleEditConnectionTest extends TestCase
{
    public function testARowBecomesTheMenusConnection(): void
    {
        $connection = MediaManagerTitleEditConnection::fromRow(['connection_id' => '5', 'connection_name' => 'Sonarr 4K', 'type' => 'sonarr']);

        self::assertSame(['connection_id' => 5, 'name' => 'Sonarr 4K', 'type' => 'sonarr'], $connection->toArray());
    }

    public function testAMissingColumnReadsAsEmpty(): void
    {
        self::assertSame(['connection_id' => 0, 'name' => '', 'type' => ''], MediaManagerTitleEditConnection::fromRow([])->toArray());
    }
}
