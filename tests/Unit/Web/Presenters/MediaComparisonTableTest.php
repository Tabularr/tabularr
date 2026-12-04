<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\ByteFormatter;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;
use PHPUnit\Framework\TestCase;

/**
 * A comparison marks the value unlike most rows in a compared column, marks nothing on a tie,
 * leaves out a column no row has a value for, and codes each row by its episode or track.
 */
final class MediaComparisonTableTest extends TestCase
{
    /** The one AVC episode among HEVC ones is marked, and its mark names the usual value. */
    public function testTheMinorityValueIsMarkedWithTheUsualOne(): void
    {
        $files = [
            self::file(1, video: 'HEVC 1080p'),
            self::file(2, video: 'HEVC 1080p'),
            self::file(3, video: 'AVC 1080p'),
        ];

        $table = self::table($files, ['video']);

        self::assertSame([false, false, true], array_map(static fn(array $row): bool => $row['cells']['video']['odd'], $table->rows));
        self::assertSame('HEVC 1080p', $table->rows[2]['cells']['video']['usual']);
        self::assertSame('', $table->rows[0]['cells']['video']['usual']);
    }

    /** Two values that tie for most rows have no usual value, so neither is marked. */
    public function testATieMarksNothing(): void
    {
        $table = self::table([self::file(1, group: 'NTb'), self::file(2, group: 'FLUX')], ['release_group']);

        self::assertSame([false, false], array_map(static fn(array $row): bool => $row['cells']['release_group']['odd'], $table->rows));
    }

    /**
     * A film's extras are no versions of it, so the films alone decide the usual value, an extra
     * is never marked, and an extra shows its type where a release group goes.
     */
    public function testAFilmsExtrasShowTheirTypeAndAreNeverCompared(): void
    {
        $files = [
            self::file(1, video: 'HEVC 2160p', group: 'FLUX'),
            self::file(2, video: 'HEVC 2160p', group: 'FLUX'),
            self::file(3, video: 'AVC 1080p', group: 'featurette', extra: 'Featurette'),
            self::file(4, video: 'AVC 1080p', group: 'featurette', extra: 'Featurette'),
            self::file(5, video: 'AVC 1080p', group: 'trailer', extra: 'Trailer'),
        ];

        $table = self::table($files, ['video', 'release_group']);

        self::assertSame(['FLUX', 'FLUX', 'Featurette', 'Featurette', 'Trailer'], array_map(static fn(array $row): string => $row['cells']['release_group']['value'], $table->rows));
        foreach (['video', 'release_group'] as $key) {
            self::assertSame([false, false, false, false, false], array_map(static fn(array $row): bool => $row['cells'][$key]['odd'], $table->rows), $key);
        }
        $versions = self::table([...$files, self::file(6, video: 'AVC 1080p', group: 'NTb')], ['video']);
        self::assertTrue($versions->rows[5]['cells']['video']['odd']);
        self::assertSame('HEVC 2160p', $versions->rows[5]['cells']['video']['usual']);
    }

    /** A single row is unlike nothing, so it is never marked. */
    public function testASingleRowIsNeverMarked(): void
    {
        $table = self::table([self::file(1, video: 'HEVC 1080p')], ['video']);

        self::assertFalse($table->rows[0]['cells']['video']['odd']);
    }

    /** A file with no value in a compared column is marked when the others have one. */
    public function testAMissingValueAmongPresentOnesIsMarked(): void
    {
        $table = self::table([self::file(1, group: 'NTb'), self::file(2, group: 'NTb'), self::file(3)], ['release_group']);

        self::assertTrue($table->rows[2]['cells']['release_group']['odd']);
        self::assertSame('NTb', $table->rows[2]['cells']['release_group']['usual']);
    }

    /** A column no row has a value for is left out, and a column that is not compared marks nothing. */
    public function testAnEmptyColumnStillShowsAndSizeIsNotCompared(): void
    {
        $table = self::table([self::file(1, size: 1000), self::file(2, size: 1000), self::file(3, size: 5000)], ['size', 'subtitles']);

        self::assertSame([
            ['key' => 'size', 'label' => 'Size', 'compared' => false],
            ['key' => 'subtitles', 'label' => 'Subtitles', 'compared' => true],
        ], $table->columns);
        self::assertFalse($table->rows[2]['cells']['size']['odd']);
        self::assertSame(['value' => '', 'odd' => false, 'usual' => ''], $table->rows[0]['cells']['subtitles']);
    }

