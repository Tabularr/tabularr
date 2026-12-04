<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters\MediaInfoCompare;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\History\MediaInfoSnapshotFields;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoText;
use App\Web\Presenters\MediaInfoCompare\CompareFieldCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The curated fields read only what a snapshot keeps, and "All fields" words the rest from
 * each property's name and type.
 */
final class CompareFieldCatalogTest extends TestCase
{
    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function curatedSections(): iterable
    {
        yield 'general' => [CompareFieldCatalog::GENERAL_PROPERTIES, MediaInfoSnapshotFields::GENERAL];
        yield 'video' => [CompareFieldCatalog::VIDEO_PROPERTIES, MediaInfoSnapshotFields::VIDEO];
        yield 'audio' => [CompareFieldCatalog::AUDIO_PROPERTIES, MediaInfoSnapshotFields::AUDIO];
        yield 'text' => [CompareFieldCatalog::TEXT_PROPERTIES, MediaInfoSnapshotFields::TEXT];
        yield 'tags' => [CompareFieldCatalog::TAG_PROPERTIES, MediaInfoSnapshotFields::MUSIC];
    }

    /**
     * @param list<string> $properties
     * @param list<string> $snapshotColumns
     */
    #[DataProvider('curatedSections')]
    public function testEveryCuratedFieldIsAColumnASnapshotKeeps(array $properties, array $snapshotColumns): void
    {
        foreach ($properties as $property) {
            $column = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $property));
            self::assertContains($column, $snapshotColumns, $property . ' would read as empty on a snapshot');
        }
    }

    public function testCuratedValuesReadAsTheFieldViewWordsThem(): void
    {
        $catalog = $this->catalog();

        $general = $catalog->general(new MediaInfoGeneral(fileSize: 1_556_214_201, duration: 1370.4, encodedApplication: "mkvmerge v96.0 ('It's My Life') 64-bit"));
        self::assertSame('1.45 GB (1,556,214,201 bytes)', $general['file_size']['value']);
        self::assertSame('22:50', $general['duration']['value']);
        self::assertSame('mkvmerge v96.0 64-bit', $general['encoded_application']['value']);

        $audio = $catalog->audio(new MediaInfoAudio(format: 'DTS', formatCommercialIfAny: 'DTS-HD Master Audio', channels: 6, samplingRate: 48000, language: 'en', default: true, delay: -0.042));
        self::assertSame('DTS-HD Master Audio (DTS)', $audio['format']['value']);
        self::assertSame('6 (5.1)', $audio['channels']['value']);
        self::assertSame('48.0 kHz', $audio['sampling_rate']['value']);
        self::assertSame('English', $audio['language']['value']);
        self::assertSame(['Yes', ''], [$audio['default']['value'], $audio['forced']['value']]);
        self::assertSame('-42 ms', $audio['delay']['value']);

        $text = $catalog->text(new MediaInfoText(serviceKind: 'HI', elementCount: 1210));
        self::assertSame(['Yes', '1,210'], [$text['hearing_impaired']['value'], $text['element_count']['value']]);
        self::assertSame('', $catalog->text(new MediaInfoText())['hearing_impaired']['value'], 'no service kind is not a No');
    }

    public function testAllFieldsLeaveOutTheCuratedAndTheBookkeepingProperties(): void
    {
        $extra = $this->catalog()->extra(
            new MediaInfoAudio(id: 4, mediaFileId: 7, streamOrder: 2, uniqueId: '1234', format: 'AAC', streamSize: 2_048_000, samplingCount: 66_150_000, bitRateMaximum: 256_000, extra: ['x' => 1]),
            CompareFieldCatalog::AUDIO_PROPERTIES,
        );

        self::assertArrayNotHasKey('id', $extra);
        self::assertArrayNotHasKey('uniqueId', $extra);
        self::assertArrayNotHasKey('streamOrder', $extra);
        self::assertArrayNotHasKey('extra', $extra);
        self::assertArrayNotHasKey('format', $extra);
        self::assertSame(['Stream size', '1.95 MB'], [$extra['streamSize']['label'], $extra['streamSize']['value']]);
        self::assertSame(['Sampling count', '66,150,000'], [$extra['samplingCount']['label'], $extra['samplingCount']['value']]);
        self::assertSame(['Bit rate maximum', '256 kb/s'], [$extra['bitRateMaximum']['label'], $extra['bitRateMaximum']['value']]);
        self::assertSame([], $this->catalog()->extra(null, []));
    }

    private function catalog(): CompareFieldCatalog
    {
        return new CompareFieldCatalog(new LanguageUtils(), new ByteFormatter());
    }
}
