<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerFileRecord;
use PHPUnit\Framework\TestCase;

final class MediaManagerFileRecordTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    /**
     * A real, fully-populated row, copied column-for-column out of the live
     * mediamanager_files table (id 330966). Every fixture below uses the shapes the sync
     * service actually writes: languages are bare names, custom formats are bare ids.
     *
     * @return array<string, mixed>
     */
    private function liveRowPopulated(): array
    {
        return [
            'id'                     => 330966,
            'media_file_id'          => 649938,
            'connection_id'          => 2,
            'service'                => 'radarr',
            'remote_file_id'         => '65824',
            'remote_added_at'        => '2024-08-12 05:02:19',
            'release_group'          => 'FraMeSToR',
            'languages_json'         => '["English"]',
            'quality_name'           => 'Remux-1080p',
            'quality_source'         => 'bluray',
            'quality_resolution'     => 1080,
            'custom_formats_json'    => '[38,53,7,14,96,88,17,60,22,147,68,79]',
            'custom_format_score'    => 627,
            'quality_cutoff_not_met' => 0,
            'edition'                => "Director's Cut",
            'created_at'             => '2026-08-13 05:38:02',
            'updated_at'             => '2026-08-13 05:38:02',
        ];
    }

    /**
     * A real sparse row (id 366225). Every nullable column actually null, which is the
     * common case: 359,000 of 630,000 live rows have no release_group at all.
     *
     * @return array<string, mixed>
     */
    private function liveRowSparse(): array
    {
        return [
            'id'                     => 366225,
            'media_file_id'          => 91,
            'connection_id'          => 5,
            'service'                => 'lidarr',
            'remote_file_id'         => '930980',
            'remote_added_at'        => '2025-09-04 03:45:31',
            'release_group'          => null,
            'languages_json'         => '[]',
            'quality_name'           => 'MP3-320',
            'quality_source'         => null,
            'quality_resolution'     => null,
            'custom_formats_json'    => '[]',
            'custom_format_score'    => 0,
            'quality_cutoff_not_met' => 0,
            'edition'                => null,
            'created_at'             => '2026-08-13 19:43:53',
            'updated_at'             => '2026-08-13 19:43:53',
        ];
    }

    public function testFromRowWithNormalValues(): void
    {
        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($this->liveRowPopulated()));

        $this->assertSame(330966, $record->id);
        $this->assertSame(649938, $record->mediaFileId);
        $this->assertSame(2, $record->connectionId);
        $this->assertSame('radarr', $record->service);
        $this->assertSame('65824', $record->remoteFileId);
        $this->assertSame('2024-08-12 05:02:19', $record->remoteAddedAt);
        $this->assertSame('FraMeSToR', $record->releaseGroup);
        $this->assertSame(['English'], $record->languages);
        $this->assertSame('Remux-1080p', $record->qualityName);
        $this->assertSame('bluray', $record->qualitySource);
        $this->assertSame(1080, $record->qualityResolution);
        $this->assertSame([38, 53, 7, 14, 96, 88, 17, 60, 22, 147, 68, 79], $record->customFormats);
        $this->assertSame(627, $record->customFormatScore);
        $this->assertFalse($record->qualityCutoffNotMet);
        $this->assertSame('2026-08-13 05:38:02', $record->createdAt);
        $this->assertSame('2026-08-13 05:38:02', $record->updatedAt);
        $this->assertSame("Director's Cut", $record->edition);
    }

    // edition. The column the model was missing until 2026-08-31

    public function testEditionIsReadWhenPopulated(): void
    {
        $row = $this->liveRowPopulated();
        $row['edition'] = 'Extended Cut';

        $this->assertSame('Extended Cut', self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->edition);
    }

    public function testEditionIsNullWhenTheColumnIsNull(): void
    {
        // All but about 700 of 630,000 live rows are in this state.
        $this->assertNull(self::assertSucceeded(MediaManagerFileRecord::fromRow($this->liveRowSparse()))->edition);
    }

    public function testEditionIsNullWhenTheColumnIsAbsentEntirely(): void
    {
        // A row map built before the addColumnIfMissing() migration ran.
        $row = $this->liveRowPopulated();
        unset($row['edition']);

        $this->assertNull(self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->edition);
    }

    public function testEditionIsNullWhenTheColumnIsAnEmptyString(): void
    {
        $row = $this->liveRowPopulated();
        $row['edition'] = '';

        $this->assertNull(self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->edition);
    }

    // languages / custom_formats. The *stored* shapes, not the API's

    /**
     * The sync service reduces languages to names and custom formats to ids before
     * writing. The model spent its unwired life declaring the API's nested shapes, which
     * no writer produces; these assert the shapes that are actually in the table.
     */
    public function testJsonColumnsDecodeToTheReducedStoredShapes(): void
    {
        $row = $this->liveRowPopulated();
        $row['languages_json'] = '["English","Japanese"]';
        $row['custom_formats_json'] = '[95,87,25]';

        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($row));

        $this->assertSame(['English', 'Japanese'], $record->languages);
        $this->assertSame([95, 87, 25], $record->customFormats);
    }

    /**
     * Defensive: a row written by the pre-2026-08-31 misunderstanding (or hand-edited)
     * carries objects rather than scalars. Those entries are dropped rather than
     * producing a list whose declared type is a lie.
     */
    public function testJsonEntriesOfTheWrongTypeAreDropped(): void
    {
        $row = $this->liveRowPopulated();
        $row['languages_json'] = '[{"name":"English"},"Japanese"]';
        $row['custom_formats_json'] = '[{"id":1},95]';

        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($row));

        $this->assertSame(['Japanese'], $record->languages);
        $this->assertSame([95], $record->customFormats);
    }

    public function testJsonColumnsAreEmptyForNullEmptyAndMalformedValues(): void
    {
        foreach ([null, '', '[]', 'not json', '{"a":1}'] as $value) {
            $row = $this->liveRowPopulated();
            $row['languages_json'] = $value;
            $row['custom_formats_json'] = $value;

            $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($row));

            $label = var_export($value, true);
            $this->assertSame([], $record->languages, "languages for {$label}");
            $this->assertSame([], $record->customFormats, "custom_formats for {$label}");
        }
    }

    // casts

    public function testNullableColumnsBecomeNull(): void
    {
        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($this->liveRowSparse()));

        $this->assertNull($record->releaseGroup);
        $this->assertNull($record->qualitySource);
        $this->assertNull($record->qualityResolution);
        $this->assertNull($record->edition);
        $this->assertSame([], $record->languages);
        $this->assertSame([], $record->customFormats);
        $this->assertSame(0, $record->customFormatScore);
    }

    public function testQualityCutoffNotMetIsTrueOnlyForOne(): void
    {
        foreach (['1', 1] as $truthy) {
            $row = $this->liveRowPopulated();
            $row['quality_cutoff_not_met'] = $truthy;
            $this->assertTrue(self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->qualityCutoffNotMet);
        }

        foreach (['0', 0, null, ''] as $falsy) {
            $row = $this->liveRowPopulated();
            $row['quality_cutoff_not_met'] = $falsy;
            $this->assertFalse(self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->qualityCutoffNotMet);
        }
    }

    public function testNumericStringsAreCoercedAndNonStringsStringified(): void
    {
        $row = $this->liveRowPopulated();
        $row['id'] = '50';
        $row['media_file_id'] = '100';
        $row['remote_file_id'] = 200;
        $row['quality_resolution'] = '720';
        $row['custom_format_score'] = '500';
        $row['created_at'] = 12345;
        $row['updated_at'] = 67890;

        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($row));

        $this->assertSame(50, $record->id);
        $this->assertSame(100, $record->mediaFileId);
        $this->assertSame('200', $record->remoteFileId);
        $this->assertSame(720, $record->qualityResolution);
        $this->assertSame(500, $record->customFormatScore);
        $this->assertSame('12345', $record->createdAt);
        $this->assertSame('67890', $record->updatedAt);
    }

    // toArray(). The diagnostic XML dump's wire shape

    /**
     * Key order is required: the XML dump renders attributes in array order, so
     * toArray() has to reproduce the table's column order.
     */
    public function testToArrayReproducesTheSelectStarColumnOrder(): void
    {
        $this->assertSame(
            array_keys($this->liveRowPopulated()),
            array_keys(self::assertSucceeded(MediaManagerFileRecord::fromRow($this->liveRowPopulated()))->toArray()),
        );
    }

    /**
     * The byte-identity pin for the FileMediaInfoController XML dump.
     *
     * The dump is `rowToXml($array)` either way, that renderer is untouched, so the
     * whole behavioral delta of wiring the model in is whether fromRow()->toArray()
     * reproduces the raw row it was built from. It does, for every column, with one
     * deliberate exception: quality_cutoff_not_met comes back as a real bool rather than
     * the stored int. The renderer prints bool true/false as "1"/"0" and int 1/0 as
     * "1"/"0", so the rendered attribute is identical either way. Asserted below.
     */
    public function testToArrayRoundTripsARealRowUnchanged(): void
    {
        foreach (['populated' => $this->liveRowPopulated(), 'sparse' => $this->liveRowSparse()] as $label => $row) {
            $roundTripped = self::assertSucceeded(MediaManagerFileRecord::fromRow($row))->toArray();

            $expected = $row;
            $expected['quality_cutoff_not_met'] = (bool) $row['quality_cutoff_not_met'];

            $this->assertSame($expected, $roundTripped, "round-trip of the {$label} row");
        }
    }

    /**
     * The one measured place the round-trip is NOT byte-identical: RowCast::nullableString()
     * trims, and 14,000 of 630,000 live rows carry a release_group with a trailing space
     * (Sonarr/Radarr emit e.g. "NEXT "). The dump now shows the trimmed name. This is
     * recorded as intended normalization rather than left to be discovered.
     */
    public function testReleaseGroupWhitespaceIsNormalizedAwayDeliberately(): void
    {
        $row = $this->liveRowPopulated();
        $row['release_group'] = 'NEXT ';

        $record = self::assertSucceeded(MediaManagerFileRecord::fromRow($row));

        $this->assertSame('NEXT', $record->releaseGroup);
        $this->assertSame('NEXT', $record->toArray()['release_group']);
    }
}
