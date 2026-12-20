<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\FileRecords;

use App\Connections\Servarr\FileRecords\FileRecordMerge;
use App\Connections\Servarr\FileRecords\ServarrNameReading;
use App\Core\Utils\Cast;
use App\MediaManager\FileRecords\FileRecordDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a new file name does not state stays the file's own, and what it states counts as it does today. */
final class FileRecordMergeTest extends TestCase
{
    private const array WEBDL = ['id' => 3, 'name' => 'WEBDL-1080p', 'source' => 'web', 'resolution' => 1080];
    private const array HDTV = ['id' => 9, 'name' => 'HDTV-1080p', 'source' => 'television', 'resolution' => 1080];
    private const array BLURAY_720 = ['id' => 6, 'name' => 'Bluray-720p', 'source' => 'bluray', 'resolution' => 720];
    private const array BLURAY_1080 = ['id' => 7, 'name' => 'Bluray-1080p', 'source' => 'bluray', 'resolution' => 1080];
    private const array HDTV_720 = ['id' => 4, 'name' => 'HDTV-720p', 'source' => 'television', 'resolution' => 720];
    private const array WEBDL_720 = ['id' => 5, 'name' => 'WEBDL-720p', 'source' => 'web', 'resolution' => 720];

    /** @param array{string, int, string, string, string} $wanted The quality, the revision, the languages, the group, and the edition. */
    #[DataProvider('names')]
    public function testTheRecordOfTheRenamedFile(?FileRecordDetails $read, ServarrNameReading $stated, array $wanted): void
    {
        $own = self::details(self::WEBDL, 2, ['German'], 'GRP', 'Extended');
        $qualities = [self::WEBDL, self::HDTV, self::BLURAY_720, self::BLURAY_1080, self::HDTV_720, self::WEBDL_720];
        $of = static fn(string $source, int $resolution): ?array => array_find($qualities, static fn(array $quality): bool => $quality['source'] === $source && $quality['resolution'] === $resolution);

        $merged = FileRecordMerge::of($own, $read, $stated, [['id' => 1, 'name' => 'English']], $of);

        self::assertSame($wanted, [$merged->qualityItself()['name'], $merged->revision()['version'], implode(',', array_map(static fn(array $language): string => Cast::toString($language['name'] ?? ''), $merged->languages)), $merged->releaseGroup, $merged->edition]);
    }

    /** @return iterable<string, array{FileRecordDetails|null, ServarrNameReading, array{string, int, string, string, string}}> */
    public static function names(): iterable
    {
        $kept = ['WEBDL-1080p', 2, 'German', 'GRP', 'Extended'];
        $scanned = self::details(self::HDTV, 1, ['English'], '');
        yield 'the name states nothing and a scan guessed' => [$scanned, new ServarrNameReading(), $kept];
        yield 'the name states nothing and no record was made' => [null, new ServarrNameReading(), $kept];
        yield 'the name states a group' => [self::details(self::HDTV, 1, ['English'], 'NEW'), new ServarrNameReading(releaseGroup: 'NEW'), ['WEBDL-1080p', 2, 'German', 'NEW', 'Extended']];
        yield 'the name states a group and no record was made' => [null, new ServarrNameReading(releaseGroup: 'NEW', edition: 'Theatrical'), ['WEBDL-1080p', 2, 'German', 'NEW', 'Theatrical']];
        yield 'the name states a quality' => [self::details(self::BLURAY_720, 1, ['English'], ''), new ServarrNameReading(self::BLURAY_720, true, true), ['Bluray-720p', 2, 'German', 'GRP', 'Extended']];
        yield 'the name states a quality, a proper, and a language' => [
            self::details(self::BLURAY_720, 2, ['English'], '', '', true),
            new ServarrNameReading(self::BLURAY_720, true, true, ['version' => 2, 'real' => 0, 'isRepack' => true], [['id' => 4, 'name' => 'Italian']]),
            ['Bluray-720p', 2, 'English', 'GRP', 'Extended'],
        ];
        yield 'no record was made, and the audio tracks have a language, as a scan would take it' => [null, new ServarrNameReading(languages: [['id' => 4, 'name' => 'Italian']]), ['WEBDL-1080p', 2, 'English', 'GRP', 'Extended']];
        yield 'the name states the resolution the file has, and a scan took it for television' => [$scanned, new ServarrNameReading(self::HDTV, false, true), $kept];
        yield 'the name states another resolution alone, so the source is the file\'s own' => [self::details(self::HDTV_720, 1, ['English'], ''), new ServarrNameReading(self::HDTV_720, false, true), ['WEBDL-720p', 2, 'German', 'GRP', 'Extended']];
        yield 'the name states a source alone, so the resolution is the file\'s own' => [null, new ServarrNameReading(self::BLURAY_720, true, false), ['Bluray-1080p', 2, 'German', 'GRP', 'Extended']];
        yield 'the name states a source alone and the scan read the resolution from the file' => [self::details(self::BLURAY_1080, 1, ['English'], ''), new ServarrNameReading(self::BLURAY_720, true, false), ['Bluray-1080p', 2, 'German', 'GRP', 'Extended']];
    }

    public function testAFileWithoutAQualityTakesTheOneTheNameStates(): void
    {
        $merged = FileRecordMerge::of(new FileRecordDetails(), null, new ServarrNameReading(self::HDTV_720, false, true), [], static fn(): null => null);

        self::assertSame('HDTV-720p', $merged->qualityItself()['name']);
    }

    /**
     * @param array<string, mixed> $quality
     * @param list<string> $languages
     */
    private static function details(array $quality, int $version, array $languages, string $group, string $edition = '', bool $isRepack = false): FileRecordDetails
    {
        $ids = ['English' => 1, 'German' => 3, 'Italian' => 4];

        return new FileRecordDetails(
            ['quality' => $quality, 'revision' => ['version' => $version, 'real' => 0, 'isRepack' => $isRepack]],
            array_map(static fn(string $name): array => ['id' => $ids[$name], 'name' => $name], $languages),
            $group,
            $edition,
        );
    }
}
