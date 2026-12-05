<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Services\CatalogTemplateFieldValueSource;
use PHPUnit\Framework\TestCase;

final class CatalogTemplateFieldValueSourceTest extends TestCase
{
    /** Deduplicated ids reach bounded queries and SQLite scalar values retain their types. */
    public function testBoundedQueriesAndScalarProjection(): void
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $query = $this->createMock(MediaTableQueryBuilder::class);
        $seen = [];
        $query->expects(self::exactly(2))->method('buildTemplateFieldValuesQuery')
            ->willReturnCallback(static function (array $ids, array $keys) use (&$seen): BuiltQuery {
                $seen[] = $ids;
                return new BuiltQuery('SELECT 7 AS media_file_id, NULL AS col_music_album, 1.25 AS col_general_duration, 42 AS col_file_file_size');
            });
        $source = new CatalogTemplateFieldValueSource($library, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $query);
        try {
            $result = $source->load([...range(1, 101), 1]);
            self::assertTrue($result->isSuccess());
            self::assertSame([range(1, 100), [101]], $seen);
            self::assertSame([7 => ['file.file_size' => 42, 'general.duration' => 1.25, 'music.album' => null]], $result->getValue());
            self::assertContains('music.album', CatalogTemplateFieldValueSource::enabledFieldKeys());
        } finally {
            $db->close();
        }
    }

    /**
     * A rename reads only the fields its template names, because reading every library field
     * took 5.7 seconds for 1,000 files, and a template that names none reads nothing.
     */
    public function testItReadsOnlyTheFieldsItIsAskedFor(): void
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $query = $this->createMock(MediaTableQueryBuilder::class);
        $asked = [];
        $query->expects(self::once())->method('buildTemplateFieldValuesQuery')
            ->willReturnCallback(static function (array $ids, array $keys) use (&$asked): BuiltQuery {
                $asked = $keys;
                return new BuiltQuery('SELECT 7 AS media_file_id, NULL AS col_music_album, 42 AS col_file_file_size');
            });
        $source = new CatalogTemplateFieldValueSource($library, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $query);
        try {
            $result = $source->load([7], ['music.album', 'file.file_path', 'nothing.here']);
            self::assertTrue($result->isSuccess());
            self::assertSame(['music.album'], $asked, 'A blocked field and an unknown one are not read.');
            self::assertSame([7 => ['music.album' => null]], $result->getValue());

            $none = $source->load([7], []);
            self::assertTrue($none->isSuccess());
            self::assertSame([], $none->getValue());
        } finally {
            $db->close();
        }
    }

    /**
     * A token prints what a person reads in the cell: a stored code as its name and a list of
     * names joined by commas, because a file name holds neither a code nor JSON.
     */
    public function testACodedValueIsItsNameAndAListIsItsNames(): void
    {
        $values = self::loadRow(
            "SELECT 3 AS media_file_id, 'source_id' AS col_themoviedb_title_match_method,
                '[\"Animation\",\"Comedy\"]' AS col_themoviedb_title_genres, '[]' AS col_themoviedb_title_spoken_languages,
                'not a list' AS col_themoviedb_title_origin_countries",
        );

        self::assertSame('Source ID', $values['themoviedb_title.match_method'] ?? null);
        self::assertSame('Animation, Comedy', $values['themoviedb_title.genres'] ?? null);
        self::assertSame('', $values['themoviedb_title.spoken_languages'] ?? null, 'An empty list prints nothing.');
        self::assertSame('not a list', $values['themoviedb_title.origin_countries'] ?? null, 'A value that is no list prints as stored.');
    }

    /** The sources a title's details came from print their names in the stored order, and never their counts. */
    public function testMetadataSourcesPrintTheirNames(): void
    {
        $values = self::loadRow("SELECT 3 AS media_file_id, '{\"radarr\":14,\"themoviedb\":6,\"mediainfo\":1}' AS col_title_metadata_sources");

        self::assertSame('Radarr, TMDB, File tags', $values['title.metadata_sources'] ?? null);
    }

    /** A media manager's upstream prints after the manager, as the column and the band's Metadata line show it. */
    public function testMetadataSourcesPrintAManagersUpstream(): void
    {
        $values = self::loadRow("SELECT 3 AS media_file_id, '{\"sonarr\":12,\"plex\":3}' AS col_title_metadata_sources");

        self::assertSame('Sonarr, TheTVDB, Plex', $values['title.metadata_sources'] ?? null);
    }

    /** A fact a provider answers as a word from a fixed set prints its name, and its list of networks the names. */
    public function testAProvidersFactsPrintTheirNames(): void
    {
        $values = self::loadRow(
            "SELECT 3 AS media_file_id, 5 AS col_themoviedb_title_series_kind, 0 AS col_thetvdb_entry_finale_kind,
                '[\"AMC\",\"BBC America\"]' AS col_themoviedb_title_networks, '[\"Sunday\"]' AS col_thetvdb_title_airs_days",
        );

        self::assertSame('Talk Show', $values['themoviedb_title.series_kind'] ?? null);
        self::assertSame('Not a Finale', $values['thetvdb_entry.finale_kind'] ?? null);
        self::assertSame('AMC, BBC America', $values['themoviedb_title.networks'] ?? null);
        self::assertSame('Sunday', $values['thetvdb_title.airs_days'] ?? null);
    }

    /**
     * A list of a provider's Details prints as the other lists do, its names joined by commas. An
     * item that joins several facts with commas of its own, as a release does, is set apart by a
     * semicolon, so the reader still sees where one item ends.
     */
    public function testAListOfAProvidersDetailsIsJoinedAsTheOtherListsAre(): void
    {
        $values = self::loadRow(
            "SELECT 3 AS media_file_id, 'heist | based on novel' AS col_themoviedb_details_keywords, 'Vince Gilligan' AS col_thetvdb_details_creators,
                '1999-10-15, US, Theatrical, R | 1999-11-11, DE, Theatrical' AS col_themoviedb_details_releases,
                'Emmy 2014: Best Drama, won | Emmy 2013: Best Drama, nominated' AS col_thetvdb_details_awards",
        );

        self::assertSame('heist, based on novel', $values['themoviedb_details.keywords'] ?? null);
        self::assertSame('Vince Gilligan', $values['thetvdb_details.creators'] ?? null);
        self::assertSame('1999-10-15, US, Theatrical, R; 1999-11-11, DE, Theatrical', $values['themoviedb_details.releases'] ?? null);
        self::assertSame('Emmy 2014: Best Drama, won; Emmy 2013: Best Drama, nominated', $values['thetvdb_details.awards'] ?? null);
    }

    /** Empty requests skip SQL and statement failures reach the caller. */
    public function testEmptyRequestsAndQueryFailures(): void
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $query = $this->createMock(MediaTableQueryBuilder::class);
        $query->expects(self::once())->method('buildTemplateFieldValuesQuery')->willReturn(new BuiltQuery('SELECT * FROM absent_table'));
        $source = new CatalogTemplateFieldValueSource($library, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $query);
        try {
            $empty = $source->load([]);
            self::assertTrue($empty->isSuccess());
            self::assertSame([], $empty->getValue());
            self::assertTrue($source->load([1])->isDatabaseFailure());
        } finally {
            $db->close();
        }
    }

    public function testLoadProjectsMusicAndEveryAudioTrack(): void
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($library, new SchemaDdlOperations($library, $logger)))->create();
        $db->exec("INSERT INTO media_files
            (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, '/Music/Daft Punk/Discovery/01 One More Time.flac',
                '01 One More Time.flac', 'flac', 1000, 123, '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, musicbrainz_recording_id)
            VALUES (1, 'Discovery', 'abc-123')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, sampling_rate)
            VALUES (1, 1, 48000), (1, 2, 96000)");

        $source = new CatalogTemplateFieldValueSource(
            $library,
            $logger,
            new SqliteRunnerFactory(),
            new MediaTableQueryBuilder(),
        );
        $result = $source->load([1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $values = $result->getValue()[1];
        self::assertSame('Discovery', $values['music.album']);
        self::assertSame('abc-123', $values['music.musicbrainz_recording_id']);
        self::assertSame('48000 | 96000', $values['audio.sampling_rate']);
        self::assertArrayNotHasKey('file.file_path', $values);
        self::assertArrayNotHasKey('general.extra', $values);
        self::assertArrayNotHasKey('calc_file.item_file_count', $values);
    }

    /**
     * The values the source reads for file 3 from a row `$select` answers.
     *
     * @return array<string, bool|float|int|string|null>
     */
    private static function loadRow(string $select): array
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $query = self::createStub(MediaTableQueryBuilder::class);
        $query->method('buildTemplateFieldValuesQuery')->willReturn(new BuiltQuery($select));
        try {
            $result = (new CatalogTemplateFieldValueSource($library, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $query))->load([3]);
            self::assertTrue($result->isSuccess(), $result->getMessage());

            return $result->getValue()[3] ?? [];
        } finally {
            $db->close();
        }
    }
}
