<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\MetadataProvider\Models\EpisodeOrderSource;

/**
 * The one rule that names the provider whose stored order Tabularr numbers a series by, TMDB's or
 * TheTVDB's, so the groups of Episode Matching, the Used By column, the next episode, and every other
 * read that speaks of the order Tabularr numbers a series by take the same row. See
 * docs/METADATA_PROVIDERS.md "Episode orders".
 *
 * Each provider stores a series' episodes in the order {@see \App\MetadataProvider\EpisodeOrderChain}
 * resolves for it. TheTVDB's row numbers the series when it holds episodes and one of these holds,
 * and TMDB's row numbers it otherwise:
 *
 * - TMDB's row holds no episodes, or there is none.
 * - A person chose one of TheTVDB's orders for the series and none of TMDB's.
 * - The order came from the media manager, as TheTVDB's row says, or as TMDB's row says while
 *   TheTVDB's row holds the same kind of order, and TMDB's order came from neither a person nor a
 *   media server's TMDB episode group, because Sonarr numbers the files in TheTVDB's order of that
 *   kind.
 *
 * Both rows are the ones {@see MetadataProviderWinningRow::episodesFirstRowIdSql()} picks, and the
 * rule reads `episode_order_source`, which a fetch writes. TMDB's row counts for Sonarr's source too,
 * because a TheTVDB row fetched before its source was recorded says `default` until TheTVDB is
 * fetched again, which can be months away, and the kinds must match, so TheTVDB's row holds the
 * order Sonarr numbers the files in.
 */
final class MetadataProviderNumberingRow
{
    /**
     * Whether Tabularr numbers the series by TheTVDB's row `$tvdb` rather than by TMDB's row `$tmdb`,
     * as 1 or 0 and never NULL. Both are aliases of `metadataprovider_titles` rows that a LEFT JOIN
     * may leave NULL, and neither is a value.
     */
    public static function byTvdbSql(string $tmdb, string $tvdb): string
    {
        $user = "'" . EpisodeOrderSource::User->value . "'";
        $manager = "'" . EpisodeOrderSource::MediaManager->value . "'";
        $server = "'" . EpisodeOrderSource::MediaServer->value . "'";
        $tmdbSource = 'COALESCE(' . $tmdb . ".episode_order_source, '')";
        $tvdbSource = 'COALESCE(' . $tvdb . ".episode_order_source, '')";

        return '(COALESCE(' . $tvdb . '.episodes_fetched, 0) = 1 AND (COALESCE(' . $tmdb . '.episodes_fetched, 0) = 0'
            . ' OR (' . $tvdbSource . ' = ' . $user . ' AND ' . $tmdbSource . ' <> ' . $user . ')'
            . ' OR ((' . $tvdbSource . ' = ' . $manager . ' OR (' . $tmdbSource . ' = ' . $manager
            . ' AND COALESCE(' . $tvdb . ".episode_order, '') = COALESCE(" . $tmdb . ".episode_order, '')))"
            . ' AND ' . $tmdbSource . ' NOT IN (' . $user . ', ' . $server . '))))';
    }
}
