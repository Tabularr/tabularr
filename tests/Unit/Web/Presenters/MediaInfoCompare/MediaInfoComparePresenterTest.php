<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters\MediaInfoCompare;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\Staging\StagedOutputProbe;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\MediaInfoCompare\CompareField;
use App\Web\Presenters\MediaInfoCompare\CompareFieldCatalog;
use App\Web\Presenters\MediaInfoCompare\CompareLine;
use App\Web\Presenters\MediaInfoCompare\CompareMap;
use App\Web\Presenters\MediaInfoCompare\CompareRow;
use App\Web\Presenters\MediaInfoCompare\CompareSource;
use App\Web\Presenters\MediaInfoCompare\MediaInfoCompare;
use App\Web\Presenters\MediaInfoCompare\MediaInfoComparePresenter;
use App\Web\Presenters\StagedChangesPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedSettingsConfig;
use Tests\Support\MediaInfo\ReadsCompareProbes;

/**
 * The MediaInfo compare of real probe pairs: a track removal, a transcode, a reorder, a split
 * and a music retag, each read at its three levels, and the same curated view from a snapshot.
 */
final class MediaInfoComparePresenterTest extends TestCase
{
    use ReadsCompareProbes;

    public function testATrackRemovalListsTheRemovedSubtitlesAndTheOneThatMovedUp(): void
    {
        $compare = $this->compare('episode', ['removal']);
        $map = $compare->parts[0];

        self::assertSame([6, 4], [$map->beforeTracks, $map->afterTracks]);
        self::assertSame([
            'changed General  ',
            'same Video 1 1',
            'same Audio 2 2',
            'same Audio 3 3',
            'removed Subtitle 4 ',
            'moved Subtitle 5 4',
            'removed Subtitle 6 ',
        ], self::outline($map));
        self::assertSame([2, 0, 1, 1], [$map->count('removed'), $map->count('added'), $map->count('changed'), $map->count('moved')]);

        $general = $map->rows[0];
        self::assertSame(['Overall bit rate', 'File size', 'Writing application'], self::labels($general->changes));
        self::assertSame(['mkvmerge v90.0 64-bit', 'mkvmerge v103.0 64-bit'], self::values($general->changes[2]));
        self::assertSame([['Track', '5', '4']], array_map(static fn(CompareField $field): array => [$field->label, $field->before, $field->after], $map->rows[5]->changes));
        self::assertSame(DiffTone::Danger, $map->rows[4]->tone);
        self::assertNull($map->rows[4]->after);
        self::assertEquals(new CompareLine('English', ['VobSub', 'Signs'], ['Forced']), $map->rows[4]->before);
        self::assertEquals(new CompareLine('English', ['ASS', '254 cues', 'Dialogue'], ['Default']), $map->rows[5]->after);

        self::assertSame(['Subtitles removed', 'Size'], array_column($compare->summary, 'label'));
        self::assertSame(['English Signs VobSub forced', 'English DVD Subtitles (full) VobSub'], $compare->summary[0]['removed']);
    }

    public function testATranscodePairsEachReEncodedTrackWithTheOneItReplaced(): void
    {
        $map = $this->compare('clip', ['transcode'])->parts[0];

        self::assertSame([
            'changed General  ',
            'changed Video 1 1',
            'changed Audio 2 2',
            'same Audio 3 3',
            'removed Subtitle 4 ',
            'moved Subtitle 5 4',
            'moved Subtitle 6 5',
        ], self::outline($map));

        $video = $map->rows[1];
        self::assertEquals(new CompareLine('HEVC Main', ['704×400', '8-bit', '23.976 fps', '168 kb/s'], ['Default']), $video->before);
        self::assertEquals(new CompareLine('AVC Constrained Baseline', ['704×400', '8-bit', '23.976 fps', '629 kb/s'], ['Default']), $video->after);
        self::assertSame(['Format', 'Profile', 'Bit rate', 'Scan type'], self::labels($video->changes));

        $audio = $map->rows[2];
        self::assertSame(['HE-AAC (AAC)', 'Dolby Digital Plus (E-AC-3)'], self::values($audio->changes[0]));
        self::assertSame(['AAC 5.1', 'EAC3 5.1'], [$audio->before?->details[0], $audio->after?->details[0]]);
        self::assertNotContains('Channels', self::labels($audio->changes));
    }

