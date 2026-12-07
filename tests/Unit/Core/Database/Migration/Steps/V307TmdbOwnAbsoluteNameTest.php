<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\Core\Database\Migration\Steps\V307TmdbOwnAbsoluteName;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V307 names Tabularr's own TMDB Absolute order Absolute from Aired wherever the database names
 * it, and leaves a TMDB group named Absolute and TheTVDB's own Absolute as they are.
 */
final class V307TmdbOwnAbsoluteNameTest extends LibraryMutationDatabaseTest
{
    public function testTheOwnAbsoluteOrderTakesItsNewNameAndAGroupKeepsItsOwn(): void
    {
        $now = "'2026-12-06 00:00:00'";
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, members_json, fetched_at, created_at, updated_at) VALUES
            (1, 5, 'themoviedb', 'absolute', '', 'Absolute', '{}', '[]', {$now}, {$now}, {$now}),
            (1, 5, 'themoviedb', 'absolute', 'g1', 'Absolute', '{}', '[]', {$now}, {$now}, {$now}),
            (1, 5, 'themoviedb', 'aired', '', 'Aired', '{}', '[]', {$now}, {$now}, {$now}),
            (1, 6, 'thetvdb', 'absolute', '', 'Absolute', '{}', '[]', {$now}, {$now}, {$now})");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episode_order, episode_order_name, episode_order_request, created_at, updated_at) VALUES
            (1, 5, 'themoviedb', '10', 'search', 'absolute', 'Absolute', 'order:absolute', {$now}, {$now}),
            (2, 5, 'themoviedb', '20', 'search', 'absolute', 'Absolute', 'id:g1', {$now}, {$now}),
            (3, 6, 'thetvdb', '30', 'search', 'absolute', 'Absolute', NULL, {$now}, {$now})");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order, episode_order_group, episode_order_name) VALUES
            (1, 'themoviedb', 'absolute', NULL, 'Absolute'),
            (2, 'themoviedb', 'absolute', 'g1', 'Absolute')");

        $step = new V307TmdbOwnAbsoluteName();
        self::assertSame([307, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }

        self::assertSame(
            ['Absolute from Aired', 'Absolute', 'Aired', 'Absolute'],
            array_column($this->rows('SELECT name FROM metadataprovider_episode_orders ORDER BY rowid'), 'name'),
            'Only the TMDB order with no group id is Tabularr\'s own.',
        );
        self::assertSame(
            ['Absolute from Aired', 'Absolute', 'Absolute'],
            array_column($this->rows('SELECT episode_order_name FROM metadataprovider_titles ORDER BY media_title_id'), 'episode_order_name'),
            'A series fetched in a group asked for by its id keeps the group\'s name.',
        );
        self::assertSame(
            ['Absolute from Aired', 'Absolute'],
            array_column($this->rows('SELECT episode_order_name FROM metadataprovider_title_choices ORDER BY media_title_id'), 'episode_order_name'),
        );
    }

    /** The step writes the name the TMDB adapter gives the order, so a later fetch leaves the row as the step wrote it. */
    public function testTheStepsNameIsTheAdapters(): void
    {
        self::assertSame(TmdbEpisodeMapper::OWN_ABSOLUTE_NAME, V307TmdbOwnAbsoluteName::NEW_NAME);
    }
}
