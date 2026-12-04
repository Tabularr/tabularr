<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use PHPUnit\Framework\TestCase;

/** Title reports share the catalog's connection naming rule. */
final class ServarrTitleRefTest extends TestCase
{
    public function testDisplayNameUsesTheTrimmedNameOrTypeLabel(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        foreach ([' Main ' => 'Main', '' => 'Radarr', '   ' => 'Radarr'] as $name => $expected) {
            $title = new ServarrTitleRef(new ServarrContext($meta, '/title', 'http://example.invalid', 'key', connectionName: $name), 1);
            self::assertSame($expected, $title->displayName());
        }
    }
}