    public function testAReorderMovesTracksAndChangesNoField(): void
    {
        $map = $this->compare('episode', ['reorder'])->parts[0];

        self::assertSame([
            'changed General  ',
            'same Video 1 1',
            'moved Audio 2 3',
            'moved Audio 3 2',
            'moved Subtitle 4 5',
            'moved Subtitle 5 4',
            'same Subtitle 6 6',
        ], self::outline($map));
        foreach (array_slice($map->rows, 1) as $row) {
            self::assertSame([], array_values(array_filter($row->fields, static fn(CompareField $field): bool => $field->changed())));
        }
    }

    public function testASplitComparesEachPartWithTheWholeOriginal(): void
    {
        $compare = $this->compare('episode', ['split-part1', 'split-part2']);

        self::assertTrue($compare->isSplit());
        self::assertCount(2, $compare->parts);
        [$first, $second] = $compare->parts;

        self::assertSame([
            'changed General  ',
            'same Video 1 1',
            'same Audio 2 2',
            'same Audio 3 3',
            'same Subtitle 4 4',
            'same Subtitle 5 5',
            'same Subtitle 6 6',
        ], self::outline($first));
        self::assertSame(['Duration', 'File size', 'Writing application'], self::labels($first->rows[0]->changes));

        // A part measures its own bit rate and cues, so they differ by design and change nothing.
        $video = self::field($first->rows[1], 'bit_rate');
        self::assertSame(['211 kb/s', '226 kb/s'], self::values($video));
        self::assertTrue($video->expected);
        self::assertSame(['254', '141'], self::values(self::field($first->rows[5], 'element_count')));

        // The second part's audio starts 18 ms late, which a reader is told.
        self::assertSame('changed Audio 2 2', self::outline($second)[2]);
        self::assertSame([['Delay', '0 ms', '18 ms']], array_map(static fn(CompareField $field): array => [$field->label, $field->before, $field->after], $second->rows[2]->changes));

        self::assertSame(['Split into', 'Size'], array_column($compare->summary, 'label'), 'a part is meant to be shorter');
        self::assertSame('2 parts', $compare->summary[0]['note']);
    }

    public function testAMusicRetagReadsInTheTagsRow(): void
    {
        $compare = $this->compare('track', ['retag']);
        $map = $compare->parts[0];

        self::assertSame(['changed General  ', 'changed Tags  ', 'same Audio 1 1'], self::outline($map));
        self::assertSame([false, false, true], array_map(static fn(CompareRow $row): bool => $row->isTrack(), $map->rows));
        $tags = $map->rows[1];
        self::assertEquals(new CompareLine('We Live in a Society by Flume & JPEGMAFIA', ['track 3 of 4', '2025']), $tags->before);
        self::assertSame(['Album artist', 'Artist', 'Genre'], self::labels($tags->changes));
        self::assertSame(['Flume & JPEGMAFIA', 'Flume'], self::values($tags->changes[1]));
        self::assertCount(8, $tags->fields);
        self::assertSame(['2025-05-02', '2025'], self::values(self::field($tags, 'recordedDate')));
        self::assertEquals(new CompareLine('FLAC 2.0', ['44.1 kHz', '767 kb/s']), $map->rows[2]->after);

        $byLabel = array_column($compare->summary, null, 'label');
        self::assertSame('3 of 8', $byLabel['Tags changed']['note']);
    }

    public function testASnapshotGivesTheSameMapAndCuratedFieldsWithoutAllFields(): void
    {
        foreach ([['episode', 'removal'], ['clip', 'transcode'], ['episode', 'reorder'], ['track', 'retag']] as [$beforeName, $afterName]) {
            $before = self::probe($beforeName);
            $after = [self::probe($afterName)];
            $trashed = $this->presenter()->present($before, $after, CompareSource::TrashedCopy);
            $snapshot = $this->presenter()->present(self::snapshotOf($before), $after, CompareSource::Snapshot);

            self::assertSame(self::outline($trashed->parts[0]), self::outline($snapshot->parts[0]), $beforeName . ' → ' . $afterName);
            self::assertSame($trashed->summary, $snapshot->summary, $beforeName . ' → ' . $afterName);
            foreach ($trashed->parts[0]->rows as $index => $row) {
                $kept = $snapshot->parts[0]->rows[$index];
                self::assertEquals($row->fields, $kept->fields, $beforeName . ' row ' . $index);
                self::assertEquals($row->before, $kept->before, $beforeName . ' row ' . $index);
                self::assertNotSame([], $row->extraFields);
                self::assertSame([], $kept->extraFields);
            }
        }
        self::assertFalse(CompareSource::Snapshot->hasAllFields());
    }