    /** Episodes code as `E01` or `E01-E02`, `S02E01` across seasons, and tracks by their number. */
    public function testRowsAreCodedByEpisodeOrTrack(): void
    {
        $files = [
            self::file(1, volume: 1, entries: [[1, 'Pilot']]),
            self::file(2, volume: 1, entries: [[2, 'Two'], [3, 'Three']]),
            self::file(3, volume: 2, entries: [[1, 'Return']]),
            self::file(4),
        ];

        $series = self::table($files, [], MediaKind::Series);
        self::assertSame(['E01', 'E02-E03', 'E01', ''], array_column($series->rows, 'code'));
        self::assertSame(['Pilot', 'Two / Three', 'Return', 'file4.mkv'], array_column($series->rows, 'title'));
        self::assertSame('Ep', $series->codeLabel);
        self::assertTrue($series->hasCodes);

        $spanning = MediaComparisonTable::build($files, [], 0, MediaKind::Series, new ByteFormatter(), null, withVolume: true);
        self::assertSame(['S01E01', 'S01E02-E03', 'S02E01', ''], array_column($spanning->rows, 'code'));

        $album = self::table([self::file(1, volume: 1, entries: [[3, 'Song']])], [], MediaKind::Music);
        self::assertSame('3', $album->rows[0]['code']);
        self::assertSame('#', $album->codeLabel);

        self::assertFalse(self::table([self::file(1)], [])->hasCodes);
    }

    /**
     * A selection across titles names each row's title before it, and codes each row by its
     * own title's kind, so an episode and a track side by side read as such.
     */
    public function testASelectionAcrossTitlesNamesEachRowsTitle(): void
    {
        $files = [
            self::file(1, volume: 2, entries: [[9, 'Cold Harbor']], titleName: 'Severance', titleKind: 'series'),
            self::file(2, volume: 1, entries: [[3, 'Song']], titleName: 'Deceptive Bends', titleKind: 'album'),
        ];

        $table = MediaComparisonTable::build($files, [], 0, null, new ByteFormatter(), null, withVolume: true);

        self::assertSame(['Severance · Cold Harbor', 'Deceptive Bends · Song'], array_column($table->rows, 'title'));
        self::assertSame(['S02E09', '3'], array_column($table->rows, 'code'));

        $oneTitle = MediaComparisonTable::build([$files[0]], [], 0, null, new ByteFormatter(), null, withVolume: true);
        self::assertSame(['Cold Harbor'], array_column($oneTitle->rows, 'title'));
    }

    public function testTheCurrentFilesRowIsFlagged(): void
    {
        $table = MediaComparisonTable::build([self::file(1), self::file(2)], [], 2, null, new ByteFormatter(), null);

        self::assertSame([false, true], array_column($table->rows, 'current'));
    }

    /** Season 0 of a series is Specials, and files outside every volume come as Other Files. */
    public function testVolumesAreLabeledAndCounted(): void
    {
        $files = [self::file(1, volume: 0), self::file(2, volume: 1), self::file(3, volume: 1), self::file(4)];

        self::assertSame(
            [
                ['volume' => 0, 'label' => 'Specials', 'count' => 1],
                ['volume' => 1, 'label' => 'Season 1', 'count' => 2],
                ['volume' => null, 'label' => 'Other Files', 'count' => 1],
            ],
            MediaComparisonTable::volumes($files, MediaKind::Series),
        );
    }

    /**
     * A comparison opens on the volume asked for, else the shown file's, else Season 1 rather
     * than the Specials before it, else the first there is.
     */
    public function testTheOpeningVolumeIsTheAskedTheFilesOrTheFirstNumberedOne(): void
    {
        $files = [self::file(1, volume: 0), self::file(2, volume: 1), self::file(3, volume: 2), self::file(4)];
        $volumes = MediaComparisonTable::volumes($files, MediaKind::Series);

        self::assertSame('2', MediaComparisonTable::openingVolume('2', $files, 1, $volumes));
        self::assertSame('none', MediaComparisonTable::openingVolume('', $files, 4, $volumes));
        self::assertSame('0', MediaComparisonTable::openingVolume('9', $files, 1, $volumes));
        self::assertSame('1', MediaComparisonTable::openingVolume('', $files, 0, $volumes));

        $specialsOnly = [self::file(1, volume: 0), self::file(2)];
        self::assertSame('0', MediaComparisonTable::openingVolume('', $specialsOnly, 0, MediaComparisonTable::volumes($specialsOnly, MediaKind::Series)));
        self::assertSame('', MediaComparisonTable::openingVolume('', [], 0, []));
    }

    /** A stored choice keeps the known columns, in the catalog's order. */
    public function testAStoredChoiceKeepsKnownColumnsInCatalogOrder(): void
    {
        self::assertSame(['size', 'audio'], MediaComparisonTable::chosenColumns(' audio, bogus,size'));
        self::assertSame([], MediaComparisonTable::chosenColumns(''));
        self::assertSame('ui.media_panel_selection_columns', MediaComparisonTable::settingKey(MediaComparisonTable::SELECTION));
        self::assertSame('ui.media_panel_episode_columns', MediaComparisonTable::settingKey(MediaComparisonTable::EPISODES));
    }

