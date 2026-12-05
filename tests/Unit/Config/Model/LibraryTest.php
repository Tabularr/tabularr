<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see Library::toConfigArray} and {@see LibraryPath::toConfigArray}. The
 * boundary that writes a normalized model back into the config.json shape. Every typed
 * field must land on its own snake_case key, and a Library must recurse into each of its
 * paths in order.
 */
final class LibraryTest extends TestCase
{
    public function testLibraryPathToConfigArrayMapsEachField(): void
    {
        $path = new LibraryPath(
            path: '/media/movies',
            mediaType: 'movie',
            titleDepth: 2,
            connectionId: 'radarr-main',
            inotifyEnabled: true,
        );

        self::assertSame([
            'path'              => '/media/movies',
            'media_type'        => 'movie',
            'title_depth'       => 2,
            'episode_notations' => 'strict',
            'connection_id'     => 'radarr-main',
            'inotify_enabled'   => true,
            // Defaults to empty, which is None.
            'media_servers'     => [],
            // Defaults to false, so a config written before the key existed keeps meaning
            // read and write.
            'read_only'         => false,
            'title_folder_exceptions' => [],
            'episode_order'     => '',
            'read_nfo' => false,
            'metadata_source' => '',
            'provider_language' => '',
            'certification_country' => '',
            'use_original_title' => null,
        ], $path->toConfigArray());
    }

    /** A key no table column holds has to be named, or a save from the tables resets it on every path. */
    public function testEveryPathKeyIsEitherAColumnOrConfigOnly(): void
    {
        $keys = array_keys((new LibraryPath('/media/tv', 'series', 1, null, false))->toConfigArray());

        self::assertSame(['path', 'media_type', 'title_depth', 'connection_id', 'media_servers'], array_values(array_diff($keys, LibraryPath::CONFIG_ONLY_KEYS)));
        self::assertSame([], array_diff(LibraryPath::CONFIG_ONLY_KEYS, $keys));
    }

    public function testLibraryPathPreservesANullConnectionId(): void
    {
        $path = new LibraryPath('/media/tv', 'series', 1, null, false);

        $array = $path->toConfigArray();
        self::assertNull($array['connection_id']);
        self::assertFalse($array['inotify_enabled']);
    }

    public function testLibraryToConfigArrayMapsScalarsAndRecursesIntoPathsInOrder(): void
    {
        $library = new Library(
            id: 'films',
            name: 'Films',
            description: 'Feature films',
            paths: [
                new LibraryPath('/a', 'movie', 1, null, false),
                new LibraryPath('/b', 'movie', 3, 'radarr', true),
            ],
        );

        self::assertSame([
            'id'          => 'films',
            'name'        => 'Films',
            'description' => 'Feature films',
            // A library built without a kind is a library, and the key is always written.
            'kind'        => 'library',
            // A library built without a default view follows the person's own view.
            'default_view' => 'last_used',
            'paths'       => [
                ['path' => '/a', 'media_type' => 'movie', 'title_depth' => 1, 'episode_notations' => 'strict', 'connection_id' => null, 'inotify_enabled' => false, 'media_servers' => [], 'read_only' => false, 'title_folder_exceptions' => [], 'episode_order' => '', 'read_nfo' => false, 'metadata_source' => '', 'provider_language' => '', 'certification_country' => '', 'use_original_title' => null],
                ['path' => '/b', 'media_type' => 'movie', 'title_depth' => 3, 'episode_notations' => 'strict', 'connection_id' => 'radarr', 'inotify_enabled' => true, 'media_servers' => [], 'read_only' => false, 'title_folder_exceptions' => [], 'episode_order' => '', 'read_nfo' => false, 'metadata_source' => '', 'provider_language' => '', 'certification_country' => '', 'use_original_title' => null],
            ],
        ], $library->toConfigArray());
    }

    public function testAWorkFolderWritesItsKind(): void
    {
        $workFolder = new Library('downloads', 'Downloads', '', [new LibraryPath('/dl', 'unknown', 1, null, false)], LibraryKind::WorkFolder);

        self::assertSame('work_folder', $workFolder->toConfigArray()['kind']);
        self::assertTrue($workFolder->isWorkFolder());
        self::assertFalse((new Library('films', 'Films', '', []))->isWorkFolder());
    }

    public function testLibraryWithNoPathsEmitsAnEmptyPathsList(): void
    {
        $library = new Library('empty', 'Empty', '', []);

        self::assertSame([], $library->toConfigArray()['paths']);
    }

    public function testOnlyAPathWithAMediaTypeReadsItsNfoFiles(): void
    {
        self::assertTrue(new LibraryPath('/a', 'movie', 1, null, false, readNfo: true)->readsNfo());
        self::assertTrue(new LibraryPath('/a', 'series', 1, null, false, readNfo: true)->readsNfo());
        self::assertTrue(new LibraryPath('/a', 'music', 1, null, false, readNfo: true)->readsNfo());
        self::assertFalse(new LibraryPath('/a', 'unknown', 1, null, false, readNfo: true)->readsNfo());
        self::assertFalse(new LibraryPath('/a', 'movie', 1, null, false)->readsNfo());
    }

    public function testALibraryWritesTheViewItNames(): void
    {
        $library = new Library('films', 'Films', '', [], defaultView: LibraryDefaultView::Flat);

        self::assertSame('flat', $library->toConfigArray()['default_view']);
    }

    /** No table column holds a library's default view, so a save from the tables has to carry it over. */
    public function testEveryLibraryKeyIsEitherAColumnOrConfigOnly(): void
    {
        $keys = array_keys((new Library('films', 'Films', '', []))->toConfigArray());

        self::assertSame(['id', 'name', 'description', 'kind', 'paths'], array_values(array_diff($keys, Library::CONFIG_ONLY_KEYS)));
        self::assertSame(['default_view'], Library::CONFIG_ONLY_KEYS);
    }
}