    public function testTheSummaryIsTheChangesPanelsRowsForTheSameFiles(): void
    {
        $before = self::probe('clip');
        $after = self::probe('transcode');
        $compare = $this->presenter()->present($before, [$after], CompareSource::TrashedCopy);

        $panel = $this->changes(true)->summary(null, $before, [StagedOutputProbe::fromRecord($after)], false, 3_401_865, 9_792_910);

        self::assertSame($panel['rows'], $compare->summary);
        self::assertSame($panel['footnote'], $compare->footnote);
        self::assertSame(['Video', 'Audio', 'Subtitles removed', 'Size'], array_column($compare->summary, 'label'), 'The re-encoded audio reads as one row, as the map pairs it.');
    }

    public function testAFlagOneContainerDoesNotStoreShowsButChangesNothing(): void
    {
        $mp4 = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080)],
            audioTracks: [new MediaInfoAudio(format: 'Opus', language: 'ja', channels: 2)],
        );
        $mkv = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080, default: true, forced: false)],
            audioTracks: [new MediaInfoAudio(format: 'Opus', language: 'ja', channels: 2, default: true, forced: false, delay: 0.0)],
        );

        $map = $this->presenter()->present($mp4, [$mkv], CompareSource::Stored)->parts[0];

        self::assertSame(['same', 'same'], [$map->rows[1]->kind, $map->rows[2]->kind], 'An MP4 stores no Default or Forced flag and no delay.');
        self::assertSame(['', 'Yes'], self::values(self::field($map->rows[1], 'default')), 'The field view still shows what each side has.');

        $unflagged = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'Opus', language: 'ja', channels: 2, default: false)]);
        $flagged = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'Opus', language: 'ja', channels: 2, default: true)]);
        self::assertSame('changed', $this->presenter()->present($unflagged, [$flagged], CompareSource::Stored)->parts[0]->rows[1]->kind, 'A flag both sides store still counts.');
    }

    public function testFormatsReadAsMediaInfoReportsThemWhenFriendlyLabelsAreOff(): void
    {
        $map = $this->presenter(false)->present(self::probe('clip'), [self::probe('transcode')], CompareSource::TrashedCopy)->parts[0];

        self::assertSame('E-AC-3 5.1', $map->rows[2]->after?->details[0]);
        self::assertSame('ASS', $map->rows[5]->after?->details[0]);
    }

    public function testAllFieldsListsTheRestWithLabelsFromTheirNames(): void
    {
        $map = $this->compare('clip', ['transcode'])->parts[0];
        $video = $map->rows[1];

        $labels = self::labels($video->extraFields);
        self::assertContains('Encoded library', $labels);
        self::assertContains('Format settings CABAC', $labels);
        self::assertContains('Color range', $labels);
        self::assertNotContains('Unique ID', $labels, 'a remux writes new track UIDs');
        self::assertNotContains('Format', $labels, 'a curated field is listed once');
        self::assertSame(['', 'No'], self::values(self::field($video, 'formatSettingsCabac')));
    }

    /** @param list<string> $after */
    private function compare(string $before, array $after): MediaInfoCompare
    {
        return $this->presenter()->present(
            self::probe($before),
            array_map(self::probe(...), $after),
            CompareSource::TrashedCopy,
        );
    }

    private function presenter(bool $friendlyLabels = true): MediaInfoComparePresenter
    {
        $config = new FixedSettingsConfig(['ui.mediainfo_friendly_labels' => $friendlyLabels]);

        return new MediaInfoComparePresenter(
            new CompareFieldCatalog(new LanguageUtils(), new ByteFormatter()),
            $this->changes($friendlyLabels),
            new LanguageUtils(),
            new ByteFormatter(),
            $config,
        );
    }

    private function changes(bool $friendlyLabels): StagedChangesPresenter
    {
        return new StagedChangesPresenter(new LanguageUtils(), new ByteFormatter(), new FixedSettingsConfig(['ui.mediainfo_friendly_labels' => $friendlyLabels]), \Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }

    /**
     * Each row as `kind section before after`.
     *
     * @return list<string>
     */
    private static function outline(CompareMap $map): array
    {
        return array_map(
            static fn(CompareRow $row): string => $row->kind . ' ' . $row->section . ' ' . $row->beforeNumber . ' ' . $row->afterNumber,
            $map->rows,
        );
    }

    /**
     * @param list<CompareField> $fields
     * @return list<string>
     */
    private static function labels(array $fields): array
    {
        return array_map(static fn(CompareField $field): string => $field->label, $fields);
    }

    /** @return array{string, string} */
    private static function values(CompareField $field): array
    {
        return [$field->before, $field->after];
    }

    private static function field(CompareRow $row, string $key): CompareField
    {
        foreach ([...$row->fields, ...$row->extraFields] as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }
        self::fail('No field ' . $key . ' on the ' . $row->section . ' row.');
    }
}
