<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v313 to v314: a column, filter, or style preset saved from a template and never changed takes the
 * fixes that template took in this version.
 *
 * Library Links, Metadata Compare, and Release Dates Compare show the Jellyfin and Emby columns beside
 * each Plex column, because a library that Jellyfin or Emby serves has the same questions, and leave out
 * a column a server never fills. People and Ratings writes Rotten Tomatoes out in wider columns, and
 * Media Tracks and Video Tracks head the container column Container, so it no longer reads Format beside
 * V:Format. Added This Month, Changed This Week, and Truncated / Damaged Files are named Added in the
 * Last 30 Days, Changed in the Last 7 Days, and Truncated Files, which is what they find. Older Video
 * Codecs no longer counts VP9, which is as new as HEVC, and Recent Movies is named Released in the Last
 * 5 Years and counts back from this year where it counted from 2020. Yes and No Marks and Yes and No Dots
 * mark a field with no good or bad answer, such as In Production or Has Trailer, blue for yes and gray
 * for no where they marked it green and red.
 *
 * A template becomes an ordinary preset when a new install saves it or a person adds it from Templates,
 * so this step rewrites a preset only when it has a template's name, the name of any version of it, and
 * its config is one an install holds from a version of that template, because any other preset is one a
 * person made or changed, and a person's preset is theirs. Its description changes only when it is one
 * the template shipped with, and its name only when it is a name the template had and no other preset
 * of its kind has the new one, because the name is what three of these fixes change. A starter preset that
 * holds a starter record is left to {@see \App\Web\Services\StarterPresetFollow}, which gives it the
 * template's present form on the next boot.
 *
 * A column preset takes only the changed labels and widths and the new columns, each new column after
 * the column it stands beside, so a copy of an earlier version keeps the columns it has. A filter preset
 * takes the template's present rules where they changed, and a style preset the colors of the styles
 * that changed. A config is compared by its canonical text, as
 * {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes it, and each form is the config an install
 * holds after schema step 313, which gave three of these templates their earlier fixes.
 */
final class V314TemplateCopiesTakeTheSecondFixes implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /** The description Released in the Last 5 Years has now. */
    private const string RELEASED_IN_THE_LAST_5_YEARS = 'Finds movies released this year or in the five years before it, so the years it finds move with the date.';

    /** The description Truncated Files has now. */
    private const string TRUNCATED_FILES = 'Finds files that MediaInfo marks as truncated, because the file ends before its container says it should.';

    /** The description Library Links has now. */
    private const string LIBRARY_LINKS = 'Shows each title\'s media manager status, monitoring, and quality profile beside its library, title, and file health on Plex, Jellyfin, and Emby.';

    /** The description Metadata Compare has now. */
    private const string METADATA_COMPARE = 'Shows the title, year, and original language that the media manager, TMDB, and TheTVDB each hold, and the title and year that Plex, Jellyfin, and Emby each hold, side by side.';

    /** The description Older Video Codecs has now. */
    private const string OLDER_VIDEO_CODECS = 'Finds video in MPEG-4 Visual, the codec of DivX and Xvid, MPEG Video, or VC-1, the codecs that AVC, HEVC, VP9, and AV1 replaced.';

    /** The sentence Yes and No Marks and Yes and No Dots add about a field with no good or bad answer. */
    private const string NEUTRAL = ' A field with no good or bad answer, such as In Production or Has Trailer, shows yes in blue and no in gray, and an unknown value stays plain.';

    /** @var array<string, string> */
    private const array LIBRARY_LINKS_DESCRIPTIONS = [
        'Shows each title\'s media manager status, monitoring, and quality profile beside its Plex title and file health.' => self::LIBRARY_LINKS,
        'Shows title links and identifiers across media managers and media servers.' => self::LIBRARY_LINKS,
        '' => self::LIBRARY_LINKS,
    ];

    /** @var array<string, string> */
    private const array METADATA_COMPARE_DESCRIPTIONS = [
        'Shows the title, year, and original language that the media manager, TMDB, TheTVDB, and Plex each hold, side by side.' => self::METADATA_COMPARE,
        'Shows the title, year and original language that the media manager, TMDB, TheTVDB, and Plex each hold, side by side.' => self::METADATA_COMPARE,
    ];

    /** @var array<string, string> */
    private const array OLDER_VIDEO_CODECS_DESCRIPTIONS = [
        'Finds MPEG-4 Visual, MPEG Video, VC-1, or VP9 video.' => self::OLDER_VIDEO_CODECS,
        'Finds MPEG-4 Visual, MPEG Video, VC-1 or VP9 video.' => self::OLDER_VIDEO_CODECS,
        '' => self::OLDER_VIDEO_CODECS,
    ];

    /**
     * Each description Yes and No Dots shipped with, with the sentence about a field with no good or
     * bad answer in place of its end, so a copy of an earlier version keeps the words about its own
     * styles.
     *
     * @var array<string, string>
     */
    private const array YES_AND_NO_DOTS_DESCRIPTIONS = [
        'Replaces every yes and no value except the default and forced flags of audio and subtitle tracks with a dot. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red, and an unknown value stays plain.'
            => 'Replaces every yes and no value except the default and forced flags of audio and subtitle tracks with a dot. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red.' . self::NEUTRAL,
        'Replaces every yes and no value except track defaults and forced flags with a dot. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red, and an unknown value stays plain.'
            => 'Replaces every yes and no value except track defaults and forced flags with a dot. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red.' . self::NEUTRAL,
    ];

    /**
     * Each description Yes and No Marks shipped with, with the sentence about a field with no good or
     * bad answer in place of its end.
     *
     * @var array<string, string>
     */
    private const array YES_AND_NO_MARKS_DESCRIPTIONS = [
        'Replaces every yes and no value except the default and forced flags of audio and subtitle tracks with a checkmark for yes and an X for no. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red, and an unknown value stays plain.'
            => 'Replaces every yes and no value except the default and forced flags of audio and subtitle tracks with a checkmark for yes and an X for no. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red.' . self::NEUTRAL,
        'Replaces every yes and no value except track defaults and forced flags with a checkmark for yes and an X for no. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red, and an unknown value stays plain.'
            => 'Replaces every yes and no value except track defaults and forced flags with a checkmark for yes and an X for no. Green marks the good answer and red the problem, so Quality Cutoff Not Met shows yes in red.' . self::NEUTRAL,
    ];

    /**
     * The SHA-256 of the canonical text of every config an install could hold from a version of a
     * fixed template, by the kind and the name the template had then, each with the template's ID: the
     * config the import stores, before and after schema step 313, and a filter of a version that stored
     * its rules as a list as schema steps 136 and 140 rewrote it. A form whose config the template has
     * now is listed where only its name or its description changed.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array SHIPPED_FORMS = [
        'column|Library Links' => [
            'column/library-links',
            [
                '14bed2aa690bfdfb18875a08606b9b7c41fcd5678fae0187cf06899493cccd7e',
                '304f2cdf964931780fe09a5e6ebd76d26775f597f777826d56891ed6d96b706c',
                '3817332925b32295c95f2ee7327dd01c25d40dd2a57ab262a652db5a9bce4374',
                'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
                'b9c536047c97f037ba466b027ca0b9aa25732a5d64e09e0918037c936e7ffc9f',
                'c694b02f10c61f5fec0d05664f675c240ef259d9209bc48223951ece0f4f6896',
                'f886ab9647fd4b9c294ab54308aa6108a9edf42d80ebf9d9f81af47605d70679',
            ],
        ],
        'column|Library links' => [
            'column/library-links',
            [
                'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
                'b9c536047c97f037ba466b027ca0b9aa25732a5d64e09e0918037c936e7ffc9f',
            ],
        ],
        'column|Media Tracks' => [
            'column/media-tracks',
            [
                '3d07b5c3a58c6e86d74c05bd66b32eedecc8ed745cbe7e828bba57470b2541d7',
                '94db58e970cd4d9565aee3af4698380fe687b5b5d5a685eef9582dbacea845e0',
            ],
        ],
        'column|Metadata Compare' => [
            'column/metadata-compare',
            [
                '97eab52f0721f58c7aa6129e3b6f15f8293a84a226cbdaead518550f724b712b',
                '9c3f8739189c10049ca4367888ea6cfaec0a646082ed7e5ec6246696d7971559',
                'aacbe0ce7bd71930f55a132fb9ea31f9cd4f729056e918ca40cd1a590c17bc2b',
            ],
        ],
        'column|People and Ratings' => [
            'column/people-and-ratings',
            [
                '32bc1673206b34a72f275b42849f5271028f7aceebd5166500a61f9a71e00ff2',
                '335647cbecea91fccf23f70c9e2e7850240b9295327038a5abb8331bbeb117fa',
                '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
                '726238c754d6e552f48fb679283b3fe5cc2bdf376d1c5e268bf37acc92a4a9e3',
                '88f91875d4ba07fa5892dd7f499d27490c70bfd7013d3f7ebccfeb966c0233cf',
                '90bf23cc0b8fa061dc9ce3c4e4ae26bd06fcfe30340ca2eaa7f48dcd6deba95d',
                'fdd552b6ef4120f839af969960632230179788253237f173cc26195401731bb7',
            ],
        ],
        'column|People and ratings' => [
            'column/people-and-ratings',
            [
                '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
                '90bf23cc0b8fa061dc9ce3c4e4ae26bd06fcfe30340ca2eaa7f48dcd6deba95d',
            ],
        ],
        'column|Release Dates Compare' => [
            'column/release-dates-compare',
            [
                '4783d1928f04d320c08b71a6f97af3e7a9bbc94daa1725e0d27e73d53c939540',
                '7427b38d5131fd165e7ffdf989b4e0ddeffbb61f1fd7fc7ce4250cf4e2097c07',
                '7c44dd70b8299003b17883907cfd7243ecdec41ffb35ea8335176e237e66e4ed',
                '87472c59e516c92988b5ce9bbf1680573e7e7bd3400f89c04778c52d33e67a14',
                'cfdbc4d8f85e51c189169e9cafd1b025e3753e93685b40879f393c511a7cadb8',
            ],
        ],
        'column|Video Tracks' => [
            'column/video-tracks',
            [
                '076e628ec553a66b3d2ee7e7c8e7bbf3535c21dafb2ad5b7b4202942d2e51f26',
                'ecf6e099db6025f5ec630beee20e35bc4aa1acc24b4601b3d00e9d0d340c656f',
            ],
        ],
        'filter|Added This Month' => [
            'filter/added-this-month',
            [
                'c2bdde923e747f039653e419b9914673ab78191ada1f936a5eb284bf0b0b71f8',
                'ff34a476dcd1bd503a6b06049063b5cf13f114c332d158c746a4c476e64630fa',
            ],
        ],
        'filter|Added this month' => ['filter/added-this-month', ['ff34a476dcd1bd503a6b06049063b5cf13f114c332d158c746a4c476e64630fa']],
        'filter|Changed This Week' => [
            'filter/changed-this-week',
            [
                '1e8183fc86046113cbb3964aaf2ab7f077d11ff256214f53f723b5fd6808373f',
                '31b0a958a0ede30475c6271f1e22ec531bbb8257d2c2823fa9cb2830abace2f6',
            ],
        ],
        'filter|Changed this week' => ['filter/changed-this-week', ['31b0a958a0ede30475c6271f1e22ec531bbb8257d2c2823fa9cb2830abace2f6']],
        'filter|Older Video Codecs' => [
            'filter/older-video-codecs',
            [
                '4a1462a2afa42f2d23bedc52ee45a62a1c58f871d31cf95dd628cd0c53131bc2',
                'd293d80ba1f6b55ae64279508ba43506207be5f6e95bd04b261b2a3073cfe392',
            ],
        ],
        'filter|Older video codecs' => ['filter/older-video-codecs', ['4a1462a2afa42f2d23bedc52ee45a62a1c58f871d31cf95dd628cd0c53131bc2']],
        'filter|Recent Movies' => [
            'filter/recent-movies',
            [
                '9e610b42f881831953c09818daea568ed238dc4f0d2c79b537cc31a360198549',
                'a731e165a7485429a6d2ea69ac61306b9c3b679b9cc54c66f442b5eca29d695a',
            ],
        ],
        'filter|Recent movies' => ['filter/recent-movies', ['9e610b42f881831953c09818daea568ed238dc4f0d2c79b537cc31a360198549']],
        'filter|Truncated / Damaged Files' => [
            'filter/truncated-files',
            [
                '7c84d9f1a147086cd8d00a027be72fe2891b152667f32438851a191e69e3a07c',
                'fd70e8f7059000f7c54ee853eb076f8d1991bae1bf7c3631004f71ad77f50340',
            ],
        ],
        'style|Yes and No Dots' => [
            'style/yes-and-no-dots',
            [
                '3027ee680573408cc0d1c2839865530a95491b343a4033e59afe6e8dbe577772',
                '6aac6f2434c5153676cbd7c19df1ab1b6e31288c10372363f3e55b793bd61359',
                '76d898d1434b0510ec3f4b4af4966aab7fbae9b80f6f2f27d30bf84a92685ea3',
                'a52f2d9b63afd51ec24d80a0cd863c52d710cba35c40d3050dad9fa4a10b2e56',
            ],
        ],
        'style|Yes and No Marks' => [
            'style/yes-and-no-marks',
            [
                '28fcb48a2c77f8cd44465233bdf6fbdf77d57655624e248cc8e1ea8850a1cd52',
                '7830537d339deab7cf52c298daa826c7e423fed69a3e50f12fd30093a3eea53f',
                'a91acc8496696b2c606609b52cd46183d65864c943abdcb251426801d01e420a',
                'd6fd124b870ad9e136bc2d1f88d4986d5a556bdce07e84f28712b66da08285ee',
            ],
        ],
    ];

    /**
     * What each fixed template changed, by its ID: a column template's new label and width by a
     * column's key, and its new columns by the key of the column each goes after; a filter template's
     * present config without its rules' IDs; a style template's new icon color by a style's ID; a new
     * name with the names the template had before; and each description the template shipped with
     * before, with the description that takes its place.
     *
     * @var array<string, array{labels?: array<string, array{0: string, 1: string|null}>, after?: array<string, list<array<string, mixed>>>, config?: array<string, mixed>, colors?: array<string, string>, name?: array{0: string, 1: list<string>}, description?: array<string, string>}>
     */
    private const array FIXES = [
        'column/library-links' => [
            'after' => [
                'plex_file.has_preview_thumbnails' => [
                    ['key' => 'jellyfin_title.library_title', 'label' => 'Jellyfin Library', 'width' => '140px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'jellyfin_title.title', 'label' => 'Jellyfin Title', 'width' => 'auto', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'jellyfin_file.file_exists', 'label' => 'Jellyfin File Exists', 'width' => '140px', 'format' => 'yes_no', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'jellyfin_file.has_preview_thumbnails', 'label' => 'Jellyfin Thumbnails', 'width' => '150px', 'format' => 'yes_no', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_title.library_title', 'label' => 'Emby Library', 'width' => '140px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_title.title', 'label' => 'Emby Title', 'width' => 'auto', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                ],
            ],
            'description' => self::LIBRARY_LINKS_DESCRIPTIONS,
        ],
        'column/media-tracks' => ['labels' => ['general.format' => ['Container', null]]],
        'column/metadata-compare' => [
            'after' => [
                'plex_title.year' => [
                    ['key' => 'jellyfin_title.title', 'label' => 'Jellyfin Title', 'width' => 'auto', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'jellyfin_title.year', 'label' => 'Jellyfin Year', 'width' => '110px', 'format' => 'raw', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_title.title', 'label' => 'Emby Title', 'width' => 'auto', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_title.year', 'label' => 'Emby Year', 'width' => '100px', 'format' => 'raw', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                ],
            ],
            'description' => self::METADATA_COMPARE_DESCRIPTIONS,
        ],
        'column/people-and-ratings' => [
            'labels' => [
                'title.rating_rt_critic' => ['Rotten Tomatoes Critics', '180px'],
                'title.rating_rt_audience' => ['Rotten Tomatoes Audience', '200px'],
            ],
        ],
        'column/release-dates-compare' => [
            'after' => [
                'plex_title.originally_available_at' => [
                    ['key' => 'jellyfin_title.originally_available_at', 'label' => 'Jellyfin Release', 'width' => '130px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_title.originally_available_at', 'label' => 'Emby Release', 'width' => '120px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                ],
                'plex_entry.originally_available_at' => [
                    ['key' => 'jellyfin_entry.originally_available_at', 'label' => 'Jellyfin Air Date', 'width' => '130px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                    ['key' => 'emby_entry.originally_available_at', 'label' => 'Emby Air Date', 'width' => '120px', 'format' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true],
                ],
            ],
            'description' => [
                'Shows the release and air dates of each title and episode as the library, the media manager, TMDB, TheTVDB, and Plex hold them.'
                    => 'Shows the release and air dates of each title and episode as the library, the media manager, TMDB, TheTVDB, Plex, Jellyfin, and Emby hold them.',
            ],
        ],
        'column/video-tracks' => ['labels' => ['general.format' => ['Container', null]]],
        'filter/added-this-month' => ['name' => ['Added in the Last 30 Days', ['Added This Month', 'Added this month']]],
        'filter/changed-this-week' => ['name' => ['Changed in the Last 7 Days', ['Changed This Week', 'Changed this week']]],
        'filter/older-video-codecs' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'video',
                        'field' => 'format',
                        'operator' => 'eq',
                        'values' => ['MPEG-4 Visual', 'MPEG Video', 'VC-1'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
            'description' => self::OLDER_VIDEO_CODECS_DESCRIPTIONS,
        ],
        'filter/recent-movies' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'title',
                        'field' => 'kind',
                        'operator' => 'eq',
                        'values' => ['movie'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                    [
                        'source' => 'title',
                        'field' => 'release_year',
                        'operator' => 'gte',
                        'values' => ['5 years ago'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
            'name' => ['Released in the Last 5 Years', ['Recent Movies', 'Recent movies']],
            'description' => [
                'Finds movies released in 2020 or later.' => self::RELEASED_IN_THE_LAST_5_YEARS,
                '' => self::RELEASED_IN_THE_LAST_5_YEARS,
            ],
        ],
        'filter/truncated-files' => [
            'name' => ['Truncated Files', ['Truncated / Damaged Files']],
            'description' => [
                'Finds files with an IsTruncated marker in MediaInfo metadata.' => self::TRUNCATED_FILES,
                '' => self::TRUNCATED_FILES,
            ],
        ],
        'style/yes-and-no-dots' => [
            'colors' => [
                'ynd_mediamanager_entry_explicit_yes' => 'style-blue', 'ynd_mediamanager_entry_explicit_no' => 'style-gray',
                'ynd_plex_title_has_trailer_yes' => 'style-blue', 'ynd_plex_title_has_trailer_no' => 'style-gray',
                'ynd_jellyfin_title_has_trailer_yes' => 'style-blue', 'ynd_jellyfin_title_has_trailer_no' => 'style-gray',
                'ynd_emby_title_has_trailer_yes' => 'style-blue', 'ynd_emby_title_has_trailer_no' => 'style-gray',
                'ynd_thetvdb_title_own_key_yes' => 'style-blue', 'ynd_thetvdb_title_own_key_no' => 'style-gray',
                'ynd_thetvdb_entry_is_movie_yes' => 'style-blue', 'ynd_thetvdb_entry_is_movie_no' => 'style-gray',
                'ynd_themoviedb_title_own_key_yes' => 'style-blue', 'ynd_themoviedb_title_own_key_no' => 'style-gray',
                'ynd_themoviedb_title_in_production_yes' => 'style-blue', 'ynd_themoviedb_title_in_production_no' => 'style-gray',
                'ynd_themoviedb_title_video_yes' => 'style-blue', 'ynd_themoviedb_title_video_no' => 'style-gray',
            ],
            'description' => self::YES_AND_NO_DOTS_DESCRIPTIONS,
        ],
        'style/yes-and-no-marks' => [
            'colors' => [
                'yn_mediamanager_entry_explicit_yes' => 'style-blue', 'yn_mediamanager_entry_explicit_no' => 'style-gray',
                'yn_plex_title_has_trailer_yes' => 'style-blue', 'yn_plex_title_has_trailer_no' => 'style-gray',
                'yn_jellyfin_title_has_trailer_yes' => 'style-blue', 'yn_jellyfin_title_has_trailer_no' => 'style-gray',
                'yn_emby_title_has_trailer_yes' => 'style-blue', 'yn_emby_title_has_trailer_no' => 'style-gray',
                'yn_thetvdb_title_own_key_yes' => 'style-blue', 'yn_thetvdb_title_own_key_no' => 'style-gray',
                'yn_thetvdb_entry_is_movie_yes' => 'style-blue', 'yn_thetvdb_entry_is_movie_no' => 'style-gray',
                'yn_themoviedb_title_own_key_yes' => 'style-blue', 'yn_themoviedb_title_own_key_no' => 'style-gray',
                'yn_themoviedb_title_in_production_yes' => 'style-blue', 'yn_themoviedb_title_in_production_no' => 'style-gray',
                'yn_themoviedb_title_video_yes' => 'style-blue', 'yn_themoviedb_title_video_no' => 'style-gray',
            ],
            'description' => self::YES_AND_NO_MARKS_DESCRIPTIONS,
        ],
    ];

    public function targetVersion(): int
    {
        return 314;
    }

    public function describe(): string
    {
        return 'Bringing the second fixes of the column, filter, and style templates to the unchanged presets saved from them';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin bringing the template fixes to the saved presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the template fixes of the saved presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info(($count === 1 ? 'A preset saved from a template takes' : $count . ' presets saved from a template take') . ' the fixes its template took, because nobody changed it.', $category);
        }

        return Result::success('The presets saved from a template hold their template\'s fixes, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged preset saved from a fixed template and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, kind, name, config_json, description, source_json FROM ui_presets WHERE kind IN ('column', 'filter', 'style') ORDER BY id",
            [],
            'Read the column, filter, and style presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $names = [];
        foreach ($read->getValue() as $row) {
            $names[RowCast::string($row['kind'] ?? null) . '|' . RowCast::string($row['name'] ?? null)] = true;
        }
        $changed = 0;
        foreach ($read->getValue() as $row) {
            $kind = RowCast::string($row['kind'] ?? null);
            $name = RowCast::string($row['name'] ?? null);
            $stored = RowCast::string($row['config_json'] ?? null);
            $fixed = self::fixed($kind, $name, $stored, RowCast::string($row['description'] ?? null), RowCast::string($row['source_json'] ?? null));
            if ($fixed === null) {
                continue;
            }
            if ($fixed['name'] !== $name && isset($names[$kind . '|' . $fixed['name']])) {
                $fixed['name'] = $name;
            }
            $names[$kind . '|' . $fixed['name']] = true;
            $saved = $runner->execute(
                'UPDATE ui_presets SET name = :name, config_json = :config, description = :description, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':name' => [$fixed['name'], SQLITE3_TEXT],
                    ':config' => [$fixed['config'], SQLITE3_TEXT],
                    ':description' => [$fixed['description'], SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a preset with its template\'s fixes',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Brought the template fixes to the unchanged presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The name, the config, and the description a preset takes, or null for a preset this step leaves
     * as it is: one no fixed template shipped under its name, one whose config is no form an install
     * holds, and a starter preset that follows its template.
     *
     * @return array{name: string, config: string, description: string}|null
     */
    private static function fixed(string $kind, string $name, string $stored, string $description, string $source): ?array
    {
        $shipped = self::SHIPPED_FORMS[$kind . '|' . $name] ?? null;
        if ($shipped === null || self::isFollowingStarter($source)) {
            return null;
        }
        [$template, $forms] = $shipped;
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !in_array(hash('sha256', V313TemplateCopiesTakeTheirFixes::canonical($kind, $config)), $forms, true)) {
            return null;
        }
        $fix = self::FIXES[$template];
        $newConfig = match ($kind) {
            'column' => self::withColumnFixes($config, $fix['labels'] ?? [], $fix['after'] ?? []),
            'filter' => self::withRules($fix['config'] ?? null, $config),
            default => self::withColors($config, $fix['colors'] ?? []),
        };
        $text = $newConfig === null || V313TemplateCopiesTakeTheirFixes::canonical($kind, $newConfig) === V313TemplateCopiesTakeTheirFixes::canonical($kind, $config)
            ? $stored
            : (Json::encodeValue($newConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? $stored);
        $newDescription = $fix['description'][$description] ?? $description;
        $newName = isset($fix['name']) && in_array($name, $fix['name'][1], true) ? $fix['name'][0] : $name;

        return $text === $stored && $newDescription === $description && $newName === $name
            ? null
            : ['name' => $newName, 'config' => $text, 'description' => $newDescription];
    }

    /**
     * The columns with each fixed label and width, and each new column after the column it stands
     * beside, every other column keeping its settings and its place.
     *
     * @param array<array-key, mixed> $columns
     * @param array<string, array{0: string, 1: string|null}> $labels The new label and width by a column's key, a null width keeping the column's own.
     * @param array<string, list<array<string, mixed>>> $after The new columns by the key of the column they go after.
     * @return list<mixed>
     */
    private static function withColumnFixes(array $columns, array $labels, array $after): array
    {
        $keys = array_map(static fn(mixed $column): mixed => is_array($column) ? ($column['key'] ?? null) : null, $columns);
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            if ($key !== null && isset($labels[$key])) {
                [$label, $width] = $labels[$key];
                $column['label'] = $label;
                $column['width'] = $width ?? ($column['width'] ?? 'auto');
            }
            $fixed[] = $column;
            foreach ($key === null ? [] : ($after[$key] ?? []) as $new) {
                if (!in_array($new['key'], $keys, true)) {
                    $fixed[] = $new;
                }
            }
        }

        return $fixed;
    }

    /**
     * The filter's present config, each rule with an ID the builder finds its row by, or null when the
     * template's rules did not change.
     *
     * @param array<string, mixed>|null $present
     * @param array<array-key, mixed> $stored
     * @return array<string, mixed>|null
     */
    private static function withRules(?array $present, array $stored): ?array
    {
        if ($present === null) {
            return null;
        }
        $rules = is_array($present['rules'] ?? null) ? $present['rules'] : [];
        $number = 0;
        $present['rules'] = array_map(static function (mixed $rule) use (&$number): mixed {
            $number++;

            return is_array($rule) ? ['id' => 'rule_v314_' . $number] + $rule : $rule;
        }, $rules);
        $present['additional_files'] = $stored['additional_files'] ?? ($present['additional_files'] ?? '');

        return $present;
    }

    /**
     * The style config with the new icon color of each style whose ID names one, or null when it
     * names none.
     *
     * @param array<array-key, mixed> $config
     * @param array<string, string> $colors
     * @return array<array-key, mixed>|null
     */
    private static function withColors(array $config, array $colors): ?array
    {
        if ($colors === [] || !is_array($config['styles'] ?? null)) {
            return null;
        }
        $config['styles'] = array_map(static function (mixed $style) use ($colors): mixed {
            if (!is_array($style) || !is_string($style['id'] ?? null) || !isset($colors[$style['id']]) || !is_array($style['decoration'] ?? null)) {
                return $style;
            }
            $style['decoration']['iconColor'] = $colors[$style['id']];

            return $style;
        }, $config['styles']);

        return $config;
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }
}
