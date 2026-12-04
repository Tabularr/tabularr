<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Config\Model\MediaKind;
use App\MediaServer\MusicSectionMode;
use PHPUnit\Framework\TestCase;

/** Holds the library admission policy for both halves of the music split. */
final class MusicSectionModeTest extends TestCase
{
    /** The music split holds each deferred library outside the other pass. */
    public function testEveryModeAdmitsOnlyItsLibraryKinds(): void
    {
        foreach ([MediaKind::Movie, MediaKind::Series, null] as $notMusic) {
            self::assertTrue(MusicSectionMode::Include->allows($notMusic));
            self::assertTrue(MusicSectionMode::Exclude->allows($notMusic));
            self::assertFalse(MusicSectionMode::Only->allows($notMusic));
        }
        self::assertTrue(MusicSectionMode::Include->allows(MediaKind::Music));
        self::assertFalse(MusicSectionMode::Exclude->allows(MediaKind::Music));
        self::assertTrue(MusicSectionMode::Only->allows(MediaKind::Music));
    }
}
