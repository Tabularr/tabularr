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
 * v320 to v321: a People and Ratings, Plex Details, Jellyfin Details, or Emby Details column preset
 * saved from its template and never changed heads each rating column as a rating, as the templates
 * now do, in a column wide enough to show the whole header.
 *
 * People and Ratings headed its ratings IMDb and TMDB, which a person read as the title's IDs on
 * those sites, so its five ratings are IMDb Rating, TMDB Rating, Rotten Tomatoes Critics Rating,
 * Rotten Tomatoes Audience Rating, and Metacritic Rating. The media server templates headed the age
 * rating Rating and the audience's rating Audience, which are Content Rating and Audience Rating.
 *
 * As in {@see V318MediaTracksCopiesShowFormats}, a preset is rewritten only when it has a template's
 * name and its config is the one an install holds of that template after schema steps 313 to 320,
 * compared by the canonical text {@see V313TemplateCopiesTakeTheirFixes::canonical()} writes,
 * because any other preset is one a person made or changed. Every other column keeps its settings
 * and its place, and the name and the description stay. A starter preset that follows its template
 * is left to {@see \App\Web\Services\StarterPresetFollow}.
 */
final class V321RatingColumnsSayTheyAreRatings implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /**
     * By each template's name, the SHA-256 of the canonical text of the config an install holds of
     * it after schema steps 313 to 320: the template as 0.1.0-beta shipped it and as steps 313 to 315
     * left it, and the template as each later version shipped it, which are the same.
     *
     * @var array<string, list<string>>
     */
    private const array SHIPPED_FORMS = [
        'People and Ratings' => ['2a0e96f66c41425d6a3b1b98754386b31bc0bc85358011416e6968b9f0d2438c'],
        'Plex Details' => ['720366da8bd9cb1e3d5785f916e2d4011bc190805fe9fe59f4d9bcc1d6bda4bc'],
        'Jellyfin Details' => ['4a9af8720fd7909dafd74c93a1e7cba66c8e5e25241e3ac02dfd3a998fcdd33d'],
        'Emby Details' => ['fd5f8cc799ef25b488d2ad3059631fe69e82b4e02b6478fabd3721db637f86bd'],
    ];

    /**
     * The label and the width each rating column takes, by its key.
     *
     * @var array<string, array{label: string, width: string}>
     */
    private const array COLUMNS = [
        'title.rating_imdb' => ['label' => 'IMDb Rating', 'width' => '130px'],
        'title.rating_tmdb' => ['label' => 'TMDB Rating', 'width' => '130px'],
        'title.rating_rt_critic' => ['label' => 'Rotten Tomatoes Critics Rating', 'width' => '240px'],
        'title.rating_rt_audience' => ['label' => 'Rotten Tomatoes Audience Rating', 'width' => '260px'],
        'title.rating_metacritic' => ['label' => 'Metacritic Rating', 'width' => '150px'],
        'plex_title.content_rating' => ['label' => 'Content Rating', 'width' => '140px'],
        'plex_title.rating_audience' => ['label' => 'Audience Rating', 'width' => '150px'],
        'jellyfin_title.content_rating' => ['label' => 'Content Rating', 'width' => '140px'],
        'jellyfin_title.rating_audience' => ['label' => 'Audience Rating', 'width' => '150px'],
        'emby_title.content_rating' => ['label' => 'Content Rating', 'width' => '140px'],
        'emby_title.rating_audience' => ['label' => 'Audience Rating', 'width' => '150px'],
    ];

    public function targetVersion(): int
    {
        return 321;
    }

    public function describe(): string
    {
        return 'Heading the rating columns as ratings in the unchanged People and Ratings, Plex Details, Jellyfin Details, and Emby Details presets saved from their templates';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin heading the rating columns of the saved column presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the rating column headers of the saved column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info(($count === 1 ? 'A column preset saved from its template heads' : $count . ' column presets saved from their templates head') . ' its rating columns as ratings, as the templates do, because nobody changed them.', $category);
        }

        return Result::success('The column presets saved from their templates head their rating columns as ratings, or as a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Rewrites each unchanged column preset saved from one of the four templates and returns how many
     * it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json, source_json FROM ui_presets WHERE kind = 'column' AND name IN (:people, :plex, :jellyfin, :emby) ORDER BY id",
            [
                ':people' => ['People and Ratings', SQLITE3_TEXT],
                ':plex' => ['Plex Details', SQLITE3_TEXT],
                ':jellyfin' => ['Jellyfin Details', SQLITE3_TEXT],
                ':emby' => ['Emby Details', SQLITE3_TEXT],
            ],
            'Read the People and Ratings, Plex Details, Jellyfin Details, and Emby Details column presets',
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
                'Save a column preset with its rating columns headed as ratings',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Headed the rating columns as ratings in the unchanged column presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config a preset takes, or null for a preset this step leaves as it is: one whose config is
     * not its template's form after step 320, and a starter preset that follows its template.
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

        return Json::encodeValue(self::withRatingHeaders($config), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The columns with each rating column's new label and width, every column in its place, and
     * every other setting as it was.
     *
     * @param array<array-key, mixed> $columns
     * @return list<mixed>
     */
    private static function withRatingHeaders(array $columns): array
    {
        $fixed = [];
        foreach ($columns as $column) {
            $key = is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : null;
            $fixed[] = $key !== null && is_array($column) && isset(self::COLUMNS[$key]) ? array_merge($column, self::COLUMNS[$key]) : $column;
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
