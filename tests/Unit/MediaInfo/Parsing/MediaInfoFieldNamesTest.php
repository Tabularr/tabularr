<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MediaInfoFieldNames;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaFieldColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the MediaInfo key map to the parser, the models, the schema and the column catalog,
 * so a task filter, the stored row and the manual name the same field the same way.
 */
final class MediaInfoFieldNamesTest extends TestCase
{
    /** The columns the app works out rather than reads from one MediaInfo key, per group. */
    private const array WORKED_OUT = [
        'general' => [],
        'video'   => ['stream_kind_order', 'resolution', 'language_normalized'],
        'audio'   => ['stream_kind_order', 'language_normalized', 'has_replay_gain'],
        'text'    => ['stream_kind_order', 'language_normalized'],
    ];

    /** The stored fields the column catalog leaves out, per group. */
    private const array STORED_NOT_COLUMNS = [
        'general' => ['unique_id'],
        'video'   => ['unique_id'],
        'audio'   => [],
        'text'    => [],
    ];

    /** The model properties no single MediaInfo key fills, per group, in constructor order. */
    private const array NOT_FROM_ONE_KEY = [
        'general' => ['id', 'mediaFileId', 'sourceMtime', 'sourceSize', 'mediainfoHash', 'mediainfoVersion', 'extra', 'misc', 'createdAt', 'updatedAt', 'parseSpeed', 'derivationVersion', 'waitsForRead', 'given'],
        'video'   => ['id', 'mediaFileId', 'streamKindOrder', 'languageNormalized', 'extra', 'misc', 'bitRateFigure', 'bitRateFigureSource', 'statisticsWriter', 'given'],
        'audio'   => ['id', 'mediaFileId', 'streamKindOrder', 'languageNormalized', 'extra', 'hasReplayGain', 'misc', 'given'],
        'text'    => ['id', 'mediaFileId', 'streamKindOrder', 'languageNormalized', 'extra', 'misc', 'given'],
    ];

    /** @return iterable<string, array{string}> */
    public static function trackKinds(): iterable
    {
        foreach (['general', 'video', 'audio', 'text'] as $group) {
            yield $group => [$group];
        }
    }

    #[DataProvider('trackKinds')]
    public function testEveryKeyLandsInItsModelPropertyAndStaysOutOfMisc(string $group): void
    {
        $map = MediaInfoFieldNames::forGroup($group);
        self::assertNotSame([], $map);

        $track = ['@type' => ucfirst($group)];
        foreach ($map as $key => $column) {
            $track[$key] = in_array($column, ['default', 'forced', 'is_streamable'], true) ? 'Yes' : '1';
        }
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))
            ->parse(['media' => ['track' => [$track]]], 1, 0, 0);
        $model = self::model($record, $group);
        $properties = get_object_vars($model);

        foreach ($map as $key => $column) {
            $property = MediaInfoFieldNames::property($column);
            self::assertArrayHasKey($property, $properties, sprintf('%s maps %s to %s, which the model lacks.', $group, $key, $column));
            self::assertNotNull($properties[$property], sprintf('The %s model does not read %s into %s.', $group, $key, $property));
            self::assertArrayNotHasKey($key, $model->misc, sprintf('%s lands in a column and in misc.', $key));
        }
    }

    /**
     * A property added to a model without a map entry would land in its column and in `misc`
     * both, and no task condition would read it, so each one is mapped or named here.
     */
    #[DataProvider('trackKinds')]
    public function testEveryModelPropertyIsMappedOrNamedAsNotFromOneKey(string $group): void
    {
        $model = match ($group) {
            'general' => MediaInfoGeneral::class,
            'video'   => MediaInfoVideo::class,
            'audio'   => MediaInfoAudio::class,
            default   => MediaInfoText::class,
        };
        $properties = array_map(
            static fn(\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod($model, '__construct'))->getParameters(),
        );
        $mapped = array_map(MediaInfoFieldNames::property(...), array_values(MediaInfoFieldNames::forGroup($group)));

        self::assertSame(self::NOT_FROM_ONE_KEY[$group], array_values(array_diff($properties, $mapped)));
    }

    #[DataProvider('trackKinds')]
    public function testEveryColumnIsInTheSchema(string $group): void
    {
        $db = self::freshSchema();
        $missing = [];
        foreach (MediaInfoFieldNames::forGroup($group) as $key => $column) {
            $table = MediaColumnReferenceCatalog::fieldTable($group, $column);
            if (!in_array(MediaFieldColumns::column($table, $column), self::columnsOf($db, $table), true)) {
                $missing[] = "{$key} names {$table}.{$column}";
            }
        }
        $db->close();

        self::assertSame([], $missing);
    }

    #[DataProvider('trackKinds')]
    public function testEveryCatalogColumnHasAKeyOrIsWorkedOut(string $group): void
    {
        $catalog = array_values(array_diff(MediaColumnReferenceCatalog::groupColumns()[$group], ['extra', 'misc']));
        $mapped = array_values(MediaInfoFieldNames::forGroup($group));

        self::assertSame([], array_values(array_diff($catalog, $mapped, self::WORKED_OUT[$group])), 'A column has no MediaInfo key. Map it, or name it worked out here and in the map\'s docblock.');
        self::assertSame(self::STORED_NOT_COLUMNS[$group], array_values(array_diff($mapped, $catalog)), 'A stored field is not a column. The field reference lists it as stored only.');
        foreach (self::WORKED_OUT[$group] as $column) {
            self::assertNull(MediaInfoFieldNames::keyFor($group, $column));
        }
    }

    public function testKeyForNamesTheMediaInfoKey(): void
    {
        self::assertSame('HDR_Format', MediaInfoFieldNames::keyFor('video', 'hdr_format'));
        self::assertSame('ID', MediaInfoFieldNames::keyFor('audio', 'track_id'));
        self::assertNull(MediaInfoFieldNames::keyFor('music', 'album'));
    }

    private static function model(MediaInfoRecord $record, string $group): MediaInfoGeneral|MediaInfoVideo|MediaInfoAudio|MediaInfoText
    {
        $model = match ($group) {
            'general' => $record->general,
            'video'   => $record->videoTracks[0] ?? null,
            'audio'   => $record->audioTracks[0] ?? null,
            default   => $record->textTracks[0] ?? null,
        };
        self::assertNotNull($model);

        return $model;
    }

    private static function freshSchema(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class))))->create();

        return $db;
    }

    /** @return list<string> */
    private static function columnsOf(SqliteConnection $db, string $table): array
    {
        $columns = [];
        $result = $db->query('PRAGMA table_info("' . $table . '")');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = RowCast::string($row['name'] ?? '');
        }
        $result->finalize();

        return $columns;
    }
}
