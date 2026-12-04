<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;

/**
 * Two titles whose sources are split between connections that are off and connections that are on,
 * for the tests that hold a read to the connections in use.
 *
 * Title 1 is held by TMDB connection 3, Sonarr connection 2, and Plex connection 6, which are all
 * off. Title 2 is held by TMDB connection 5 and Sonarr connection 7, which are on. Each source gives
 * the title a value that names the connection it came from, so a read that reaches a connection that
 * is off shows a value with "Off" in it. Only the connections that are off hold a tagline, a Facebook
 * link, a certification, a Plex studio, or a writer credit, so a column that only those fill reads
 * as empty once the connections that are off are passed over.
 */
trait ConnectionsInUseFixture
{
    private function seedConnectionsInUse(): void
    {
        $now = '2026-11-30 00:00:00';
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES
            (2, 'sonarr-2', 'Off Sonarr', 'sonarr', 0), (3, 'tmdb-3', 'Off TMDB', 'themoviedb', 0), (5, 'tmdb-5', 'TMDB', 'themoviedb', 1),
            (6, 'plex-6', 'Off Plex', 'plex', 0), (7, 'sonarr-7', 'Sonarr', 'sonarr', 1)");
        foreach ([1, 2] as $title) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/T{$title}', 'series', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, tagline, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '1', 'source_id', 'Off TMDB Title', 'Off tagline', '{$now}', '{$now}', '{$now}'),
                   (2, 5, 'themoviedb', '2', 'source_id', 'TMDB Title', NULL, '{$now}', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, studio, certification, created_at, updated_at)
            VALUES (1, 2, 'sonarr', 'Off Sonarr Title', 'Off Studio', 'TV-MA', '{$now}', '{$now}'),
                   (2, 7, 'sonarr', 'Sonarr Title', 'Studio', NULL, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, studio, created_at, updated_at)
            VALUES (1, 6, 'plex', '61', 'series', 'Off Plex Studio', '{$now}', '{$now}')");
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Off Actor', '{$now}', '{$now}'), (2, 'Actor', '{$now}', '{$now}'), (3, 'Off Writer', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
            VALUES (1, 1, 'actor', 0, '{$now}', '{$now}', 3), (1, 3, 'writer', 0, '{$now}', '{$now}', 3), (2, 2, 'actor', 0, '{$now}', '{$now}', 5)");
        $names = new TitleNameRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($names->replaceNames(1, 2, [new TitleName(TitleNameKind::Alternate, 'Off Sonarr Name')])->isSuccess());
        self::assertTrue($names->replaceNames(2, 7, [new TitleName(TitleNameKind::Alternate, 'Sonarr Name')])->isSuccess());
        self::assertTrue($names->replaceNames(1, 3, [new TitleName(TitleNameKind::Alternate, 'Off TMDB Name')])->isSuccess());
        self::assertTrue($names->replaceNames(2, 5, [new TitleName(TitleNameKind::Alternate, 'TMDB Name')])->isSuccess());
        $details = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($details->replace(1, 3, new MetadataProviderTitleDetails(links: [LinkSite::Facebook->value => 'https://www.facebook.com/off']))->isSuccess());
    }
}
