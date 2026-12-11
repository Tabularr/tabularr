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
 * v316 to v317: a Media Tracks, Video Tracks, Audio Tracks, or Subtitle Tracks column preset saved
 * from its template and never changed shows each audio and subtitle track's format where it showed
 * the track's codec ID, shows no codec column for the video track, and heads the video track's ID
 * column ID, as the templates now do. The three narrower presets follow Media Tracks' columns for
 * their own tracks, which MediaTracksColumnTemplatesTest holds.
 *
 * The audio and subtitle Codec columns become Format columns, `audio.format` and `text.format`, with
 * the Auto format, because a format such as AAC or VobSub is what a track check reads, where a codec
 * ID such as A_AAC/MPEG4/LC/SBR or S_VOBSUB is not. The video track's Codec column goes, because its
 * Video Format column already says what it would.
 *
 * As in {@see V315TemplateCopiesTakeTheThirdFixes}, a preset is rewritten only when it has a
 * template's name and its config is the one an install holds of that template after schema steps 313 to 316,
 * compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes, because
 * any other preset is one a person made or changed. Every other column keeps its settings and its
 * place, and the name stays. The description stays too, except the Video Tracks and Audio Tracks
 * description the template shipped, which named the codecs and now names the formats. A starter
 * preset that follows its template is left to {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V317MediaTracksCopiesShowFormats implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';
    /**
     * By each template's name, the SHA-256 of the canonical text of the config an install holds of
     * it after schema steps 313 to 316: the template as 0.1.0-beta shipped it and as steps 314 and
     * 315 left it, and the template as step 315's version shipped it, which are the same.
     *
     * @var array<string, list<string>>
     */
    private const array SHIPPED_FORMS = [
        'Media Tracks' => ['2824f1b0af582367a4e86dbde1d7930dd4c1b92d3acfa7a2077e0d9edfa492f5'],
        'Video Tracks' => ['576d681f5124bca52245192025f0378a671a4ada883df6f1cf8ecefd597d7966'],
        'Audio Tracks' => ['ed946f73ab6480ff62e2f4c3bfe208ad02c969e3fad307cfa788d75fdf8b8259'],
        'Subtitle Tracks' => ['1dc12aeb8d9ff83acc9ee1a6803815a6b272756d4e7538bdd42a59a1ab07b7c1'],
    ];

    /**
     * The description each template now has, by the description it shipped with, which named the
     * codecs the presets no longer show.
     *
     * @var array<string, string>
     */
    private const array DESCRIPTIONS = [
        "Shows each file's video track, its format and codec, the container, the resolution, the bitrate, and the duration, for a screen too narrow for Media Tracks."
            => "Shows each file's video track, its format, the container, the resolution, the bitrate, and the duration, for a screen too narrow for Media Tracks.",
        "Shows each file's audio tracks with their titles, codecs, channels, languages, and Default and Forced flags, for a screen too narrow for Media Tracks."
            => "Shows each file's audio tracks with their titles, formats, channels, languages, and Default and Forced flags, for a screen too narrow for Media Tracks.",
    ];

    /**
     * What each column becomes by its key: its new key, label, and format, or null for a column
     * that goes.
     *
     * @var array<string, array{key?: string, label: string, format?: string}|null>
     */
    private const array COLUMNS = [
        'video.track_id' => ['label' => 'ID'],
        'video.codec_id' => null,
        'audio.codec_id' => ['key' => 'audio.format', 'label' => 'Format', 'format' => 'auto'],
        'text.codec_id' => ['key' => 'text.format', 'label' => 'Format', 'format' => 'auto'],
    ];

    public function targetVersion(): int
    {
        return 317;
    }

    public function describe(): string
    {
        return 'Showing the track formats in the unchanged Media Tracks, Video Tracks, Audio Tracks, and Subtitle Tracks presets saved from their templates';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin showing the track formats in the saved tracks column presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the track formats of the saved tracks column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info(($count === 1 ? 'A tracks column preset saved from its template shows' : $count . ' tracks column presets saved from their templates show') . ' the track formats the templates show, because nobody changed them.', $category);
        }

        return Result::success('The tracks column presets saved from their templates show the track formats, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged tracks column preset saved from its template and returns how many it
     * rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, description, config_json, source_json FROM ui_presets WHERE kind = 'column' AND name IN (:media, :video, :audio, :text) ORDER BY id",
            [
                ':media' => ['Media Tracks', SQLITE3_TEXT],
                ':video' => ['Video Tracks', SQLITE3_TEXT],
                ':audio' => ['Audio Tracks', SQLITE3_TEXT],
                ':text' => ['Subtitle Tracks', SQLITE3_TEXT],
            ],
            'Read the Media Tracks, Video Tracks, Audio Tracks, and Subtitle Tracks column presets',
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
            $description = RowCast::string($row['description'] ?? null);
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, description = :description, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$fixed, SQLITE3_TEXT],
                    ':description' => [self::DESCRIPTIONS[$description] ?? $description, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a tracks column preset with the track formats',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Showed the track formats in the unchanged tracks column presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config a preset takes, or null for a preset this step leaves as it is: one whose config is
     * not its template's form after step 316, and a starter preset that follows its template.
     */
    private static function fixed(string $name, string $stored, string $source): ?string
    {
        if (self::isFollowingStarter($source)) {
            return null;
        }
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !in_array(hash('sha256', V313TemplateCopiesTakeTheirFixes::canonical('column', $config)), self::SHIPPED_FORMS[$name] ?? [], true)) {
            return null;
        }

        return Json::encodeValue(self::withFormats($config), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The columns with each changed column in its place, a column that goes left out, and every other
     * column as it was.
     *
     * @param array<array-key, mixed> $columns
     * @return list<mixed>
     */
    private static function withFormats(array $columns): array
    {
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            if ($key === null || !array_key_exists($key, self::COLUMNS)) {
                $fixed[] = $column;
                continue;
            }
            $change = self::COLUMNS[$key];
            if ($change === null) {
                continue;
            }
            $fixed[] = array_merge($column, $change);
        }

        return $fixed;
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }
}
