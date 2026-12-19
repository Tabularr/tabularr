<?php

declare(strict_types=1);

/**
 * The invented library every preview is drawn over, as rows of the app's own tables.
 *
 * Every title, artist, person, and file name here is made up. `PresetSite\Preview\LibrarySeeder`
 * writes it into a database of the app's current schema. A key with no other meaning is a column
 * of the row's table, so a column the app gains is a key here and no code.
 *
 * A date is an age in days, resolved when the library is built, so Recently Added always draws.
 * `days` is the file's modification and `seen` the day the app found it. Sizes are in gigabytes
 * and lengths in minutes. `PreviewLibraryCoverageTest` holds the library to every shipped
 * template.
 */

$hd     = ['width' => 1920, 'height' => 1080, 'bit_depth' => 8, 'frame_rate' => 23.976, 'transfer_characteristics' => 'BT.709', 'colour_primaries' => 'BT.709', 'matrix_coefficients' => 'BT.709', 'colour_range' => 'Limited'];
$sd     = ['width' => 720, 'height' => 480, 'bit_depth' => 8, 'frame_rate' => 29.97, 'transfer_characteristics' => 'BT.601', 'colour_primaries' => 'BT.601 NTSC', 'matrix_coefficients' => 'BT.601'];
$uhd    = ['width' => 3840, 'height' => 2160, 'bit_depth' => 10, 'frame_rate' => 23.976, 'transfer_characteristics' => 'PQ', 'colour_primaries' => 'BT.2020', 'matrix_coefficients' => 'BT.2020 non-constant', 'colour_range' => 'Limited'];
$x264   = ['format' => 'AVC', 'codec_id' => 'V_MPEG4/ISO/AVC', 'format_profile' => 'High', 'encoded_library_name' => 'x264', 'encoded_library_version' => 'core 164 r3108'];
$x265   = ['format' => 'HEVC', 'codec_id' => 'V_MPEGH/ISO/HEVC', 'format_profile' => 'Main 10', 'encoded_library_name' => 'x265', 'encoded_library_version' => '3.5+1'];
$ac3    = ['format' => 'AC-3', 'codec_id' => 'A_AC3', 'format_commercial_if_any' => 'Dolby Digital', 'channels' => 6, 'channel_layout' => 'L R C LFE Ls Rs', 'bit_rate' => 640_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy'];
$eac3   = ['format' => 'E-AC-3', 'codec_id' => 'A_EAC3', 'format_commercial_if_any' => 'Dolby Digital Plus'] + $ac3;
$ddpa   = ['format' => 'E-AC-3', 'codec_id' => 'A_EAC3', 'format_commercial_if_any' => 'Dolby Digital Plus with Dolby Atmos', 'format_additional_features' => 'JOC', 'bit_rate' => 768_000] + $ac3;
$truehd = ['format' => 'MLP FBA', 'codec_id' => 'A_TRUEHD', 'format_commercial_if_any' => 'Dolby TrueHD with Dolby Atmos', 'format_additional_features' => '16-ch', 'channels' => 8, 'channel_layout' => 'L R C LFE Ls Rs Lb Rb', 'bit_rate' => 4_120_000, 'sampling_rate' => 48_000, 'bit_depth' => 24, 'compression_mode' => 'Lossless'];
$dtshd  = ['format' => 'DTS', 'codec_id' => 'A_DTS', 'format_commercial_if_any' => 'DTS-HD Master Audio', 'format_additional_features' => 'XLL', 'channels' => 6, 'channel_layout' => 'C L R Ls Rs LFE', 'bit_rate' => 3_010_000, 'sampling_rate' => 48_000, 'bit_depth' => 24, 'compression_mode' => 'Lossless'];
$dtsx   = ['format_commercial_if_any' => 'DTS-HD Master Audio with DTS:X', 'format_additional_features' => 'XLL X', 'channels' => 8] + $dtshd;
$dts    = ['format' => 'DTS', 'codec_id' => 'A_DTS', 'format_commercial_if_any' => null, 'channels' => 6, 'channel_layout' => 'C L R Ls Rs LFE', 'bit_rate' => 1_509_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy'];
$aac    = ['format' => 'AAC', 'codec_id' => 'A_AAC-2', 'format_additional_features' => 'LC', 'channels' => 2, 'channel_layout' => 'L R', 'bit_rate' => 192_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy'];
$mp3    = ['format' => 'MPEG Audio', 'format_commercial_if_any' => 'MP3', 'format_profile' => 'Layer 3', 'channels' => 2, 'bit_rate' => 320_000, 'sampling_rate' => 44_100, 'compression_mode' => 'Lossy'];
$flac   = ['format' => 'FLAC', 'channels' => 2, 'channel_layout' => 'L R', 'bit_rate' => 912_000, 'sampling_rate' => 44_100, 'bit_depth' => 16, 'compression_mode' => 'Lossless'];
$on     = ['default' => 1, 'forced' => 0];
$off    = ['default' => 0, 'forced' => 0];
$forced = ['default' => 0, 'forced' => 1];
$en     = ['language' => 'en'];
$srt    = ['format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8'];
$pgs    = ['format' => 'PGS', 'codec_id' => 'S_HDMV/PGS'];
$ass    = ['format' => 'ASS', 'codec_id' => 'S_TEXT/ASS'];

return [
    'titles' => [
        'salt' => [
            'kind' => 'movie', 'title_tags' => ['Keep', 'Rewatch'], 'title' => 'The Salt Meridian', 'release_year' => 2021, 'added' => 400, 'tmdb_id' => 900101, 'imdb_id' => 'tt9001001', 'tvdb_id' => 800101,
            'details' => ['release_date' => '2021-10-08', 'original_language' => 'English', 'status' => 'released', 'duration' => 8040, 'certification' => 'PG-13', 'genres' => ['Drama', 'Adventure'], 'studio' => 'Kestrel Row',
                'countries_json' => '["US","GB"]', 'collection' => 'The Meridian Collection', 'original_title' => 'The Salt Meridian', 'tagline' => 'Every chart ends somewhere.', 'summary' => 'A cartographer sails the last unmapped line of salt flats to find her missing brother.', 'rating_imdb' => 7.8, 'rating_tmdb' => 7.6, 'rating_rt_critic' => 88, 'rating_rt_audience' => 81, 'rating_metacritic' => 74],
            'people' => ['director' => 'Ida Vantreese', 'writer' => 'Osric Dell', 'actor' => 'Marlow Quint', 'producer' => 'Wen Harrow'],
            'radarr' => ['quality_profile' => 'Ultra-HD', 'monitored' => 1, 'status' => 'released', 'year' => 2021, 'release_date' => '2021-10-08', 'home_release_date' => '2022-01-18', 'certification' => 'PG-13', 'original_language' => 'English', 'metadata_language' => 'English', 'tags' => ['kept', 'family'], 'added' => 400, 'rating_imdb' => 7.8],
            'themoviedb' => ['year' => 2021, 'release_date' => '2021-10-08', 'original_language' => 'English', 'origin_countries' => ['US', 'GB'], 'spoken_languages' => ['English'], 'status' => 'Released', 'certification' => 'PG-13', 'genres' => ['Drama', 'Adventure'], 'rating_tmdb' => 7.6],
            'thetvdb' => ['year' => 2021, 'release_date' => '2021-10-08', 'original_language' => 'English', 'origin_countries' => ['US']],
            'plex' => ['library' => 'Movies', 'year' => 2021, 'content_rating' => 'PG-13', 'studio' => 'Kestrel Row', 'genres' => ['Drama', 'Adventure'], 'labels' => ['Movie night'], 'collections' => ['Sea stories'], 'rating_audience' => 8.1, 'has_trailer' => 1, 'originally_available_at' => '2021-10-08', 'added' => 400],
            'jellyfin' => ['library' => 'Movies', 'year' => 2021, 'content_rating' => 'PG-13', 'studio' => 'Kestrel Row', 'genres' => ['Drama'], 'collections' => ['Sea stories'], 'rating_audience' => 7.9, 'originally_available_at' => '2021-10-08'],
            'emby' => ['library' => 'Movies', 'year' => 2021, 'content_rating' => 'PG-13', 'studio' => 'Kestrel Row', 'genres' => ['Drama'], 'collections' => ['Sea stories'], 'rating_audience' => 7.9, 'originally_available_at' => '2021-10-08'],
        ],
        'lanterns' => [
            'kind' => 'movie', 'title' => 'Lanterns over Oslen', 'release_year' => 2018, 'added' => 900, 'tmdb_id' => 900102, 'imdb_id' => 'tt9001002',
            'details' => ['release_date' => '2018-03-02', 'original_language' => 'Danish', 'status' => 'released', 'duration' => 7080, 'certification' => 'R', 'genres' => ['Mystery', 'Thriller'], 'studio' => 'Nordlys Film',
                'original_title' => 'Lygter over Oslen', 'tagline' => 'Some lights are signals.', 'summary' => 'A ferry engineer reads a code in the harbor lamps and is drawn into an old smuggling case.', 'rating_imdb' => 6.9, 'rating_tmdb' => 6.7, 'rating_rt_critic' => 71, 'rating_rt_audience' => 64, 'rating_metacritic' => 61],
            'people' => ['director' => 'Sanne Holt', 'writer' => 'Sanne Holt', 'actor' => 'Aksel Brandt'],
            'radarr' => ['quality_profile' => 'HD-1080p', 'monitored' => 1, 'status' => 'released', 'year' => 2018, 'release_date' => '2018-03-02', 'certification' => 'R', 'original_language' => 'Danish', 'metadata_language' => 'English', 'tags' => ['subtitled'], 'added' => 900],
            'themoviedb' => ['year' => 2017, 'release_date' => '2017-11-30', 'original_language' => 'Swedish', 'origin_countries' => ['DK', 'SE'], 'spoken_languages' => ['Danish', 'Swedish'], 'status' => 'Released', 'genres' => ['Mystery'], 'id_conflict' => 1],
            'plex' => ['title' => 'Lanterns Over Oslo', 'library' => 'Movies', 'year' => 2017, 'content_rating' => 'R', 'studio' => 'Nordlys Film', 'genres' => ['Thriller'], 'rating_audience' => 6.4, 'has_trailer' => 0, 'added' => 900],
            'jellyfin' => ['library' => 'Movies', 'year' => 2018, 'matched_another_work' => 1],
        ],
        'orchard' => [
            'kind' => 'movie', 'title' => 'Paper Orchard', 'release_year' => 1974, 'added' => 2100, 'tmdb_id' => 900103, 'imdb_id' => 'tt9001003',
            'details' => ['release_date' => '1974-05-11', 'original_language' => 'Japanese', 'status' => 'released', 'duration' => 5820, 'certification' => 'G', 'genres' => ['Family', 'Fantasy'], 'studio' => 'Hoshikawa', 'rating_imdb' => 8.3, 'rating_tmdb' => 8.1, 'rating_rt_critic' => 96, 'rating_rt_audience' => 90, 'rating_metacritic' => 89],
            'people' => ['director' => 'Rin Asakura', 'writer' => 'Rin Asakura', 'actor' => 'Tomo Ishida'],
            'radarr' => ['quality_profile' => 'SD', 'monitored' => 0, 'status' => 'released', 'year' => 1974, 'certification' => 'G', 'original_language' => 'Japanese', 'added' => 2100],
            'themoviedb' => ['year' => 1974, 'original_language' => 'Japanese', 'origin_countries' => ['JP'], 'spoken_languages' => ['Japanese'], 'status' => 'Released', 'certification' => 'G'],
            'plex' => ['library' => 'Movies', 'year' => 1974, 'content_rating' => 'G', 'studio' => 'Hoshikawa', 'genres' => ['Family'], 'collections' => ['Old favorites'], 'rating_audience' => 8.8, 'has_trailer' => 0, 'added' => 2100],
        ],
        'rain' => [
            'kind' => 'movie', 'title' => 'Nine Minutes of Rain', 'release_year' => 2024, 'added' => 5, 'tmdb_id' => 900104, 'imdb_id' => 'tt9001004',
            'details' => ['release_date' => '2024-09-20', 'original_language' => 'French', 'status' => 'released', 'duration' => 6060, 'certification' => 'PG', 'genres' => ['Romance', 'Comedy'], 'studio' => 'Atelier Verne', 'rating_imdb' => 4.6, 'rating_tmdb' => 5.1, 'rating_rt_critic' => 38, 'rating_rt_audience' => 45, 'rating_metacritic' => 41],
            'people' => ['director' => 'Colette Aubry', 'writer' => 'Jules Marchand', 'actor' => 'Noor Delacroix'],
            'radarr' => ['quality_profile' => 'Ultra-HD', 'monitored' => 1, 'status' => 'released', 'year' => 2024, 'release_date' => '2024-09-20', 'home_release_date' => '2025-01-05', 'certification' => 'PG', 'original_language' => 'French', 'tags' => ['new'], 'added' => 5],
            'themoviedb' => ['year' => 2024, 'original_language' => 'French', 'origin_countries' => ['FR'], 'spoken_languages' => ['French'], 'status' => 'Released', 'certification' => 'PG', 'match_kind' => 'search', 'match_source' => null, 'match_score' => 0.91],
            'plex' => ['library' => 'Movies', 'year' => 2024, 'content_rating' => 'PG', 'studio' => 'Atelier Verne', 'genres' => ['Romance'], 'labels' => ['New'], 'rating_audience' => 5.2, 'has_trailer' => 1, 'added' => 5],
        ],
        'giants' => [
            'kind' => 'movie', 'title' => 'A Field Guide to Giants', 'release_year' => 2009, 'added' => 2300, 'tmdb_id' => 900105, 'imdb_id' => 'tt9001005',
            'details' => ['release_date' => '2009-06-12', 'original_language' => 'German', 'status' => 'released', 'duration' => 5340, 'certification' => 'PG', 'genres' => ['Documentary'], 'studio' => 'Waldrand', 'rating_imdb' => 7.4, 'rating_tmdb' => 7.2, 'rating_rt_critic' => 79, 'rating_rt_audience' => 72, 'rating_metacritic' => 70],
            'people' => ['director' => 'Klaus Ebersold', 'writer' => 'Mathilda Rau', 'actor' => 'Jonas Kehl'],
            'radarr' => ['quality_profile' => 'HD-720p', 'monitored' => 1, 'status' => 'released', 'year' => 2009, 'certification' => 'PG', 'original_language' => 'German', 'added' => 2300],
            'themoviedb' => ['year' => 2009, 'original_language' => 'German', 'origin_countries' => ['DE'], 'spoken_languages' => ['German', 'English'], 'status' => 'Released'],
            'plex' => ['library' => 'Movies', 'year' => 2009, 'content_rating' => 'PG', 'genres' => ['Documentary'], 'rating_audience' => 7.0, 'added' => 2300],
            'emby' => ['library' => 'Movies', 'year' => 2009, 'content_rating' => 'PG', 'genres' => ['Documentary'], 'rating_audience' => 7.0],
        ],
        'birds' => [
            'kind' => 'movie', 'title' => 'Harbor of Glass Birds', 'release_year' => 2023, 'added' => 60, 'tmdb_id' => 900106, 'imdb_id' => 'tt9001006',
            'details' => ['release_date' => '2023-07-14', 'original_language' => 'English', 'status' => 'released', 'duration' => 9240, 'certification' => 'PG-13', 'genres' => ['Science Fiction', 'Action'], 'studio' => 'Brightwater', 'rating_imdb' => 8.6, 'rating_tmdb' => 8.3, 'rating_rt_critic' => 93, 'rating_rt_audience' => 91, 'rating_metacritic' => 86],
            'people' => ['director' => 'Juno Arkwright', 'writer' => 'Osric Dell', 'actor' => 'Marlow Quint'],
            'radarr' => ['quality_profile' => 'Remux + WEB 2160p', 'monitored' => 1, 'status' => 'released', 'year' => 2023, 'certification' => 'PG-13', 'original_language' => 'English', 'tags' => ['kept'], 'added' => 60],
            'themoviedb' => ['year' => 2023, 'original_language' => 'English', 'origin_countries' => ['US'], 'spoken_languages' => ['English'], 'status' => 'Released', 'rating_tmdb' => 8.3],
            'jellyfin' => ['library' => 'Movies', 'year' => 2023, 'content_rating' => 'PG-13', 'rating_audience' => 8.9],
            'emby' => ['library' => 'Movies', 'year' => 2023, 'content_rating' => 'PG-13', 'rating_audience' => 8.9],
            'plex' => ['library' => 'Movies', 'year' => 2023, 'content_rating' => 'PG-13', 'studio' => 'Brightwater', 'genres' => ['Science Fiction'], 'collections' => ['Demo discs'], 'rating_audience' => 9.0, 'has_trailer' => 1, 'added' => 60],
        ],
        'tamar' => [
            'kind' => 'movie', 'title' => 'The Long Way to Tamar', 'release_year' => 1968, 'added' => 700, 'tmdb_id' => 900107, 'imdb_id' => 'tt9001007',
            'details' => ['release_date' => '1968-12-01', 'original_language' => 'English', 'status' => 'released', 'duration' => 9000, 'certification' => 'Not Rated', 'genres' => ['Western', 'History'], 'studio' => 'Kestrel Row', 'rating_imdb' => 7.1, 'rating_tmdb' => 7.0, 'rating_rt_critic' => 83, 'rating_rt_audience' => 70, 'rating_metacritic' => 77],
            'people' => ['director' => 'Walter Penhale', 'writer' => 'Ada Corrigan', 'actor' => 'Hugh Tamsin'],
            'radarr' => ['quality_profile' => 'HD-1080p', 'monitored' => 0, 'status' => 'released', 'year' => 1968, 'certification' => 'NR', 'original_language' => 'English', 'added' => 700],
            'plex' => ['library' => 'Movies', 'year' => 1968, 'content_rating' => 'NR', 'genres' => ['Western'], 'rating_audience' => 7.3, 'added' => 700],
        ],
        'weather' => [
            'kind' => 'movie', 'title' => 'Small Weather', 'release_year' => 2022, 'added' => 3, 'tmdb_id' => 900108, 'imdb_id' => 'tt9001008',
            'details' => ['release_date' => '2022-02-02', 'original_language' => 'Spanish', 'status' => 'released', 'duration' => 1320, 'certification' => 'PG', 'genres' => ['Family', 'Comedy'], 'studio' => 'Taller Brisa', 'rating_imdb' => 7.0, 'rating_tmdb' => 7.0],
            'radarr' => ['quality_profile' => 'HD-1080p', 'monitored' => 1, 'status' => 'released', 'year' => 2022, 'original_language' => 'Spanish', 'added' => 3],
        ],
        'kite' => [
            'kind' => 'movie', 'title' => 'Kite Season', 'release_year' => 2012, 'added' => 1400, 'tmdb_id' => 900109, 'imdb_id' => 'tt9001009',
            'details' => ['release_date' => '2012-08-17', 'original_language' => 'English', 'status' => 'released', 'duration' => 6300, 'certification' => 'PG', 'genres' => ['Family', 'Action'], 'studio' => 'Brightwater', 'rating_imdb' => 6.2, 'rating_tmdb' => 6.0, 'rating_metacritic' => 52],
            'radarr' => ['quality_profile' => 'Watch once', 'monitored' => 0, 'status' => 'released', 'year' => 2012, 'original_language' => 'English', 'tags' => ['family'], 'added' => 1400],
            'plex' => ['library' => 'Movies', 'year' => 2012, 'content_rating' => 'PG', 'genres' => ['Family'], 'rating_audience' => 6.0, 'added' => 1400],
        ],
        'ferry' => [
            'kind' => 'movie', 'title' => 'The Winter Ferry', 'release_year' => 2015, 'added' => 1100, 'tmdb_id' => 900110, 'imdb_id' => 'tt9001010',
            'details' => ['release_date' => '2015-01-23', 'original_language' => 'Norwegian', 'status' => 'released', 'duration' => 6600, 'certification' => 'R', 'genres' => ['Thriller', 'Horror'], 'studio' => 'Nordlys Film', 'rating_imdb' => 7.2, 'rating_tmdb' => 7.0, 'rating_rt_critic' => 80],
            'radarr' => ['quality_profile' => 'Remux + WEB 1080p', 'monitored' => 1, 'status' => 'released', 'year' => 2015, 'certification' => 'R', 'original_language' => 'Norwegian', 'added' => 1100],
            'themoviedb' => ['year' => 2015, 'original_language' => 'Norwegian', 'origin_countries' => ['NO', 'XC'], 'spoken_languages' => ['Norwegian'], 'status' => 'Released'],
        ],
        'clock' => [
            'kind' => 'movie', 'title' => 'Tidal Clock', 'release_year' => 1927, 'added' => 30, 'imdb_id' => 'tt9001011',
            'details' => ['release_date' => '1927-04-04', 'original_language' => 'English', 'status' => 'released', 'duration' => 4200, 'genres' => ['Drama'], 'rating_imdb' => 7.9],
        ],
        'planes' => [
            'kind' => 'movie', 'title' => 'Paper Planes Home', 'release_year' => 2020, 'added' => 10,
            'details' => ['release_date' => '2020-05-30', 'original_language' => 'Esperanto', 'certification' => '14A', 'status' => 'released', 'duration' => 5400, 'genres' => ['Comedy'], 'rating_imdb' => 5.8],
        ],
        'copper' => [
            'kind' => 'series', 'title_tags' => ['Keep'], 'title' => 'Copper Valley', 'release_year' => 2019, 'added' => 800, 'tvdb_id' => 800201, 'imdb_id' => 'tt9002001', 'tmdb_id' => 900201, 'tvmaze_id' => 700201,
            'details' => ['release_date' => '2019-09-12', 'original_language' => 'English', 'status' => 'continuing', 'duration' => 3120, 'certification' => 'TV-14', 'genres' => ['Western', 'Drama'], 'studio' => 'Kestrel Row', 'rating_imdb' => 8.9, 'rating_tmdb' => 8.4, 'rating_rt_critic' => 95, 'rating_rt_audience' => 89, 'rating_metacritic' => 84],
            'people' => ['director' => 'Ida Vantreese', 'writer' => 'Ada Corrigan', 'actor' => 'Hugh Tamsin'],
            'sonarr' => ['quality_profile' => 'HD-1080p', 'monitored' => 1, 'status' => 'continuing', 'year' => 2019, 'certification' => 'TV-14', 'original_language' => 'English', 'tags' => ['weekly'], 'added' => 800],
            'themoviedb' => ['year' => 2019, 'original_language' => 'English', 'origin_countries' => ['US'], 'spoken_languages' => ['English'], 'status' => 'Returning Series', 'certification' => 'TV-14', 'genres' => ['Western']],
            'thetvdb' => ['year' => 2019, 'original_language' => 'English', 'origin_countries' => ['US'], 'status' => 'continuing', 'certification' => 'TV-14'],
            'plex' => ['library' => 'TV Shows', 'year' => 2019, 'content_rating' => 'TV-14', 'studio' => 'Kestrel Row', 'genres' => ['Western'], 'labels' => ['Weekly'], 'collections' => ['Frontier'], 'rating_audience' => 9.1, 'has_trailer' => 1, 'added' => 800],
            'jellyfin' => ['library' => 'Shows', 'year' => 2019, 'content_rating' => 'TV-14', 'genres' => ['Western'], 'rating_audience' => 8.8],
            'emby' => ['library' => 'TV', 'year' => 2019, 'content_rating' => 'TV-14', 'genres' => ['Western'], 'rating_audience' => 8.8],
            'volumes' => [1 => ['monitored' => 1, 'entries' => [1 => 'Dust and Ledger', 2 => 'The Long Assay', 3 => 'What the River Keeps', 4 => 'Tailings', 5 => 'Every Debt in Daylight', 6 => 'The Assayer']]],
        ],
        'hollow' => [
            'kind' => 'series', 'title' => 'Hollow Station', 'release_year' => 2022, 'added' => 200, 'tvdb_id' => 800202, 'imdb_id' => 'tt9002002', 'tmdb_id' => 900202,
            'details' => ['release_date' => '2022-03-18', 'original_language' => 'English', 'status' => 'ended', 'duration' => 2880, 'certification' => 'TV-MA', 'genres' => ['Science Fiction', 'Horror'], 'studio' => 'Brightwater', 'rating_imdb' => 7.2, 'rating_tmdb' => 7.4, 'rating_rt_critic' => 76, 'rating_rt_audience' => 70, 'rating_metacritic' => 68],
            'people' => ['director' => 'Juno Arkwright', 'writer' => 'Osric Dell', 'actor' => 'Noor Delacroix'],
            'sonarr' => ['quality_profile' => 'Ultra-HD', 'monitored' => 0, 'status' => 'ended', 'year' => 2022, 'certification' => 'TV-MA', 'original_language' => 'English', 'added' => 200],
            'thetvdb' => ['year' => 2022, 'original_language' => 'English', 'origin_countries' => ['CA'], 'status' => 'ended', 'certification' => 'TV-MA'],
            'plex' => ['library' => 'TV Shows', 'year' => 2022, 'content_rating' => 'TV-MA', 'genres' => ['Science Fiction'], 'rating_audience' => 7.0, 'added' => 200],
            'volumes' => [1 => ['monitored' => 0, 'entries' => [1 => 'Signal', 2 => 'Pressure Door', 3 => 'The Quiet Deck']]],
        ],
        'courier' => [
            'kind' => 'series', 'title' => 'Moonlit Courier', 'folder' => 'TV/Anime/Moonlit Courier (2025)', 'release_year' => 2025, 'added' => 1, 'tvdb_id' => 800203, 'tmdb_id' => 900203,
            'details' => ['release_date' => '2025-10-04', 'original_language' => 'Japanese', 'status' => 'upcoming', 'duration' => 1440, 'certification' => 'TV-PG', 'genres' => ['Anime', 'Fantasy'], 'studio' => 'Hoshikawa', 'rating_imdb' => 8.0, 'rating_tmdb' => 8.2],
            'sonarr' => ['quality_profile' => 'HD - 720p/1080p', 'monitored' => 1, 'status' => 'upcoming', 'year' => 2025, 'certification' => 'TV-PG', 'original_language' => 'Japanese', 'tags' => ['anime'], 'added' => 1],
            'themoviedb' => ['year' => 2025, 'original_language' => 'Japanese', 'origin_countries' => ['JP'], 'spoken_languages' => ['Japanese'], 'status' => 'In Production'],
            'volumes' => [1 => ['monitored' => 1, 'entries' => [1 => 'A Letter for the Tide', 2 => 'Nine Lamps']]],
        ],
        'radio' => [
            'kind' => 'series', 'title' => 'Tin Roof Radio', 'release_year' => 1996, 'added' => 1800, 'tvdb_id' => 800204, 'imdb_id' => 'tt9002004', 'tmdb_id' => 900204,
            'details' => ['release_date' => '1996-01-08', 'original_language' => 'English', 'status' => 'ended', 'duration' => 1500, 'certification' => 'TV-G', 'genres' => ['Comedy'], 'studio' => 'Harrow Lane', 'rating_imdb' => 6.4],
            'volumes' => [2 => ['monitored' => 1, 'entries' => [1 => 'Dead Air']]],
        ],
        'glass' => [
            'kind' => 'album', 'title' => 'Glass Harbor', 'artist' => 'The Tin Comets', 'release_year' => 2016, 'added' => 950, 'musicbrainz_artist_id' => '11111111-0000-4000-8000-000000000001', 'musicbrainz_release_group_id' => '11111111-0000-4000-8000-000000000002', 'musicbrainz_release_id' => '11111111-0000-4000-8000-000000000003',
            'details' => ['release_date' => '2016-05-06', 'genres' => ['Electronic'], 'release_kind' => 'Album'],
            'lidarr' => ['quality_profile' => 'Lossless', 'monitored' => 1, 'year' => 2016, 'artist_title' => 'The Tin Comets', 'album_type' => 'Album', 'added' => 950, 'rating_community' => 4.2],
            'plex' => ['library' => 'Music', 'year' => 2016, 'genres' => ['Electronic'], 'rating_audience' => 8.2, 'added' => 950],
            'volumes' => [1 => ['monitored' => 1, 'entries' => [1 => 'First Light on Glass', 2 => 'Tidewires', 3 => 'Harbor Bells']]],
        ],
        'bus' => [
            'kind' => 'album', 'title' => 'Night Bus Letters', 'artist' => 'Odile Marr', 'release_year' => 2024, 'added' => 15,
            'details' => ['release_date' => '2024-11-15', 'genres' => ['Folk'], 'release_kind' => 'EP'],
            'volumes' => [1 => ['monitored' => 1, 'entries' => [1 => 'Route 9', 2 => 'Transfer', 3 => 'Last Stop']]],
        ],
        'loose' => [
            'kind' => 'movie', 'other' => true, 'title' => 'holiday cut v2', 'loose' => 'Movies/holiday cut v2.mov', 'added' => 12,
        ],
    ],

    'files' => [
        // Movies.
        ['title' => 'salt', 'name' => 'The Salt Meridian (2021) - Remux-2160p.mkv', 'nfo' => ['state_kind' => 'read', 'locked' => 1], 'gb' => 61.4, 'min' => 134, 'days' => 400, 'release' => ['source' => 'remux', 'quality_name' => 'Remux-2160p', 'resolution' => 2160, 'release_group' => 'TIDEWATER'],
            'general' => ['menu_count' => 1, 'title' => 'The Salt Meridian', 'encoded_application_name' => 'mkvmerge', 'encoded_date' => '2022-01-20 18:00:00 UTC', 'tagged_date' => '2022-01-20 18:00:00 UTC', 'misc' => ['Cover' => 'Yes']],
            'video' => [['title' => 'The Salt Meridian (2021) Remux', 'hdr_format' => 'Dolby Vision', 'hdr_format_compatibility' => 'Blu-ray / HDR10', 'encoded_date' => '2022-01-20 18:00:00 UTC', 'bit_rate' => 58_200_000, 'stream_size' => 59_300_000_000, 'default' => 1, 'settings' => 'cabac=1 / open-gop / bframes=4'] + ['format' => 'HEVC', 'format_profile' => 'Main 10'] + $uhd],
            'audio' => [['stream_size' => 4_100_000_000] + $truehd + $en + $on, $ac3 + $en + $off, ['title' => 'Director commentary'] + $aac + $en + $off, $ac3 + ['language' => 'fr'] + $off, $ac3 + ['language' => 'es'] + $off],
            'text' => [$pgs + $en + $forced, ['title' => 'English (SDH)'] + $pgs + $en + $off, $pgs + ['language' => 'fr'] + $off],
            'manager' => ['release_group' => 'TIDEWATER', 'quality_name' => 'Remux-2160p', 'quality_source' => 'bluray', 'quality_resolution' => 2160, 'custom_format_score' => 120, 'languages' => ['English'], 'formats' => ['Dolby Vision', 'TrueHD Atmos'], 'added' => 400],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1], 'jellyfin' => ['file_exists' => 1, 'has_preview_thumbnails' => 1]],
        ['title' => 'salt', 'name' => 'The Salt Meridian (2021) - WEBDL-1080p.mp4', 'gb' => 5.2, 'min' => 134, 'days' => 380, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'streaming_service' => 'Northwind+', 'release_group' => 'SALTER'],
            'general' => ['is_streamable' => 1, 'encoded_application_name' => 'HandBrake'],
            'video' => [['bit_rate' => 5_100_000, 'default' => 1, 'codec_id' => 'avc1'] + $x264 + $hd], 'audio' => [['codec_id' => 'mp4a-40-2'] + $aac + $en + $on], 'text' => [['format' => 'Timed Text', 'codec_id' => 'tx3g'] + $en + $on],
            'manager' => ['release_group' => 'SALTER', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 0, 'languages' => ['English'], 'added' => 380],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1]],
        ['title' => 'salt', 'name' => 'The Salt Meridian (2021) - WEBDL-1080p.en.srt', 'gb' => 0.0001, 'min' => 0, 'days' => 380, 'companion' => true, 'general' => ['format' => 'SubRip', 'text_count' => 1], 'text' => [['format' => 'SRT'] + $en]],
        ['title' => 'salt', 'name' => 'poster.jpg', 'gb' => 0.0009, 'min' => 0, 'days' => 380, 'companion' => true, 'general' => ['format' => 'JPEG', 'image_count' => 1]],
        ['title' => 'salt', 'name' => 'The Salt Meridian (2021) - WEBDL-1080p.nfo', 'gb' => 0.000004, 'min' => 0, 'days' => 380, 'companion' => true, 'general' => []],
        ['title' => 'lanterns', 'name' => 'Lanterns over Oslen (2018) - Bluray-1080p.mkv', 'nfo' => ['state_kind' => 'unreadable', 'problem_kind' => 'syntax'], 'gb' => 14.8, 'min' => 118, 'days' => 900, 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-1080p', 'resolution' => 1080, 'release_group' => 'NORDLYS'],
            'general' => ['encoded_application_name' => 'mkvmerge', 'encoded_date' => '2018-08-01 10:00:00 UTC'],
            'video' => [['bit_rate' => 16_400_000, 'frame_rate' => 24.0, 'default' => 1] + $x264 + $hd], 'audio' => [$dtshd + ['language' => 'da'] + $on, ['bit_rate' => 448_000] + $ac3 + $en + $off], 'text' => [$pgs + $en + $on, $pgs + ['language' => 'da'] + $off, $srt + ['language' => 'sv'] + $off],
            'manager' => ['release_group' => 'OSLEN', 'quality_name' => 'Bluray-1080p', 'quality_source' => 'bluray', 'quality_resolution' => 1080, 'custom_format_score' => 45, 'languages' => ['Danish', 'English'], 'formats' => ['DTS-HD MA'], 'added' => 900],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1]],
        ['title' => 'orchard', 'name' => 'Paper Orchard (1974) - DVD.mkv', 'nfo' => ['state_kind' => 'read'], 'gb' => 4.1, 'min' => 97, 'days' => 2100, 'release' => ['source' => 'dvd', 'quality_name' => 'DVD', 'resolution' => 480],
            'video' => [['format' => 'MPEG Video', 'format_profile' => 'Main@Main', 'scan_type' => 'Interlaced', 'bit_rate' => 5_600_000, 'default' => 1] + $sd], 'audio' => [['channels' => 1, 'channel_layout' => 'C', 'bit_rate' => 192_000] + $ac3 + ['language' => 'ja'] + $on], 'text' => [['format' => 'VobSub', 'codec_id' => 'S_VOBSUB'] + $en + $off],
            'manager' => ['quality_name' => 'DVD', 'quality_source' => 'dvd', 'quality_resolution' => 480, 'custom_format_score' => 0, 'quality_cutoff_not_met' => 1, 'languages' => ['Japanese'], 'added' => 2100],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1]],
        ['title' => 'rain', 'name' => 'Nine Minutes of Rain (2024) - WEBDL-2160p Proper.mkv', 'nfo' => ['state_kind' => 'not_nfo'], 'gb' => 17.9, 'min' => 101, 'days' => 5, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-2160p', 'resolution' => 2160, 'streaming_service' => 'Northwind+', 'proper' => 1, 'release_group' => 'PLUIE'],
            'video' => [['format' => 'HEVC', 'format_profile' => 'Main 10', 'frame_rate' => 25.0, 'hdr_format' => 'SMPTE ST 2094 App 4', 'hdr_format_compatibility' => 'HDR10+ Profile B', 'bit_rate' => 23_700_000, 'default' => 1] + $uhd], 'audio' => [$ddpa + ['language' => 'fr'] + $on], 'text' => [$srt + ['language' => 'fr', 'default' => 1, 'forced' => 1], $srt + $en + $off],
            'manager' => ['release_group' => 'PLUIE', 'quality_name' => 'WEBDL-2160p', 'quality_source' => 'webdl', 'quality_resolution' => 2160, 'custom_format_score' => -25, 'languages' => ['French'], 'formats' => ['HDR10+', 'Proper'], 'added' => 5],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1]],
        ['title' => 'giants', 'name' => 'A Field Guide to Giants (2009) - Bluray-720p Repack.mkv', 'gb' => 6.6, 'min' => 89, 'days' => 2300, 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-720p', 'resolution' => 720, 'repack' => 1, 'release_group' => 'WALD'],
            'video' => [['format' => 'VC-1', 'format_profile' => 'Advanced', 'width' => 1280, 'height' => 720, 'bit_rate' => 9_700_000, 'default' => 1] + $hd], 'audio' => [$dts + ['language' => 'de'] + $on, ['bit_rate' => 160_000] + $aac + $en + $off], 'text' => [$srt + ['language' => 'de'] + $off],
            'manager' => ['release_group' => 'WALD', 'quality_name' => 'Bluray-720p', 'quality_source' => 'bluray', 'quality_resolution' => 1080, 'custom_format_score' => 5, 'quality_cutoff_not_met' => 1, 'languages' => ['German', 'English'], 'added' => 2300],
            'plex' => ['file_exists' => 1, 'file_accessible' => 0]],
        ['title' => 'birds', 'name' => 'Harbor of Glass Birds (2023) {edition-IMAX} - Remux-2160p.mkv', 'gb' => 71.8, 'min' => 154, 'days' => 60, 'release' => ['source' => 'remux', 'quality_name' => 'Remux-2160p', 'resolution' => 2160, 'edition' => 'IMAX', 'release_group' => 'TIDEWATER'],
            'general' => ['encoded_application_name' => 'mkvmerge', 'is_streamable' => null],
            'video' => [['format' => 'HEVC', 'format_profile' => 'Main 10', 'bit_depth' => 12, 'hdr_format' => 'SMPTE ST 2086', 'hdr_format_compatibility' => 'HDR10', 'bit_rate' => 62_000_000, 'default' => 1] + $uhd], 'audio' => [$dtsx + $en + $on, $ddpa + $en + $off], 'text' => [$pgs + $en + $off],
            'manager' => ['release_group' => 'TIDEWATER', 'quality_name' => 'Remux-2160p', 'quality_source' => 'bluray', 'quality_resolution' => 2160, 'custom_format_score' => 210, 'languages' => ['English'], 'edition' => 'IMAX', 'formats' => ['IMAX', 'DTS:X'], 'added' => 60],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1, 'edition_title' => 'IMAX'], 'jellyfin' => ['file_exists' => 1, 'edition_title' => 'IMAX'], 'emby' => ['file_exists' => 1, 'edition_title' => 'IMAX']],
        ['title' => 'tamar', 'name' => "The Long Way to Tamar (1968) {edition-Director's Cut} - Bluray-2160p.mkv", 'gb' => 24.3, 'min' => 201, 'days' => 700, 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-2160p', 'resolution' => 2160, 'edition' => "Director's Cut"],
            'video' => [['width' => 3840, 'height' => 2160, 'bit_rate' => 17_800_000, 'hdr_format' => null, 'default' => 1, 'settings' => 'cabac=1 / open_gop=1'] + $x264 + $hd], 'audio' => [['channels' => 2, 'channel_layout' => 'L R', 'bit_rate' => 224_000] + $ac3 + $en + $on], 'text' => [$srt + $en + $on],
            'manager' => ['quality_name' => 'Bluray-2160p', 'quality_source' => 'bluray', 'quality_resolution' => 2160, 'custom_format_score' => 0, 'languages' => ['English'], 'edition' => "Director's Cut", 'added' => 700],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'edition_title' => "Director's Cut"]],
        ['title' => 'weather', 'name' => 'Small Weather (2022) - WEBRip-1080p.webm', 'gb' => 0.7, 'min' => 22, 'days' => 3, 'release' => ['source' => 'webrip', 'quality_name' => 'WEBRip-1080p', 'resolution' => 1080],
            'video' => [['format' => 'VP9', 'bit_rate' => 4_100_000, 'frame_rate' => 30.0, 'frame_rate_mode' => 'VFR', 'transfer_characteristics' => 'HLG', 'hdr_format' => 'HLG', 'bit_depth' => 10] + $hd], 'audio' => [['format' => 'Opus', 'channels' => 2, 'bit_rate' => 128_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy', 'language' => 'es'] + $on], 'text' => [['format' => 'S_TEXT/WEBVTT', 'codec_id' => 'S_TEXT/WEBVTT', 'language' => 'es'] + $off],
            'manager' => ['quality_name' => 'WEBRip-1080p', 'quality_source' => 'webrip', 'quality_resolution' => 1080, 'custom_format_score' => 0, 'languages' => ['Spanish'], 'added' => 3]],
        ['title' => 'kite', 'name' => 'Kite Season (2012) [3D] - Bluray-1080p.mkv', 'gb' => 11.2, 'min' => 105, 'days' => 1400, 'hash' => 'kite', 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-1080p', 'resolution' => 1080, 'release_group' => 'BRIGHT'],
            'video' => [['bit_rate' => 13_900_000, 'format_profile' => 'Stereo High', 'misc_json' => '{"MultiView_Count":"2"}', 'default' => 1] + $x264 + $hd], 'audio' => [['bit_rate' => 1_509_000] + $dts + $en + $on], 'text' => [$srt + $en + $on, ['title' => 'English for the hearing impaired'] + $srt + $en + $off],
            'manager' => ['release_group' => 'BRIGHT', 'quality_name' => 'Bluray-1080p', 'quality_source' => 'bluray', 'quality_resolution' => 1080, 'custom_format_score' => 10, 'languages' => ['English'], 'added' => 1400],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1]],
        ['title' => 'kite', 'name' => 'Kite Season (2012) [3D] - Bluray-1080p copy.mkv', 'gb' => 11.2, 'min' => 105, 'days' => 1390, 'hash' => 'kite', 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-1080p', 'resolution' => 1080, 'release_group' => 'BRIGHT'],
            'video' => [['bit_rate' => 13_900_000, 'format_profile' => 'Stereo High', 'misc_json' => '{"MultiView_Count":"2"}', 'default' => 1] + $x264 + $hd], 'audio' => [['bit_rate' => 1_509_000] + $dts + $en + $on], 'text' => [$srt + $en + $on],
            'plex' => ['file_exists' => 0, 'file_accessible' => 0]],
        ['title' => 'kite', 'name' => 'Kite Season (2012) - Trailer.mp4', 'gb' => 0.12, 'min' => 2, 'days' => 1400, 'extra' => 'trailer', 'general' => ['is_streamable' => 1, 'file_extension' => 'mov'], 'video' => [['bit_rate' => 7_000_000, 'codec_id' => 'avc1'] + $x264 + $hd], 'audio' => [['codec_id' => 'mp4a-40-2'] + $aac + $en + $on]],
        ['title' => 'kite', 'name' => 'kite-season-sample.mkv', 'gb' => 0.06, 'min' => 1, 'days' => 1400, 'unparsed' => true, 'video' => [['bit_rate' => 8_000_000] + $x264 + $hd], 'audio' => [$ac3 + $en + $on]],
        ['title' => 'ferry', 'name' => 'The Winter Ferry (2015) - Remux-1080p.mkv', 'gb' => 22.6, 'min' => 110, 'days' => 1100, 'release' => ['source' => 'remux', 'quality_name' => 'Remux-1080p', 'resolution' => 1080, 'release_group' => 'NORDLYS'],
            'video' => [['format' => 'AVC', 'format_profile' => 'High', 'bit_rate' => 27_000_000, 'default' => 1] + $hd], 'audio' => [$ac3 + ['language' => 'no'] + $on, $ac3 + $en + $off], 'text' => [$pgs + $en + $forced],
            'manager' => ['release_group' => 'NORDLYS', 'quality_name' => 'Remux-1080p', 'quality_source' => 'bluray', 'quality_resolution' => 1080, 'custom_format_score' => 60, 'languages' => ['Norwegian'], 'added' => 1100]],
        ['title' => 'ferry', 'name' => 'VIDEO_TS/VTS_01_1.VOB', 'gb' => 1.0, 'min' => 22, 'days' => 2000, 'video' => [['format' => 'MPEG Video', 'bit_rate' => 6_000_000, 'scan_type' => 'Interlaced', 'width' => 720, 'height' => 576, 'frame_rate' => 25.0] + $sd], 'audio' => [$ac3 + ['language' => 'no'] + $off], 'text' => [['format' => 'RLE', 'language' => null] + $off]],
        ['title' => 'clock', 'name' => 'Tidal Clock (1927) - Bluray-1080p.mkv', 'gb' => 9.4, 'min' => 70, 'days' => 30, 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-1080p', 'resolution' => 1080],
            'video' => [['bit_rate' => 18_500_000, 'width' => 1440, 'default' => 1] + $x265 + $hd, ['format' => 'PNG', 'width' => 600, 'height' => 900]], 'audio' => [], 'text' => []],
        ['title' => 'planes', 'name' => 'Paper Planes Home (2020) - WEBRip-1080p.mp4', 'gb' => 0.95, 'min' => 90, 'days' => 10, 'release' => ['source' => 'webrip', 'quality_name' => 'WEBRip-1080p', 'resolution' => 1080],
            'general' => ['is_streamable' => 0, 'extra' => ['IsTruncated' => 'Yes'], 'file_size_wrong' => true], 'video' => [['bit_rate' => 1_300_000, 'frame_rate_mode' => 'VFR', 'format_settings_cabac' => 'Yes', 'format_level' => '4.1', 'default' => 1, 'codec_id' => 'avc1'] + $x264 + $hd], 'audio' => [['bit_rate' => 96_000, 'format_additional_features' => 'LC SBR', 'codec_id' => 'mp4a-40-5'] + $aac + ['language' => null] + $on], 'text' => [['format' => 'Timed Text', 'language' => null] + $off],
            'plex_missing' => true],
        ['title' => 'loose', 'name' => 'holiday cut v2.mov', 'gb' => 2.4, 'min' => 14, 'days' => 12, 'unparsed' => true, 'release' => ['source' => 'camera', 'quality_name' => 'Home video'], 'general' => ['is_streamable' => 1, 'frame_rate' => 59.94], 'video' => [['bit_rate' => 24_000_000, 'frame_rate' => 59.94, 'codec_id' => 'avc1'] + $x264 + $hd], 'audio' => [['format' => 'PCM', 'format_settings_endianness' => 'Little', 'channels' => 2, 'bit_rate' => 1_536_000, 'sampling_rate' => 48_000, 'bit_depth' => 16, 'compression_mode' => null, 'language' => null] + $on]],
        ['title' => 'loose', 'name' => 'holiday raw.mov', 'gb' => 7.5, 'min' => 0, 'days' => 2, 'unread' => true, 'unparsed' => true],

        // Series.
        ['title' => 'copper', 'entry' => [1, 1], 'name' => 'Copper Valley - S01E01 - Dust and Ledger WEBDL-1080p.mkv', 'gb' => 2.3, 'min' => 52, 'days' => 800, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'streaming_service' => 'Northwind+', 'release_group' => 'ASSAY'],
            'video' => [['bit_rate' => 5_300_000, 'default' => 1] + $x264 + $hd], 'audio' => [$eac3 + $en + $on, ['bit_rate' => 128_000] + $aac + ['language' => 'es'] + $off], 'text' => [$srt + $en + $off, $srt + ['language' => 'es'] + $off],
            'manager' => ['release_group' => 'ASSAY', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 20, 'languages' => ['English'], 'added' => 800],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1, 'entry' => ['has_intro_marker' => 1, 'has_credits_marker' => 1, 'originally_available_at' => '2019-09-12']], 'jellyfin' => ['file_exists' => 1, 'has_preview_thumbnails' => 0, 'entry' => ['originally_available_at' => '2019-09-12']], 'emby' => ['file_exists' => 1, 'entry' => ['originally_available_at' => '2019-09-12']]],
        ['title' => 'copper', 'entry' => [1, 2], 'name' => 'Copper Valley - S01E02 - The Long Assay HDTV-720p.mkv', 'gb' => 1.1, 'min' => 51, 'days' => 795, 'release' => ['source' => 'hdtv', 'quality_name' => 'HDTV-720p', 'resolution' => 720],
            'video' => [['width' => 1280, 'height' => 720, 'frame_rate' => 59.94, 'bit_rate' => 2_500_000] + $x264 + $hd], 'audio' => [['bit_rate' => 384_000] + $ac3 + $en + $on], 'text' => [],
            'manager' => ['quality_name' => 'HDTV-720p', 'quality_source' => 'hdtv', 'quality_resolution' => 720, 'custom_format_score' => -10, 'quality_cutoff_not_met' => 1, 'languages' => ['English'], 'added' => 795],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'entry' => ['has_intro_marker' => 1, 'has_credits_marker' => 0]]],
        ['title' => 'copper', 'entry' => [1, 3], 'name' => 'Copper Valley - S01E03 - What the River Keeps WEBDL-1080p.mkv', 'gb' => 2.6, 'min' => 55, 'days' => 790, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'release_group' => 'ASSAY'],
            'video' => [['bit_rate' => 5_900_000, 'default' => 1] + $x265 + $hd], 'audio' => [$eac3 + $en + $on], 'text' => [$srt + $en + $on],
            'manager' => ['release_group' => 'ASSAY', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 35, 'languages' => ['English'], 'added' => 790],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1, 'entry' => ['has_intro_marker' => 1, 'has_credits_marker' => 1]]],
        ['title' => 'copper', 'entry' => [1, 3], 'name' => 'Copper Valley - S01E03 - What the River Keeps SDTV.avi', 'gb' => 0.35, 'min' => 55, 'days' => 2050, 'release' => ['source' => 'sdtv', 'quality_name' => 'SDTV', 'resolution' => 480],
            'video' => [['format' => 'MPEG-4 Visual', 'width' => 624, 'height' => 352, 'frame_rate' => 25.0, 'bit_rate' => 780_000, 'encoded_library_name' => 'XviD', 'default' => 0] + $sd], 'audio' => [['bit_rate' => 128_000] + $mp3 + ['language' => null]], 'text' => []],
        ['title' => 'copper', 'entry' => [1, 4], 'name' => 'Copper Valley - S01E04 - Tailings Bluray-1080p.mkv', 'gb' => 8.9, 'min' => 58, 'days' => 780, 'release' => ['source' => 'bluray', 'quality_name' => 'Bluray-1080p', 'resolution' => 1080, 'release_group' => 'ASSAY'],
            'video' => [['bit_rate' => 21_400_000, 'stream_size' => 6_000_000_000, 'default' => 1] + $x264 + $hd], 'audio' => [['stream_size' => 2_300_000_000] + $dtshd + $en + $on, $ac3 + ['language' => 'fr'] + $off, ['format' => 'DTS LBR', 'title' => 'Commentary', 'channels' => 2, 'bit_rate' => 192_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy'] + $en + $off], 'text' => [$pgs + $en + $forced, $pgs + $en + $off],
            'manager' => ['release_group' => 'ASSAY', 'quality_name' => 'Bluray-1080p', 'quality_source' => 'bluray', 'quality_resolution' => 1080, 'custom_format_score' => 75, 'languages' => ['English', 'French'], 'added' => 780],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1, 'entry' => ['has_intro_marker' => 0, 'has_credits_marker' => 1]]],
        ['title' => 'copper', 'entry' => [1, 6], 'name' => 'Copper Valley - S01E06 - The Assayer WEBDL-1080p.mkv', 'gb' => 2.1, 'min' => 38, 'days' => 6, 'entry_monitored' => 0, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'release_group' => 'ASSAY'],
            'video' => [['bit_rate' => 6_700_000, 'default' => 1] + $x264 + $hd], 'audio' => [$eac3 + $en + $on], 'text' => [$srt + $en + $off],
            'manager' => ['release_group' => 'ASSAY', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 20, 'languages' => ['English'], 'added' => 6]],
        ['title' => 'hollow', 'entry' => [1, 1], 'name' => 'Hollow Station - S01E01 - Signal WEBRip-2160p.mkv', 'gb' => 8.7, 'min' => 48, 'days' => 200, 'release' => ['source' => 'webrip', 'quality_name' => 'WEBRip-2160p', 'resolution' => 2160, 'release_group' => 'DECK'],
            'video' => [['format' => 'AV1', 'format_profile' => 'Main', 'frame_rate' => 24.0, 'hdr_format' => 'SMPTE ST 2086', 'hdr_format_compatibility' => 'HDR10', 'transfer_characteristics' => 'BT.2020 (10-bit)', 'bit_rate' => 24_100_000, 'default' => 1] + $uhd], 'audio' => [$ddpa + $en + $on], 'text' => [$ass + $en + $on, $srt + ['language' => 'de'] + $off],
            'manager' => ['release_group' => 'DECK', 'quality_name' => 'WEBRip-2160p', 'quality_source' => 'webrip', 'quality_resolution' => 2160, 'custom_format_score' => 15, 'languages' => ['English'], 'added' => 200],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'has_preview_thumbnails' => 1, 'entry' => ['has_intro_marker' => 1, 'has_credits_marker' => 1]]],
        ['title' => 'hollow', 'entry' => [1, 2], 'name' => 'Hollow Station - S01E02 - Pressure Door SDTV.avi', 'gb' => 0.4, 'min' => 46, 'days' => 195, 'release' => ['source' => 'sdtv', 'quality_name' => 'SDTV', 'resolution' => 480],
            'video' => [['format' => 'MPEG-4 Visual', 'width' => 624, 'height' => 352, 'frame_rate' => 25.0, 'bit_rate' => 1_100_000] + $sd], 'audio' => [['bit_rate' => 128_000, 'channels' => 3] + $mp3 + ['language' => 'de'] + $on], 'text' => [],
            'manager' => ['quality_name' => 'SDTV', 'quality_source' => 'television', 'quality_resolution' => 480, 'custom_format_score' => 0, 'quality_cutoff_not_met' => 1, 'languages' => ['German'], 'added' => 195],
            'plex' => ['file_exists' => 1, 'file_accessible' => 1, 'entry' => ['shown_episode' => 'another']]],
        ['title' => 'courier', 'entry' => [1, 1], 'name' => 'Moonlit Courier - S01E01 - A Letter for the Tide WEBDL-1080p.mkv', 'gb' => 1.4, 'min' => 24, 'days' => 1, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'streaming_service' => 'Hoshi TV', 'release_group' => 'LAMP', 'version' => 'v2'],
            'video' => [['bit_rate' => 7_600_000, 'bit_depth' => 10, 'default' => 1, 'settings' => 'cabac=1 / no-open-gop'] + $x265 + $hd], 'audio' => [$aac + ['language' => 'ja'] + $on, $eac3 + $en + $off], 'text' => [['title' => 'Signs and songs'] + $ass + $en + $forced, $ass + $en + $off, ['format' => 'SSA', 'language' => 'pt'] + $off],
            'manager' => ['release_group' => 'LAMP', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 5, 'languages' => ['Japanese', 'English'], 'added' => 1]],
        ['title' => 'courier', 'entry' => [1, 2], 'name' => 'Moonlit Courier - S01E02 - Nine Lamps WEBDL-1080p.mkv', 'gb' => 1.3, 'min' => 24, 'days' => 0, 'release' => ['source' => 'webdl', 'quality_name' => 'WEBDL-1080p', 'resolution' => 1080, 'streaming_service' => 'Hoshi TV', 'release_group' => 'LAMP'],
            'video' => [['bit_rate' => 7_100_000, 'bit_depth' => 10, 'default' => 1] + $x265 + $hd], 'audio' => [$aac + ['language' => 'ja'] + $on], 'text' => [$ass + $en + $on],
            'manager' => ['release_group' => 'LAMP', 'quality_name' => 'WEBDL-1080p', 'quality_source' => 'webdl', 'quality_resolution' => 1080, 'custom_format_score' => 5, 'languages' => ['Japanese'], 'added' => 0]],
        ['title' => 'radio', 'entry' => [2, 1], 'name' => 'Tin Roof Radio - S02E01 - Dead Air HDTV-1080p.ts', 'gb' => 3.1, 'min' => 25, 'days' => 1800, 'release' => ['source' => 'hdtv', 'quality_name' => 'HDTV-1080p', 'resolution' => 1080],
            'video' => [['format' => 'AVC', 'format_profile' => 'High', 'scan_type' => 'Interlaced', 'frame_rate' => 25.0, 'bit_rate' => 15_200_000] + $hd], 'audio' => [['format' => 'MPEG Audio', 'format_profile' => 'Layer 2', 'channels' => 2, 'bit_rate' => 256_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy', 'language' => 'en']], 'text' => [['format' => 'DVB Subtitle', 'language' => 'en'] + $off]],

        // Music.
        ['title' => 'glass', 'entry' => [1, 1], 'recording' => '11111111-0000-4000-8000-000000000011', 'name' => '01 - First Light on Glass.flac', 'gb' => 0.031, 'min' => 4, 'days' => 950, 'release' => ['quality_name' => 'FLAC'], 'general' => ['format' => 'FLAC'], 'audio' => [$flac],
            'music' => ['track_position' => 1, 'cover' => 1, 'cover_type' => 'Cover (front)', 'original_year' => 2016, 'isrc' => 'ZZTC11600001', 'musicbrainz_recording_id' => '11111111-0000-4000-8000-000000000011']],
        ['title' => 'glass', 'entry' => [1, 2], 'name' => '02 - Tidewires.flac', 'gb' => 0.085, 'min' => 5, 'days' => 950, 'release' => ['quality_name' => 'FLAC 24bit'], 'general' => ['format' => 'FLAC'], 'audio' => [['bit_depth' => 24, 'sampling_rate' => 96_000, 'bit_rate' => 2_760_000] + $flac],
            'music' => ['track_position' => 2, 'cover' => 1, 'cover_type' => 'Cover (front)', 'original_year' => 2016, 'isrc' => 'ZZTC11600002']],
        ['title' => 'glass', 'entry' => [1, 3], 'name' => '03 - Harbor Bells.mp3', 'gb' => 0.009, 'min' => 4, 'days' => 940, 'explicit' => 1, 'release' => ['quality_name' => 'MP3-320'], 'general' => ['format' => 'MPEG Audio'], 'audio' => [$mp3],
            'music' => ['track_position' => 3, 'cover' => 1, 'original_year' => 2016]],
        ['title' => 'bus', 'entry' => [1, 1], 'name' => '01 - Route 9.m4a', 'gb' => 0.026, 'min' => 4, 'days' => 15, 'release' => ['quality_name' => 'ALAC'], 'general' => ['format' => 'MPEG-4'], 'audio' => [['format' => 'ALAC', 'channels' => 2, 'bit_rate' => 870_000, 'sampling_rate' => 44_100, 'bit_depth' => 16, 'compression_mode' => 'Lossless']],
            'music' => ['track_position' => 1, 'cover' => 0, 'original_year' => 2024, 'release_country' => 'CA']],
        ['title' => 'bus', 'entry' => [1, 2], 'name' => '02 - Transfer.opus', 'gb' => 0.005, 'min' => 4, 'days' => 15, 'release' => ['quality_name' => 'Opus-160'], 'general' => ['format' => 'Ogg'], 'audio' => [['format' => 'Opus', 'channels' => 2, 'bit_rate' => 160_000, 'sampling_rate' => 48_000, 'compression_mode' => 'Lossy']],
            'music' => ['track_position' => 2, 'cover' => 0, 'original_year' => 2024, 'release_country' => 'CA']],
        ['title' => 'bus', 'entry' => [1, 3], 'name' => '03 - Last Stop.ogg', 'gb' => 0.006, 'min' => 5, 'days' => 15, 'release' => ['quality_name' => 'OGG Vorbis Q6'], 'general' => ['format' => 'Ogg'], 'audio' => [['format' => 'Vorbis', 'channels' => 2, 'bit_rate' => 192_000, 'sampling_rate' => 44_100, 'compression_mode' => 'Lossy']],
            'music' => ['track_position' => 3, 'cover' => 0, 'original_year' => 2024, 'release_country' => 'CA']],
    ],
];