    /** The default audio track names the cell, with a count of the others; subtitles list each language once. */
    public function testAudioAndSubtitleLabels(): void
    {
        $file = self::file(1, tracks: [
            self::track(MediaComparisonTrack::AUDIO, 'JA', 'AAC 2.0'),
            self::track(MediaComparisonTrack::AUDIO, 'EN', 'EAC3 5.1', default: true),
            self::track(MediaComparisonTrack::AUDIO, 'EN', 'AC3 2.0'),
            self::track(MediaComparisonTrack::SUBTITLE, 'EN', 'SRT'),
            self::track(MediaComparisonTrack::SUBTITLE, 'EN', 'PGS'),
            self::track(MediaComparisonTrack::SUBTITLE, 'EN', 'SRT', title: 'English (SDH)'),
            self::track(MediaComparisonTrack::SUBTITLE, 'EN', 'SRT', forced: true),
            self::track(MediaComparisonTrack::SUBTITLE, '', 'PGS'),
        ]);

        self::assertSame('EN EAC3 5.1 +2', MediaComparisonTable::audioLabel($file));
        self::assertSame('EN, EN SDH, EN Forced, PGS', self::table([$file], ['subtitles'])->rows[0]['cells']['subtitles']['value']);
        self::assertSame('', MediaComparisonTable::audioLabel(self::file(2)));
    }

    /**
     * The columns the defaults leave off: each audio language once, the release facts, the
     * container from the name's extension, and the file name.
     */
    public function testTheExtraColumnsReadTheLanguagesReleaseFactsContainerAndName(): void
    {
        $file = self::file(1, tracks: [
            self::track(MediaComparisonTrack::AUDIO, 'JA', 'AAC 2.0'),
            self::track(MediaComparisonTrack::AUDIO, 'EN', 'EAC3 5.1', default: true),
            self::track(MediaComparisonTrack::AUDIO, 'JA', 'AC3 2.0'),
            self::track(MediaComparisonTrack::AUDIO, '', 'AAC 2.0'),
        ], quality: 'WEBDL-1080p', service: 'AMZN', edition: "Director's Cut");

        $cells = self::table([$file], ['audio_languages', 'quality', 'service', 'edition', 'container', 'filename'])->rows[0]['cells'];

        self::assertSame(
            ['JA, EN', 'WEBDL-1080p', 'AMZN', "Director's Cut", 'MKV', 'file1.mkv'],
            array_map(static fn(array $cell): string => $cell['value'], array_values($cells)),
        );
    }

    /** A file whose quality differs from the rest's is marked, as a release group would be. */
    public function testAnOddQualityIsMarked(): void
    {
        $table = self::table([
            self::file(1, quality: 'WEBDL-1080p'),
            self::file(2, quality: 'WEBDL-1080p'),
            self::file(3, quality: 'HDTV-720p'),
        ], ['quality']);

        self::assertSame([false, false, true], array_map(static fn(array $row): bool => $row['cells']['quality']['odd'], $table->rows));
    }

    public function testRuntimeReadsInHoursAndMinutes(): void
    {
        self::assertSame('57m', MediaComparisonTable::runtime(57 * 60.0));
        self::assertSame('1h 2m', MediaComparisonTable::runtime(62 * 60.0));
        self::assertSame('2h', MediaComparisonTable::runtime(7200.0));
        self::assertSame('', MediaComparisonTable::runtime(null));
        self::assertSame('', MediaComparisonTable::runtime(0.0));
    }

    /**
     * @param list<MediaComparisonFile> $files
     * @param list<string> $chosen
     */
    private static function table(array $files, array $chosen, ?MediaKind $kind = MediaKind::Series): MediaComparisonTable
    {
        return MediaComparisonTable::build($files, $chosen, 0, $kind, new ByteFormatter(), null);
    }

    /**
     * @param list<array{0: int, 1: string}> $entries
     * @param list<MediaComparisonTrack> $tracks
     */
    private static function file(
        int $id,
        string $video = '',
        string $group = '',
        int $size = 0,
        ?int $volume = null,
        array $entries = [],
        array $tracks = [],
        string $titleName = '',
        string $titleKind = '',
        string $extra = '',
        string $quality = '',
        string $service = '',
        string $edition = '',
    ): MediaComparisonFile {
        if ($video !== '') {
            $tracks[] = self::track(MediaComparisonTrack::VIDEO, '', $video);
        }

        return new MediaComparisonFile(
            $id,
            '/tv/Example/file' . $id . '.mkv',
            'file' . $id . '.mkv',
            $size,
            0,
            $volume,
            array_map(static fn(array $entry): array => ['number' => $entry[0], 'name' => $entry[1]], $entries),
            '',
            null,
            null,
            $group,
            $tracks,
            $titleName,
            $titleKind,
            $extra,
            $quality,
            $service,
            $edition,
        );
    }

    private static function track(string $kind, string $language, string $format, bool $default = false, bool $forced = false, string $title = ''): MediaComparisonTrack
    {
        return new MediaComparisonTrack($kind, $language, $format, $title, $default, $forced);
    }
}
