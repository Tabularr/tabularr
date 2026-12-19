<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\Model\PathMapper;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MediaServer\Support\MediaServerOverlapDiagnostic;
use PHPUnit\Framework\TestCase;

/**
 * What a media-server connection says when it decorated nothing at all.
 *
 * The counters cannot distinguish this from healthy operation. A server carrying
 * libraries the app does not track skips them too, and reports the same
 * `libraries_skipped=8`. Emby did exactly that across two full scans on the test
 * root. So the message has to print the COMPARISON, not the count: what the server
 * reported, what it resolved to here, and what it was measured against.
 */
final class MediaServerOverlapDiagnosticTest extends TestCase
{
    public function testItPrintsTheRemotePathItsResolutionAndTheAppPaths(): void
    {
        $message = MediaServerOverlapDiagnostic::message(
            'Emby',
            ['Emby/Anime Movies' => ['/srv/library/media/Videos/Anime']],
            new PathMapper([['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media']]),
            ['Z:/Videos/Anime'],
        );

        self::assertStringContainsString('Emby', $message);
        self::assertStringContainsString('/srv/library/media/Videos/Anime', $message, 'the path the server reported');
        self::assertStringContainsString(
            '//RaiDrive-Administrator/media/Videos/Anime',
            $message,
            'what that resolved to here — the half that shows the mapping is pointing somewhere else',
        );
        self::assertStringContainsString('Z:/Videos/Anime', $message, 'what it was compared against');
        self::assertStringContainsString('Path Mappings', $message, 'and the fix');
    }

    /** Every route is offered, because any of them landing inside would have matched. */
    public function testItShowsEveryCandidateWhenSeveralRoutesAreConfigured(): void
    {
        $message = MediaServerOverlapDiagnostic::message(
            'Emby',
            ['Emby/Anime Movies' => ['/srv/library/media/Videos/Anime']],
            new PathMapper([
                ['remote' => '/srv/library/media', 'local' => 'Q:'],
                ['remote' => '/srv/library/media', 'local' => 'R:'],
                ['remote' => '/srv/library/media', 'local' => 'S:'],
            ]),
            ['Z:/Videos/Anime'],
        );

        self::assertStringContainsString('Q:/Videos/Anime, R:/Videos/Anime, or S:/Videos/Anime', $message);
    }

    /**
     * A different problem with the same symptom, and it must not be described as a
     * mapping fault: the connection has been excluded from every library path, so there
     * was nothing to compare against at all.
     */
    public function testItNamesThePerPathAllowlistWhenNoAppPathIsBoundToTheConnection(): void
    {
        $message = MediaServerOverlapDiagnostic::message(
            'Jellyfin',
            ['Jellyfin/Movies' => ['/data/Movies']],
            new PathMapper([]),
            [],
        );

        self::assertStringContainsString(NameMark::fromStars('no library path has this connection checked under *Media Servers*'), $message);
        self::assertStringContainsString(SettingsPath::Libraries->value, $message);
    }

    /** A 40-library server prints a pattern, not 40 lines. */
    public function testTheExamplesAreCapped(): void
    {
        $misses = [];
        for ($i = 1; $i <= 8; $i++) {
            $misses["Lib {$i}"] = ["/data/lib{$i}"];
        }

        $message = MediaServerOverlapDiagnostic::message('Emby', $misses, new PathMapper([]), ['Z:/a', 'Z:/b', 'Z:/c', 'Z:/d']);

        self::assertStringContainsString('none of its 8 libraries', $message, 'the full count is still stated');
        self::assertStringContainsString('Lib 3', $message);
        self::assertStringNotContainsString('Lib 4', $message);
        self::assertStringContainsString('Tabularr tracks Z:/a, Z:/b, Z:/c, and 1 more.', $message, 'and the app-path list says what it left out');
    }

    public function testASingleLibraryIsWordedInTheSingular(): void
    {
        $message = MediaServerOverlapDiagnostic::message(
            'Plex',
            ['Movies' => ['/data/Movies']],
            new PathMapper([]),
            ['Z:/Videos'],
        );

        self::assertStringContainsString('none of its 1 library overlaps', $message);
    }
}
