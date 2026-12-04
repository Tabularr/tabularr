<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries\Location;

use App\Library\Libraries\Location\MediaLocationConfigRewrite;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationSettingChange;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class MediaLocationConfigRewriteTest extends TestCase
{
    use AssertsResults;

    public function testMovesLibraryPathsAndGlobalFoldersUnderTheOldLocationOnly(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'global_config' => ['trash_dir' => '/srv/library/media/Trash', 'temp_dir' => '/var/tmp', 'db_dir' => '', 'development_mode' => true],
            'libraries' => [
                ['id' => 'music', 'paths' => [['path' => '/srv/library/media/Music', 'media_type' => 'music'], ['path' => '/srv/other', 'media_type' => 'music']]],
                ['id' => 'sibling', 'paths' => [['path' => '/srv/library/media2/Videos', 'media_type' => 'movie']]],
            ],
            'connections' => [],
        ], $this->move('/srv/library/media', 'Z:'));

        self::assertSame(['Z:/Music'], $changes->movedLibraryPaths);
        self::assertSame(
            [['Z:/Music', '/srv/other'], ['/srv/library/media2/Videos']],
            array_map(static fn(mixed $library): mixed => array_column(self::arrayAt($library, 'paths'), 'path'), self::arrayAt($changes->document, 'libraries')),
        );
        self::assertSame(['trash_dir' => 'Z:/Trash', 'temp_dir' => '/var/tmp', 'db_dir' => '', 'development_mode' => true], self::at($changes->document, 'global_config'));
        self::assertSame(['The setting trash_dir moves to Z:/Trash.'], $changes->sentences());
    }

    public function testABoundConnectionWithNoMappingGainsOneAndAnUnboundOneIsLeftAlone(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'libraries' => [['id' => 'anime', 'paths' => [[
                'path' => '/srv/library/media/Series/ANIME',
                'media_type' => 'series',
                'connection_id' => 'sonarr_main',
                'media_servers' => ['plex_main', 'emby_main'],
            ]]]],
            'connections' => [
                'sonarr_main' => ['name' => 'Sonarr Main', 'type' => 'sonarr', 'enabled' => true],
                'plex_main' => ['name' => 'Plex Main', 'type' => 'plex', 'enabled' => true, 'path_mappings' => []],
                'emby_main' => ['name' => 'Emby', 'type' => 'emby', 'enabled' => false],
                'tdarr_main' => ['name' => 'Tdarr Main', 'type' => 'tdarr', 'enabled' => true],
            ],
        ], $this->move('/srv/library/media', 'Z:'));

        $connections = self::at($changes->document, 'connections');
        self::assertSame([['remote' => '/srv/library/media', 'local' => 'Z:']], self::at($connections, 'sonarr_main', 'path_mappings'));
        self::assertSame([['remote' => '/srv/library/media', 'local' => 'Z:']], self::at($connections, 'plex_main', 'path_mappings'));
        self::assertSame([['remote' => '/srv/library/media', 'local' => 'Z:']], self::at($connections, 'emby_main', 'path_mappings'));
        $tdarr = self::at($connections, 'tdarr_main');
        self::assertIsArray($tdarr);
        self::assertArrayNotHasKey('path_mappings', $tdarr);
        self::assertSame([
            'Sonarr Main gains a path mapping from /srv/library/media to Z:.',
            'Plex Main gains a path mapping from /srv/library/media to Z:.',
            'Emby gains a path mapping from /srv/library/media to Z:.',
        ], $changes->sentences());
        self::assertSame(['Emby'], $changes->disabledConnections);
    }

    public function testMovingBackDropsTheMappingThatNowTranslatesNothing(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'libraries' => [['id' => 'anime', 'paths' => [['path' => 'Z:/Series/ANIME', 'media_type' => 'series', 'connection_id' => 'sonarr_main']]]],
            'connections' => ['sonarr_main' => ['name' => 'Sonarr Main', 'path_mappings' => [
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/downloads', 'local' => 'X:'],
            ]]],
        ], $this->move('Z:', '/srv/library/media'));

        self::assertSame([['remote' => '/srv/library/downloads', 'local' => 'X:']], self::at($changes->document, 'connections', 'sonarr_main', 'path_mappings'));
        self::assertSame(['Sonarr Main drops its path mapping from /srv/library/media, which now translates nothing.'], $changes->sentences());
    }

    public function testAMappingWhoseLocalSideMovesFollowsIt(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'libraries' => [],
            'connections' => ['radarr_main' => ['name' => 'Radarr Main', 'path_mappings' => [
                ['remote' => '/data/movies', 'local' => '/mnt/old/Movies'],
                ['remote' => '/data/other', 'local' => '/mnt/older'],
            ]]],
        ], $this->move('/mnt/old', '/srv/new'));

        self::assertSame([
            ['remote' => '/data/movies', 'local' => '/srv/new/Movies'],
            ['remote' => '/data/other', 'local' => '/mnt/older'],
        ], self::at($changes->document, 'connections', 'radarr_main', 'path_mappings'));
        self::assertSame(['Radarr Main maps /data/movies to /srv/new/Movies instead of /mnt/old/Movies.'], $changes->sentences());
    }

    public function testAMappingAboveTheOldLocationGivesTheServiceSpellingOfIt(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'libraries' => [['id' => 'tv', 'paths' => [['path' => '/media/library/TV', 'media_type' => 'series', 'connection_id' => 'sonarr_main']]]],
            'connections' => ['sonarr_main' => ['name' => 'Sonarr Main', 'path_mappings' => [
                ['remote' => '/data', 'local' => '/media'],
                ['remote' => '/tv', 'local' => '/media/library/TV/Kids/Deep'],
            ]]],
        ], $this->move('/media/library', '/mnt/library'));

        self::assertSame([
            ['remote' => '/data', 'local' => '/media'],
            ['remote' => '/tv', 'local' => '/mnt/library/TV/Kids/Deep'],
            ['remote' => '/data/library', 'local' => '/mnt/library'],
        ], self::at($changes->document, 'connections', 'sonarr_main', 'path_mappings'));
    }

    public function testADisplayMountThatNowReadsItselfIsRemovedAndAnotherFollows(): void
    {
        $changes = MediaLocationConfigRewrite::apply([
            'libraries' => [],
            'path_mappings' => [
                'client_mounts' => ['Z:' => '/srv/library/media', 'V:' => '/srv/library/media/Videos', 'X:' => '/srv/library/downloads'],
                'client_filesystem' => 'windows',
            ],
        ], $this->move('/srv/library/media', 'z:'));

        self::assertSame([
            'client_mounts' => ['V:' => 'z:/Videos', 'X:' => '/srv/library/downloads'],
            'client_filesystem' => 'windows',
        ], self::at($changes->document, 'path_mappings'));
        self::assertSame([
            'The display mount Z: is removed, because stored paths already read z:.',
            'The display mount V: now shows z:/Videos.',
        ], $changes->sentences());
    }

    public function testADocumentWithNothingUnderTheOldLocationIsUnchanged(): void
    {
        $document = [
            'global_config' => ['trash_dir' => '/srv/trash'],
            'libraries' => [['id' => 'tv', 'paths' => [['path' => '/srv/tv', 'media_type' => 'series', 'connection_id' => 'sonarr_main']]]],
            'connections' => ['sonarr_main' => ['name' => 'Sonarr Main', 'path_mappings' => [['remote' => '/tv', 'local' => '/srv/tv']]]],
            'path_mappings' => ['client_mounts' => ['Z:' => '/srv']],
        ];

        $changes = MediaLocationConfigRewrite::apply($document, $this->move('/srv/library/media', 'Z:'));

        self::assertSame($document, $changes->document);
        self::assertSame([[], []], [$changes->movedLibraryPaths, $changes->sentences()]);
    }

    /** A token binds no library path, so its mappings follow the move and gain none. */
    public function testATokensMappingsMoveTheirLocalSidesOnly(): void
    {
        $mappings = [
            ['remote' => '/data/music', 'local' => '/srv/library/media/Music'],
            ['remote' => 'Z:', 'local' => '/srv/library/media'],
            ['remote' => '/data/other', 'local' => '/srv/other'],
        ];

        [$after, $changes] = MediaLocationConfigRewrite::moveTokenMappings($mappings, $this->move('/srv/library/media', 'Z:'), 'The API token Servarr');

        self::assertSame([['remote' => '/data/music', 'local' => 'Z:/Music'], ['remote' => '/data/other', 'local' => '/srv/other']], $after);
        self::assertSame([
            'The API token Servarr maps /data/music to Z:/Music instead of /srv/library/media/Music.',
            'The API token Servarr drops its path mapping from Z:, which now translates nothing.',
        ], array_map(static fn(MediaLocationSettingChange $change): string => $change->sentence(), $changes));
    }

    private function move(string $old, string $new): MediaLocationMove
    {
        return self::assertSucceeded(MediaLocationMove::fromInput($old, $new));
    }

    /** The value at a key path, asserting every level on the way is an array that has the key. */
    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<mixed> */
    private static function arrayAt(mixed $value, int|string ...$keys): array
    {
        $found = self::at($value, ...$keys);
        self::assertIsArray($found);

        return $found;
    }
}
