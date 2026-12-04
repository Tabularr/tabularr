<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Web\Presenters\MediaServerTypes;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The browser's list of media server types is the catalog's, rendered once by layout.php, so
 * the menus offer a media server row for every media server type and for no other.
 */
final class MediaServerTypesTest extends TestCase
{
    public function testTheListIsTheCatalogsMediaServers(): void
    {
        $expected = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->role === ConnectionRole::MediaServer) {
                $expected[] = ['type' => $descriptor->type, 'label' => $descriptor->label, 'logo' => $descriptor->logo, 'incrementalWalk' => $descriptor->incrementalWalk];
            }
        }

        self::assertSame($expected, MediaServerTypes::forBrowser());
        self::assertGreaterThanOrEqual(3, count($expected), 'The catalog was read.');
    }

    public function testTodaysMediaServers(): void
    {
        self::assertSame([
            ['type' => 'plex', 'label' => 'Plex', 'logo' => 'plex', 'incrementalWalk' => false],
            ['type' => 'jellyfin', 'label' => 'Jellyfin', 'logo' => 'jellyfin', 'incrementalWalk' => true],
            ['type' => 'emby', 'label' => 'Emby', 'logo' => 'emby', 'incrementalWalk' => true],
        ], MediaServerTypes::forBrowser());
    }

    /** `app/service-icons` reads the list from this key, so the layout renders it on every page. */
    public function testTheLayoutRendersTheListOnTheBootstrap(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('layout.php', ['contentHtml' => '', 'csrfToken' => 'view-test-token']);

        preg_match('/window\.mediaUiBootstrap\.mediaServers = (.*);/', $html, $match);
        self::assertSame(MediaServerTypes::forBrowser(), json_decode($match[1] ?? 'null', true, flags: JSON_THROW_ON_ERROR));
    }
}
