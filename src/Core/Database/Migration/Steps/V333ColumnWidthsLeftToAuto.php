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
 * v332 to v333: a column preset saved from its template and never changed leaves the width of a column
 * to Auto, as the templates now do, except where Auto would make the column very wide.
 *
 * A column with a fixed width never grows, so a column that lists a value for every track was cut in a
 * file with several tracks. A fixed width stays only on the columns {@see FIXED_COLUMNS} and
 * {@see FIXED_FIELDS} name, whose values are long texts and long lists. Three headers are shorter too,
 * because Auto never draws a column narrower than its header.
 *
 * As in {@see V332ShortHeadersOverShortValues}, a preset is rewritten only when it has a name its
 * template had and its config is one an install holds of that template after schema steps 275 to 332,
 * compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes,
 * because any other preset is one a person made or changed. The columns keep their order and every other
 * setting, and the name and the description stay. A starter preset that follows its template is left
 * to {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V333ColumnWidthsLeftToAuto implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /** The columns that keep their fixed width: a track's title, the encoder's settings, the people of a title, and long texts and names. */
    private const array FIXED_COLUMNS = [
        'audio.title', 'video.title', 'text.title', 'video.encoded_library_settings',
        'people.actor', 'people.director', 'people.producer', 'people.writer',
        'title.summary', 'title.tagline', 'general.title', 'file.folder_name', 'file.root_dir',
    ];

    /** The fields that keep their fixed width in every source, because each lists any number of names. */
    private const array FIXED_FIELDS = ['genres', 'genre', 'collections', 'collection', 'labels', 'tags', 'title_tags', 'not_sent', 'custom_formats'];

    /**
     * The header each renamed column takes, by the template's ID and the column's key.
     *
     * @var array<string, array<string, string>>
     */
    private const array HEADERS = [
        'audio-review' => ['calc_audio.max_channels' => 'Max Ch.'],
        'encoding-details' => ['video.frame_rate_mode' => 'FPS Mode'],
        'music-browser' => ['music.track_position' => 'Track #'],
    ];

    /**
     * By each name a template had, the template's ID and the SHA-256 of the canonical text of every
     * config an install can hold from a version of it. Each form is the config the import stores of a
     * version git history shipped under that template's file, passed through schema steps 275, 313, 314,
     * 315, 318, 321, and 332. A version from before the Media Manager columns had their present keys is
     * there twice, with those columns under their new keys and without them.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array SHIPPED_FORMS = [
        'Audio Review' => ['audio-review', ['e43dc548ffec927839e1972c3d08ff7ba47321ab41abdebaa85e04a5c33509a8']],
        'Audio review' => ['audio-review', ['e43dc548ffec927839e1972c3d08ff7ba47321ab41abdebaa85e04a5c33509a8']],
        'Audio Tracks' => ['audio-tracks', ['76a422568a676fe1271c1a146c2be74de4809523a43be8d42000b54ebbd899cc']],
        'Custom Formats and Score' => ['custom-formats-and-score', ['313c888a3526db7afeb89b2f90e0f71596bf7d0ad2121b6d61b26fa956d41379']],
        'Emby Details' => ['emby-details', [
            '37fb2e4417d55112e671271baf3fdcb1208538db28acf0d1ef74f7ce53f9b577',
            '4a83591e5a8400cf96a547a03d04d2ac50ed4d24480b146c620f79168005663e',
        ]],
        'Encoding Details' => ['encoding-details', [
            '5938a681c4fdb60b57f88d36e05c52d4bed7a50447c32106336879937bb5e0ad',
            '2d0f15c2437b02df378a85559251ee6e16793a279c48d4c4084b891fb1a72910',
        ]],
        'Encoding details' => ['encoding-details', ['2d0f15c2437b02df378a85559251ee6e16793a279c48d4c4084b891fb1a72910']],
        'Episode Anomalies' => ['episode-anomalies', [
            '771171d357c5199d88ff88e4a7f5e35de25ab543b2aefb0d4ee5a5328fb388f6',
            '726e09dd07ec258995da94b5597217793adc1ec4f41161c8096e0a800a21b93a',
        ]],
        'Episode anomalies' => ['episode-anomalies', ['726e09dd07ec258995da94b5597217793adc1ec4f41161c8096e0a800a21b93a']],
        'External IDs' => ['external-ids', [
            '3ad9359213d3dd36d1f7662c5273858a5650dfaa38d144d783716ce0da8d07d7',
            'c676ecd53710ec89252a994fff5c73214f8c7eb14f845a4e50f5aeda1e8a55ef',
        ]],
        'External ids' => ['external-ids', ['c676ecd53710ec89252a994fff5c73214f8c7eb14f845a4e50f5aeda1e8a55ef']],
        'File Timestamps' => ['file-timestamps', ['f8bdfbf2de782ba9a26208be73583e9908ab8cd46b300093753b6e1d23293050']],
        'Folder Review' => ['folder-review', [
            '038af23654b80a998a7134f9029a5245f45a6a331a009ac136da2c9187123277',
            'f2f1621476c558b1fbcdf3e55fab9dfc2b41f85102e0e4daea71d5abb7bb1556',
        ]],
        'Folder review' => ['folder-review', ['f2f1621476c558b1fbcdf3e55fab9dfc2b41f85102e0e4daea71d5abb7bb1556']],
        'HDR and Color' => ['hdr-and-color', [
            'f1166909e960417c2b84680613995acf848069487f5ed169f5214d490f0e5db1',
            '4ea76f35f7ca3d22717b322ba057b91d8539b51f175deafc1756a1acfead86e6',
        ]],
        'HDR and color' => ['hdr-and-color', ['4ea76f35f7ca3d22717b322ba057b91d8539b51f175deafc1756a1acfead86e6']],
        'Jellyfin Details' => ['jellyfin-details', [
            '49b96024e888ae12ec8172fbc90bab1393bad0d3a03fca71725bc39afcf1ba3d',
            '84d4d1596a58527fca1f5c12176d992b2a1493874128b6db5ab1b5682f4f4f6d',
        ]],
        'Languages Overview' => ['languages-overview', ['f73be19e568e1802cfd0ead347e38c898f847ce6c0601d91384aedcf082d5c86']],
        'Library Links' => ['library-links', [
            '7853c73cc84446cf2d906feedb5be825b18ee721b96f7c6ef8c108c1b036cc6e',
            'c47f1f21a1184e5ce1b04c8bb1c16d935a5c06f9802d35fb3e66f41a7c65284d',
        ]],
        'Library links' => ['library-links', [
            'c47f1f21a1184e5ce1b04c8bb1c16d935a5c06f9802d35fb3e66f41a7c65284d',
            'b71f4c4e53474924babd01fc2436a538def16feb6a9946ff0b3bc38a91124f60',
        ]],
        'Media Tracks' => ['media-tracks', [
            '3a2835f70573b6e67b91c4a0a68a7ca5b82a1be5a41314692b0cf090379de941',
            '9b4e20024466382ec69e25de8d1273357cee4a2d7460b5310aac4f03da4f2c30',
        ]],
        'Metadata Compare' => ['metadata-compare', [
            'ae5574eead67ca82610ba9259d798cbf056119ac0c4766fa1ce8bcd6b26d0bfa',
            '9a66afa9edf2e5d61965e1b2fcde91aeb48ad0892558b5909c6f0cdaf6e32ddb',
        ]],
        'Movie Browser' => ['movie-browser', [
            'af97dac5bb12742528e7f3e6f1ddf81900b910d71d6375345153f10b3d9b49c6',
            'f65771fd66ffa8f1745c3f540e60efb45a6ff8fd6fa4e04ffd3d03a1ccbf3a48',
            'e44f89b4224988a8e8c03384e0ebc1d5ba86bc302ebdda8d7d718193b900e446',
            'cf4d2fe4206bb287f6eb1c8e714bf3422c27084e9ef1f9792924df6cd36887e9',
        ]],
        'Music Browser' => ['music-browser', [
            'ba70affc3f1f4868aa391530776260e6ab87fde62722d68b301b11af83cbad1a',
            '24617ca28dd9750cd7126791004d703acefbd233687251f6c82f47af4731d84b',
            '15f25bc03a6f17f69d9db8e19b28e0f4f543f880b208d05df32d1ca453fb9ea1',
        ]],
        'Music browser' => ['music-browser', ['15f25bc03a6f17f69d9db8e19b28e0f4f543f880b208d05df32d1ca453fb9ea1']],
        'People and Ratings' => ['people-and-ratings', [
            'f9b339551e9c6e649074648a427b32e03562e0b701e36384c04e3868ef26dcfb',
            'acaf769ff3752fd2e696eb7e1c49308df812d362c17a8a10b3d536de91722a97',
        ]],
        'People and ratings' => ['people-and-ratings', ['acaf769ff3752fd2e696eb7e1c49308df812d362c17a8a10b3d536de91722a97']],
        'Playback Summary' => ['playback-summary', [
            'f67f6eea8e85520ef2fd93e81306a641dcf89e950d3d1ae1487d091238fb5d7d',
            '8f348b25b23cd7bc603b24ff0daaf4e06ec25dcaa159a820c486dcd6cc5b4bc3',
            '1f918c5bbfb2c4486b8390cef6cf8d6db1643e2ad41c3bafe4ac8c87bdfff449',
        ]],
        'Playback summary' => ['playback-summary', ['1f918c5bbfb2c4486b8390cef6cf8d6db1643e2ad41c3bafe4ac8c87bdfff449']],
        'Plex Collections and Labels' => ['plex-collections-and-labels', ['508fdeaed747cf28b5a31d325fe147a04d3d67d6662e8be94f9cf1d3e8b40762']],
        'Plex Details' => ['plex-details', [
            'f091c31623f68e9c87d45a83d679fc43962ac76c5cdac1397b43c1d8c729898e',
            '33c4208b85981652264e169eb20c1da1abd3c9f7717573d3eb58105fb93817df',
        ]],
        'Plex details' => ['plex-details', ['2eade92465849e563a18b4b504c7e5bbe7c99ccb2e663e192ca717f91a5277fd']],
        'Plex Metadata Provider' => ['plex-metadata-provider', [
            'd356de8c4e59a210c8372b1f2ada535449500fa5d3bf29261db2883bab0997be',
            '52abdd9da3cb33709ec68a465ea0b4e39a1498bcf1799d854ded244bdc9f323f',
            '44a9066911bbfe247b886da9c1d5ef7878baa029cc2fe27d46ed1c9d3d917c4f',
            '0ee8ea4af1af6c6a7a34813dfaa89a3b77287bce0f20f942e00b7f711a603ea3',
            '7e3189461362a41e838931db4f035373604847de7daf18ed81f7cb0464dcdb46',
        ]],
        'Quality Review' => ['quality-review', [
            '18b7e56d2bfef3204fbe2495bffb6c6f5099f0b1552910e5d49ea4900913671e',
            '8565652082c46eebb81ff7de918c21582aeeee159347494a6cf2af36ac504274',
            'b1d030da288bf4c5023db48589b3f4a34a311e3d5d6eea027d6c78cb56d90a6b',
        ]],
        'Quality review' => ['quality-review', ['b1d030da288bf4c5023db48589b3f4a34a311e3d5d6eea027d6c78cb56d90a6b']],
        'Release Dates Compare' => ['release-dates-compare', [
            '9560edece06879e15cbdba39f997cc311745ccfdae55dc9c6b03711d37e00d4f',
            '61bea2e0dab8704defdc2c97a6d406a35237f62001e6a3141400ef29fe9dfde7',
        ]],
        'Release Details' => ['release-details', [
            '04df47a3b031a0f16fc678c97ee8d52961b5df5ef924858b0afb4724023aa30f',
            '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
        ]],
        'Release details' => ['release-details', [
            '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
            '252fad26e162c295218ddee9a206adffcd27309de60b609bbce1479ef929b7de',
        ]],
        'Season Consistency' => ['season-consistency', [
            '2469293d24e0928a321e5e8a9bbd879c64dc62adb57a7c0e43c6c5d7e4687673',
            '9dc640da34e75a6352045a8781acddef53e3139d60c0d454671c14702f4fe25d',
            'b6f35ec1447456f938b47e261f12c44714aca072c7ac2d0d413921b8c85c7bed',
        ]],
        'Season consistency' => ['season-consistency', ['b6f35ec1447456f938b47e261f12c44714aca072c7ac2d0d413921b8c85c7bed']],
        'Series Completion' => ['series-completion', ['b8fcdefbef91018f3b8ba808b8236940a6f58b1c88d300eb43b2ca1ef6cdd912']],
        'Series completion' => ['series-completion', ['b8fcdefbef91018f3b8ba808b8236940a6f58b1c88d300eb43b2ca1ef6cdd912']],
        'Storage Review' => ['storage-review', [
            '47484fe69eba0a14083d7e5b5716a1e0a82f7ad0172088254a4026324438c75c',
            'c4681669de11300815709e1cdd2829094a746ef83c707edb509fe2bb4d48550e',
        ]],
        'Storage review' => ['storage-review', ['c4681669de11300815709e1cdd2829094a746ef83c707edb509fe2bb4d48550e']],
        'Subtitle Review' => ['subtitle-review', ['c3a4a6712aee52163de7021bed9dc44bb4b62f3c4e81d1ef21a34104c26cbd88']],
        'Subtitle review' => ['subtitle-review', ['c3a4a6712aee52163de7021bed9dc44bb4b62f3c4e81d1ef21a34104c26cbd88']],
        'Tabularr Metadata Provider' => ['plex-metadata-provider', [
            'd356de8c4e59a210c8372b1f2ada535449500fa5d3bf29261db2883bab0997be',
            '52abdd9da3cb33709ec68a465ea0b4e39a1498bcf1799d854ded244bdc9f323f',
            '44a9066911bbfe247b886da9c1d5ef7878baa029cc2fe27d46ed1c9d3d917c4f',
        ]],
        'Track Inventory' => ['track-inventory', [
            '61b85e73e390fcd9015a3054ef6388255f700e78ab7179aed367f1a16cf3bdcf',
            '9f7a90325123d84a9d4fe477f8c18403adb10f7addc97314b34185aa52dd86a0',
        ]],
        'Track inventory' => ['track-inventory', ['9f7a90325123d84a9d4fe477f8c18403adb10f7addc97314b34185aa52dd86a0']],
        'TV Episode Browser' => ['tv-episode-browser', [
            'ed3d0f2462055d2fe598033524c587c1110573d96fe0bc7761c5966dcd38d711',
            '4615a3121eba1d793ca3a077285bcf93a0b6031346523fcaf8331f08b109a024',
            'b9ad12453ce7e86b741c92c50d4c95f9a4256257b5ff924ad5bd6c94ab635884',
            '2c8fd04ae08fe1b7e1ab95daac087d8dd98b89ea1ba739ae230b84b5344af890',
        ]],
    ];

    public function targetVersion(): int
    {
        return 333;
    }

    public function describe(): string
    {
        return 'Leaving the column widths of the unchanged column presets saved from their templates to Auto';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin leaving the widths of the saved column presets to Auto: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the Auto widths of the saved column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info($count === 1
                ? 'A column preset saved from its template sets its columns to Auto as the template does, because nobody changed it.'
                : $count . ' column presets saved from their templates set their columns to Auto as the templates do, because nobody changed them.', $category);
        }

        return Result::success('The column presets saved from their templates have the templates\' widths, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged column preset saved from a template and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json, source_json FROM ui_presets WHERE kind = 'column' ORDER BY id",
            [],
            'Read the column presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $fixed = self::fixed(RowCast::string($row['name'] ?? null), $stored, RowCast::string($row['source_json'] ?? null));
            if ($fixed === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$fixed, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a column preset with its template\'s widths',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Left the widths of the unchanged column presets to Auto.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config a preset takes, or null for a preset this step leaves as it is: one whose config is
     * no form an install holds of its template, and a starter preset that follows its template.
     */
    private static function fixed(string $name, string $stored, string $source): ?string
    {
        $shipped = self::SHIPPED_FORMS[$name] ?? null;
        if ($shipped === null || self::isFollowingStarter($source)) {
            return null;
        }
        [$template, $forms] = $shipped;
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !in_array(hash('sha256', V313TemplateCopiesTakeTheirFixes::canonical('column', $config)), $forms, true)) {
            return null;
        }

        return Json::encodeValue(self::withAutoWidths($config, self::HEADERS[$template] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The columns with Auto as the width of every column that keeps no fixed width, with each new
     * header, every column in its place, and every other setting as it was.
     *
     * @param array<array-key, mixed> $columns
     * @param array<string, string> $headers
     * @return list<mixed>
     */
    private static function withAutoWidths(array $columns, array $headers): array
    {
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            if (!is_array($column) || $key === null) {
                $fixed[] = $column;
                continue;
            }
            if (!self::keepsItsFixedWidth($key)) {
                $column['width'] = 'auto';
            }
            $fixed[] = isset($headers[$key]) ? array_merge($column, ['label' => $headers[$key]]) : $column;
        }

        return $fixed;
    }

    private static function keepsItsFixedWidth(string $key): bool
    {
        return in_array($key, self::FIXED_COLUMNS, true)
            || in_array(substr($key, (int) strrpos($key, '.') + 1), self::FIXED_FIELDS, true);
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }
}
