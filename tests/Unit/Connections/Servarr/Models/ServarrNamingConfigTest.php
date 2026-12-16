<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrNamingConfig;
use PHPUnit\Framework\TestCase;

final class ServarrNamingConfigTest extends TestCase
{
    public function testSonarrUsesItsEpisodeLayout(): void
    {
        $config = new ServarrNamingConfig('sonarr', 'Sonarr', 'episode', '', '', 'movie');
        self::assertSame('episode', $config->standardLayout());
    }
}
