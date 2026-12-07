<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MetadataSourcesLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Presenters/MetadataSourcesLine.php
 *
 * The band's Metadata line names every source the title's details came from in the stored order,
 * a media manager's upstream beside it, each with its count in its tooltip and its page as its link.
 */
#[CoversClass(MetadataSourcesLine::class)]
final class MetadataSourcesLineTest extends TestCase
{
    public function testNoStoredSourceNamesNothing(): void
    {
        self::assertSame([], MetadataSourcesLine::names([], []));
    }

    /** Each source keeps its stored place, and a manager's upstream with a place of its own keeps that place. */
    public function testTheNamesFollowTheStoredOrder(): void
    {
        $names = MetadataSourcesLine::names(['plex' => 9, 'radarr' => 6, 'nfo' => 2, 'themoviedb' => 1, 'mediainfo' => 1], ['radarr' => 'http://radarr/movie/1', 'plex' => 'http://plex/1', 'themoviedb' => 'https://www.themoviedb.org/movie/1']);

        self::assertSame(['Plex', 'Radarr', 'NFO Files', 'TMDB', 'File Tags'], array_column($names, 'name'));
        self::assertSame(['http://plex/1', 'http://radarr/movie/1', '', 'https://www.themoviedb.org/movie/1', ''], array_column($names, 'url'));
        self::assertSame('Plex gave 9 of this title\'s details.', $names[0]['tooltip']);
        self::assertSame('NFO Files gave 2 of this title\'s details.', $names[2]['tooltip']);
        self::assertSame('TMDB gave 1 of this title\'s details. Radarr\'s details come from TMDB.', $names[3]['tooltip']);
    }

    /** A manager's upstream that won no field of its own follows the manager, and TheTVDB always links to its site. */
    public function testAManagersUpstreamFollowsItWhereItHasNoPlaceOfItsOwn(): void
    {
        $names = MetadataSourcesLine::names(['sonarr' => 12, 'plex' => 3], []);

        self::assertSame(['Sonarr', 'TheTVDB', 'Plex'], array_column($names, 'name'));
        self::assertSame('Sonarr\'s details come from TheTVDB.', $names[1]['tooltip']);
        self::assertSame('https://thetvdb.com', rtrim($names[1]['url'], '/'));

        $album = MetadataSourcesLine::names(['lidarr' => 5], ['musicbrainz' => 'https://musicbrainz.org/release-group/x']);
        self::assertSame([['Lidarr', ''], ['MusicBrainz', 'https://musicbrainz.org/release-group/x']], array_map(static fn(array $name): array => [$name['name'], $name['url']], $album));
    }

    /** A media server names no upstream, because which source it used cannot be known. */
    public function testAMediaServerNamesNoUpstream(): void
    {
        self::assertSame(['Plex', 'Jellyfin'], array_column(MetadataSourcesLine::names(['plex' => 4, 'jellyfin' => 1], []), 'name'));
    }

    /** The names join with commas and "and", a comma after each name but the last of three or more. */
    public function testTheNamesJoinWithCommasAndAnd(): void
    {
        $sentence = static function (int $count): string {
            $words = [];
            for ($index = 0; $index < $count; $index++) {
                $joiners = MetadataSourcesLine::joiners($index, $count);
                $words[] = $joiners['before'] . 'N' . ($index + 1) . $joiners['after'];
            }

            return implode(' ', $words);
        };

        self::assertSame('N1', $sentence(1));
        self::assertSame('N1 and N2', $sentence(2));
        self::assertSame('N1, N2, and N3', $sentence(3));
        self::assertSame('N1, N2, N3, N4, and N5', $sentence(5));
    }

    /** The parts lead with "Metadata from", link a name that has a page, and keep each name in a part of its own. */
    public function testThePartsLeadWithMetadataFromAndLinkANameThatHasAPage(): void
    {
        $html = MetadataSourcesLine::partsHtml([
            ['key' => 'sonarr', 'name' => 'Sonarr', 'url' => 'http://sonarr.test/series/1', 'tooltip' => "Sonarr gave 4 of this title's details."],
            ['key' => 'nfo', 'name' => 'NFO Files', 'url' => '', 'tooltip' => "NFO Files gave 1 of this title's details."],
        ]);

        self::assertSame(2, substr_count($html, '<span class="media-detail__metadata-part">'));
        self::assertStringStartsWith('<span class="media-detail__metadata-part"><span class="media-detail__metadata-word" data-tooltip="', $html);
        self::assertStringContainsString('href="http://sonarr.test/series/1"', $html);
        self::assertStringContainsString('and <span class="media-detail__metadata-name" data-tooltip="NFO Files gave 1 of this title&#039;s details."><bdi>NFO Files</bdi></span></span>', $html);
        self::assertSame('Metadata from Sonarr and NFO Files', strip_tags($html));
        self::assertSame('', MetadataSourcesLine::partsHtml([]));
    }
}
