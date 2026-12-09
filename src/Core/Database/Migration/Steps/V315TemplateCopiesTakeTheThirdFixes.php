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
 * v314 to v315: a column, filter, or style preset saved from a template and never changed takes the
 * third round of that template's fixes.
 *
 * The column templates head their columns in whole words, so `SE` is Season and Episode, a `#` over a
 * track count is Audio Tracks or Subtitle Tracks, `V:ID`, `V:Format`, and `V:Title` are Video ID,
 * Video Format, and Video Title, and Series Completion's percents are Title Percent Complete and
 * Season Percent Complete in columns wide enough to show them. AAC Video is named Video with Only
 * AAC Audio, which is what it finds. 4K Video, 4K Without HEVC or AV1, and Mono or Stereo Only on 4K
 * ask for a resolution of 4K or more as the Resolution column names it, where they asked for a width
 * of at least 3840 pixels, because a 3600 by 2160 picture is 4K in that column. Yes and No Marks and
 * Yes and No Dots mark Proper and Repack blue for yes and gray for no, because a release that is
 * neither is no fault.
 *
 * As in {@see V314TemplateCopiesTakeTheSecondFixes}, a preset is rewritten only when it has a name the
 * template had and its config is one an install holds from a version of that template after schema
 * steps 313 and 314, compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()}
 * writes, because any other preset is one a person made or changed. Its description changes only when
 * it is one the template shipped with, its name only when no other preset of its kind has the new one,
 * and a starter preset that follows its template is left to {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V315TemplateCopiesTakeTheThirdFixes implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /** The description 4K Video has now. */
    private const string FOUR_K_VIDEO = 'Finds video with a resolution of 4K or more, leaving out cover images stored as video tracks.';

    /** The rule that finds a picture of 4K or more, as the Resolution column names it. */
    private const array FOUR_K_OR_MORE = ['source' => 'video', 'field' => 'resolution', 'operator' => 'eq', 'values' => ['4K', '5K', '8K'], 'enabled' => true, 'connector' => 'and', 'track' => 'same'];

    /** The rule that leaves out a cover image stored as a video track. */
    private const array NO_COVER_IMAGE = ['source' => 'video', 'field' => 'format', 'operator' => 'neq', 'values' => ['PNG', 'V_MJPEG', 'JPEG'], 'enabled' => true, 'connector' => 'and', 'track' => 'same'];

    /**
     * The SHA-256 of the canonical text of every config an install could hold from a version of a
     * fixed template after schema steps 313 and 314, by the kind and the name it has then, each with
     * the template's ID. Each form is the config the import stores of a version git history shipped
     * under that template's file, passed through steps 313 and 314.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array SHIPPED_FORMS = [
        'column|File Basics' => ['column/file-basics', ['2afe2586f208c21c26f5d7bef0cae930cd797e18353073edeade73465078d617']],
        'column|Media Tracks' => ['column/media-tracks', [
            '7162f9741b33c4e5f2f0a6c0325a14b3d38420651c2791186a6d190945acfb1c',
            '9f7630377a0af1f8ac0422b527b8e1ca93198518c337a64f8e83782ce004f86b',
        ]],
        'column|Audio Tracks' => ['column/audio-tracks', ['1db1fcb98946eff75a2ede33d48422df8ff1331a1f82742c2225e68dfde15af2']],
        'column|Subtitle Tracks' => ['column/subtitle-tracks', ['e3c162431e6073d84cb33f45abcfefb59f4cb69a789b6bad1b8294e5a6cb0f25']],
        'column|Track Titles' => ['column/track-titles', [
            '9142fb068c925b40e84c8fb6d6647811074519a4fd80b37fcef640c6638d3961',
            'a5b9975c67ff3551104c4c606294211f29117db63571c890dc32a7ea152fc7ce',
        ]],
        'column|Video Tracks' => ['column/video-tracks', [
            '9ba0bc98ea93b55954ef52912b09d95cf9dcfc3b0f8255529be2b4333a81cff1',
            'e8b91a813e485d9c73a541691bf50d4a9d3d82bbdaa0746a32d4243ac3b86990',
        ]],
        'column|Series Completion' => ['column/series-completion', [
            '29ecd6fc22895b52a4f8a26534ddbd2d6d099fb5fd8e7da7c4bdd57bd00cf3fc',
            '5cb29ef3df74a89931a015e64df8c9dea92d2628644c6e14f988801e8c5afa5d',
        ]],
        'column|Series completion' => ['column/series-completion', ['29ecd6fc22895b52a4f8a26534ddbd2d6d099fb5fd8e7da7c4bdd57bd00cf3fc']],
        'filter|AAC Video' => ['filter/aac-video', ['c74082b4a21ebb8d3bd95012c3f5feff8590cdbfd4298af62abd046194526837']],
        'filter|4K Video' => ['filter/4k-movies', ['4ce3a616ce80b19fb990a0db56c477141d41879166b6106fe2d7477f28ac5f16']],
        'filter|4K Movies' => ['filter/4k-movies', [
            '4ce3a616ce80b19fb990a0db56c477141d41879166b6106fe2d7477f28ac5f16',
            '6e26f31ad39373fcc936fa790960d0a5eb135dddfecccda2937f17511e7ef068',
        ]],
        'filter|4K Without HEVC or AV1' => ['filter/4k-without-hevc-or-av1', ['714ecbc5c2437609dcb8adcb5fce8e853a3ff027bc825426039d8add59bd9e0d']],
        'filter|Mono or Stereo Only on 4K' => ['filter/mono-or-stereo-only-on-4k', ['c21cb26092fbe40d53a8e40c6baed7532e242fc1315a6369460024fbb934dcce']],
        'style|Yes and No Marks' => ['style/yes-and-no-marks', [
            '7a2bad8193223509e09224bc566d3e3c4051f1667dfa8d7c30604634e1777a5f',
            'ac2d67a0ec68e8f6dd3e0ac875a822f49faeb6e5a633486c87bb101cab4c78c8',
            'd0a9054a9f20ee98d62dde85ad40a35ce547810ad214680165588c0484fc979b',
            'e59de74c142be0dad7c33c3cd87e64007e02193a66c2fcf2dcc4bbfb1040758a',
        ]],
        'style|Yes and No Dots' => ['style/yes-and-no-dots', [
            '03488cffd90a6c7eb66ebad5edb1e680414fb49b29e903e37157f511847e2833',
            '102a49bc18be90ff01eed12a4c1154fb53d3660a99f099288d2bb85227767e8b',
            '950cf3637df6397f3e706add067b4d85e37d279d465722ff0d02f52845514d7e',
            '9d41f0dae5e37582fd0c4bb969bdd0971c88601ffcbbc5c5f0acd3620535de45',
        ]],
    ];

    /**
     * What each template changes: a column template its labels and widths by a column's key, a null
     * width keeping the column's own; a filter its present rules, a new name, and its new description
     * by the old one; a style the icon color of each style by its ID.
     *
     * @var array<string, array{labels?: array<string, array{0: string, 1: string|null}>, rules?: list<array<string, mixed>>, name?: array{0: string, 1: list<string>}, description?: array<string, string>, colors?: array<string, string>}>
     */
    private const array FIXES = [
        'column/file-basics' => ['labels' => ['entry.volume_plus_entry' => ['Season and Episode', null]]],
        'column/media-tracks' => ['labels' => [
            'entry.volume_plus_entry' => ['Season and Episode', null],
            'video.track_id' => ['Video ID', null],
            'video.format' => ['Video Format', null],
            'general.audio_count' => ['Audio Tracks', null],
            'general.text_count' => ['Subtitle Tracks', null],
        ]],
        'column/audio-tracks' => ['labels' => ['general.audio_count' => ['Audio Tracks', null]]],
        'column/subtitle-tracks' => ['labels' => ['general.text_count' => ['Subtitle Tracks', null]]],
        'column/track-titles' => ['labels' => ['video.track_id' => ['Video ID', null], 'video.title' => ['Video Title', null]]],
        'column/video-tracks' => ['labels' => ['video.track_id' => ['Video ID', null], 'video.format' => ['Video Format', null]]],
        'column/series-completion' => ['labels' => [
            'calc_title.completion_percent' => ['Title Percent Complete', '170px'],
            'calc_volume.completion_percent' => ['Season Percent Complete', '190px'],
        ]],
        'filter/aac-video' => ['name' => ['Video with Only AAC Audio', ['AAC Video']]],
        'filter/4k-movies' => [
            'rules' => [self::FOUR_K_OR_MORE, self::NO_COVER_IMAGE],
            'description' => [
                'Finds video with a width of at least 3840 pixels, leaving out cover images stored as video tracks.' => self::FOUR_K_VIDEO,
                'Finds video with a width of at least 3840 pixels.' => self::FOUR_K_VIDEO,
            ],
        ],
        'filter/4k-without-hevc-or-av1' => [
            'rules' => [self::FOUR_K_OR_MORE, ['source' => 'video', 'field' => 'format', 'operator' => 'neq', 'values' => ['HEVC', 'AV1', 'PNG', 'V_MJPEG', 'JPEG'], 'enabled' => true, 'connector' => 'and', 'track' => 'same']],
        ],
        'filter/mono-or-stereo-only-on-4k' => [
            'rules' => [
                self::FOUR_K_OR_MORE,
                self::NO_COVER_IMAGE,
                ['source' => 'calc_audio', 'field' => 'max_channels', 'operator' => 'gte', 'values' => ['1'], 'enabled' => true, 'connector' => 'and'],
                ['source' => 'calc_audio', 'field' => 'max_channels', 'operator' => 'lte', 'values' => ['2'], 'enabled' => true, 'connector' => 'and'],
            ],
        ],
        'style/yes-and-no-marks' => ['colors' => [
            'yn_release_proper_yes' => 'style-blue', 'yn_release_proper_no' => 'style-gray',
            'yn_release_repack_yes' => 'style-blue', 'yn_release_repack_no' => 'style-gray',
        ]],
        'style/yes-and-no-dots' => ['colors' => [
            'ynd_release_proper_yes' => 'style-blue', 'ynd_release_proper_no' => 'style-gray',
            'ynd_release_repack_yes' => 'style-blue', 'ynd_release_repack_no' => 'style-gray',
        ]],
    ];

    public function targetVersion(): int
    {
        return 315;
    }

    public function describe(): string
    {
        return 'Bringing the third fixes of the column, filter, and style templates to the unchanged presets saved from them';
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
            'column' => self::withLabels($config, $fix['labels'] ?? []),
            'filter' => self::withRules($config, $fix['rules'] ?? null),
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
     * The columns with each fixed label and width, every other column keeping its settings and its
     * place.
     *
     * @param array<array-key, mixed> $columns
     * @param array<string, array{0: string, 1: string|null}> $labels
     * @return list<mixed>
     */
    private static function withLabels(array $columns, array $labels): array
    {
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            if ($key !== null && isset($labels[$key])) {
                [$label, $width] = $labels[$key];
                $column['label'] = $label;
                $column['width'] = $width ?? ($column['width'] ?? 'auto');
            }
            $fixed[] = $column;
        }

        return $fixed;
    }

    /**
     * The filter with the template's present rules, each with an ID the builder finds its row by, or
     * null when the template's rules did not change.
     *
     * @param array<array-key, mixed> $stored
     * @param list<array<string, mixed>>|null $rules
     * @return array<string, mixed>|null
     */
    private static function withRules(array $stored, ?array $rules): ?array
    {
        if ($rules === null) {
            return null;
        }
        $numbered = [];
        foreach ($rules as $index => $rule) {
            $numbered[] = ['id' => 'rule_v315_' . ($index + 1)] + $rule;
        }

        return ['rules' => $numbered, 'additional_files' => $stored['additional_files'] ?? ''];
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
