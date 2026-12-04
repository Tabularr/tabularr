<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerPathContext;
use PHPUnit\Framework\TestCase;

/** The context is a value that carries what its adapter answered, unchanged. */
final class MediaManagerPathContextTest extends TestCase
{
    public function testItCarriesEveryFieldAsGiven(): void
    {
        $context = new MediaManagerPathContext('lidarr', 'Music', notifiesOnChanges: false);

        self::assertSame('lidarr', $context->type);
        self::assertSame('Music', $context->connectionName);
        self::assertFalse($context->notifiesOnChanges);
        self::assertTrue((new \ReflectionClass(MediaManagerPathContext::class))->isReadOnly());
    }

    /** A report names the connection, or its type when the connection has no name. */
    public function testTheDisplayNameFallsBackToTheTypeLabel(): void
    {
        self::assertSame('Main', (new MediaManagerPathContext('sonarr', ' Main ', true))->displayName());
        self::assertSame('Sonarr', (new MediaManagerPathContext('sonarr', '', true))->displayName());
    }
}
