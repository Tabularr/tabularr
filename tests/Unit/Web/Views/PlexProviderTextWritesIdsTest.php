<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The Custom Metadata Provider for Plex section's texts on the Metadata page write "IDs", as every other text a
 * person reads does, where they used to write "ids".
 */
final class PlexProviderTextWritesIdsTest extends TestCase
{
    public function testThePlexProviderTextsWriteIds(): void
    {
        $files = glob(dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/metadata/plex-provider-*.php');
        self::assertNotFalse($files);
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            self::assertDoesNotMatchRegularExpression('/(?<![$\-_\w])ids\b/', $source, basename($file));
        }
    }
}
