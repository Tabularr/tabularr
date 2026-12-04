<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\MediaTableRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTableRowTest extends TestCase
{
    #[DataProvider('explicitFlags')]
    public function testExplicitFlagsSurviveDynamicColumns(bool $exists, bool $stale): void
    {
        $model = MediaTableRow::fromRow(['exists' => !$exists, 'stale' => !$stale, 'col_test' => 42], $exists, $stale);

        self::assertArrayNotHasKey('exists', $model->extra);
        self::assertArrayNotHasKey('stale', $model->extra);
        self::assertSame(42, $model->toArray()['col_test']);
        self::assertSame($exists, $model->toArray()['exists']);
        self::assertSame($stale, $model->jsonSerialize()['stale']);

        $model->extra['exists'] = !$exists;
        $model->extra['stale'] = !$stale;
        self::assertSame($exists, $model->toArray()['exists']);
        self::assertSame($stale, $model->jsonSerialize()['stale']);

        $direct = new MediaTableRow(
            1,
            '',
            '',
            '',
            0,
            0,
            '',
            '',
            '',
            0.0,
            '',
            '',
            '',
            '',
            '',
            $exists,
            ['exists' => !$exists, 'stale' => !$stale],
            $stale,
        );
        self::assertSame($exists, $direct->toArray()['exists']);
        self::assertSame($stale, $direct->jsonSerialize()['stale']);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function explicitFlags(): iterable
    {
        yield 'existing fresh' => [true, false];
        yield 'existing stale' => [true, true];
        yield 'missing fresh' => [false, false];
        yield 'missing stale' => [false, true];
    }

    public function testSerializationCarriesEveryFixedFieldAndDynamicColumn(): void
    {
        $row = [
            'id' => 42,
            'filename' => 'fake.mkv',
            'file_path' => '/fake/fake.mkv',
            'file_extension' => 'mkv',
            'file_size' => 123456,
            'file_mtime' => 98765,
            'container' => 'Matroska',
            'video_codec' => 'HEVC',
            'resolution' => '1920x1080',
            'duration' => 42.5,
            'created_at' => '2026-10-01 12:00:00',
            'title' => 'Fake title',
            'basepath' => '/fake',
            'group_label' => 'Fake group',
            'media_type' => 'movie',
        ];
        $model = MediaTableRow::fromRow($row, false, true);
        $model->extra['col_fake'] = ['value' => 'extra'];
        $model->filterMatch = false;
        $expected = [...$row, 'exists' => false, 'stale' => true, 'filter_match' => false, 'col_fake' => ['value' => 'extra']];

        self::assertSame($expected, $model->toArray());
        self::assertSame($expected, $model->jsonSerialize());
        self::assertSame($expected, json_decode((string) json_encode($model), true));
    }

    public function testRowFactoryDefaultsToExistingAndFresh(): void
    {
        $model = MediaTableRow::fromRow([]);

        self::assertTrue($model->exists);
        self::assertFalse($model->stale);
        self::assertFalse((new MediaTableRow(1, '', '', '', 0, 0, '', '', '', 0.0, '', '', '', '', '', true, []))->stale);
    }

    public function testFromRowWithExistsTrue(): void
    {
        $row = [
            'id'             => 100,
            'filename'       => 'movie.mkv',
            'file_path'      => '/data/movies/movie.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 2147483648,
            'file_mtime'     => 1717200000,
            'container'      => 'Matroska',
            'video_codec'    => 'HEVC',
            'resolution'     => '1920x1080',
            'duration'       => 5400.5,
            'created_at'     => '2025-05-01 12:00:00',
            'title'          => 'Awesome Movie',
            'basepath'       => '/data/movies',
            'group_label'    => 'Movies',
            'media_type'     => 'movie',
        ];

        $rowModel = MediaTableRow::fromRow($row, true);

        $this->assertSame(100, $rowModel->id);
        $this->assertSame('movie.mkv', $rowModel->filename);
        $this->assertSame('/data/movies/movie.mkv', $rowModel->filePath);
        $this->assertSame('mkv', $rowModel->fileExtension);
        $this->assertSame(2147483648, $rowModel->fileSize);
        $this->assertSame(1717200000, $rowModel->fileMtime);
        $this->assertSame('Matroska', $rowModel->container);
        $this->assertSame('HEVC', $rowModel->videoCodec);
        $this->assertSame('1920x1080', $rowModel->resolution);
        $this->assertSame(5400.5, $rowModel->duration);
        $this->assertSame('2025-05-01 12:00:00', $rowModel->createdAt);
        $this->assertSame('Awesome Movie', $rowModel->title);
        $this->assertSame('/data/movies', $rowModel->basepath);
        $this->assertSame('Movies', $rowModel->groupLabel);
        $this->assertSame('movie', $rowModel->mediaType);
        $this->assertTrue($rowModel->exists);
        $this->assertSame([], $rowModel->extra);
    }

    public function testFromRowWithExistsFalse(): void
    {
        $row = [
            'id'             => 101,
            'filename'       => 'deleted.mkv',
            'file_path'      => '/data/movies/deleted.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 500000,
            'file_mtime'     => 1717200000,
            'container'      => '',
            'video_codec'    => '',
            'resolution'     => '',
            'duration'       => 0.0,
            'created_at'     => '2025-05-01 12:00:00',
            'title'          => '',
            'basepath'       => '/data/movies',
            'group_label'    => '',
            'media_type'     => '',
        ];

        $rowModel = MediaTableRow::fromRow($row, false);

        $this->assertSame(101, $rowModel->id);
        $this->assertFalse($rowModel->exists);
    }

    public function testFromRowWithExtraDynamicColumns(): void
    {
        $row = [
            'id'             => 200,
            'filename'       => 'episode.mkv',
            'file_path'      => '/data/tv/show.mkv',
            'file_extension' => 'mkv',
            'file_size'      => 1073741824,
            'file_mtime'     => 1717200000,
            'container'      => 'Matroska',
            'video_codec'    => 'AVC',
            'resolution'     => '1920x1080',
            'duration'       => 2700.0,
            'created_at'     => '2025-04-01 08:00:00',
            'title'          => 'TV Show',
            'basepath'       => '/data/tv',
            'group_label'    => 'Series',
            'media_type'     => 'episode',
            // Extra dynamic columns (e.g. mediainfo joins)
            'audio_codec'    => 'AAC',
            'subtitle_count' => 3,
            'bit_depth'      => '10',
        ];

        $rowModel = MediaTableRow::fromRow($row, true);

        $this->assertSame(200, $rowModel->id);
        $this->assertTrue($rowModel->exists);

        $this->assertSame(
            [
                'audio_codec'    => 'AAC',
                'subtitle_count' => 3,
                'bit_depth'      => '10',
            ],
            $rowModel->extra,
        );
    }

    public function testTypeCoercion(): void
    {
        $row = [
            'id'             => '999',
            'filename'       => 'test.avi',
            'file_path'      => '/data/test.avi',
            'file_extension' => 'avi',
            'file_size'      => '5242880',
            'file_mtime'     => '1717200000',
            'container'      => 'AVI',
            'video_codec'    => 'XVID',
            'resolution'     => '720x480',
            'duration'       => '3600.0',
            'created_at'     => '2025-01-01',
            'title'          => 'Test Title',
            'basepath'       => '/data',
            'group_label'    => '',
            'media_type'     => '',
        ];

        $rowModel = MediaTableRow::fromRow($row, false);

        $this->assertSame(999, $rowModel->id);
        $this->assertSame(5242880, $rowModel->fileSize);
        $this->assertSame(1717200000, $rowModel->fileMtime);
        $this->assertSame(3600.0, $rowModel->duration);
        $this->assertFalse($rowModel->exists);
    }

    public function testFromRowWithEmptyValues(): void
    {
        $row = [
            'id'             => 1,
            'filename'       => '',
            'file_path'      => '',
            'file_extension' => '',
            'file_size'      => 0,
            'file_mtime'     => 0,
            'container'      => '',
            'video_codec'    => '',
            'resolution'     => '',
            'duration'       => 0.0,
            'created_at'     => '',
            'title'          => '',
            'basepath'       => '',
            'group_label'    => '',
            'media_type'     => '',
        ];

        $rowModel = MediaTableRow::fromRow($row, true);

        $this->assertSame('', $rowModel->filename);
        $this->assertSame('', $rowModel->filePath);
        $this->assertSame(0, $rowModel->fileSize);
        $this->assertSame(0, $rowModel->fileMtime);
        $this->assertSame(0.0, $rowModel->duration);
        $this->assertTrue($rowModel->exists);
    }
}
