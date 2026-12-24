<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Files\WritePolicy;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Web\Services\SubtitleManager\SubtitleActionRules;
use App\Web\Services\SubtitleManager\SubtitleSourceDetails;
use App\Web\Services\SubtitleManager\SubtitleTreePresenter;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Subtitles\SubtitleSourceBuilder;

final class SubtitleTreePresenterTest extends TestCase
{
    private const string VIDEO = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04 - The Tide Table.mkv';

    public function testAFileRowShowsItsEpisodeCodeAndTitleAndEachSubtitleInOrder(): void
    {
        $tree = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000);

        self::assertCount(1, $tree->videos);
        $video = $tree->videos[0];
        self::assertSame('S01E04', $video->code);
        self::assertSame('The Tide Table', $video->title);
        self::assertTrue($video->open, 'A scope of one video opens it.');
        self::assertFalse($video->detailsRead);
        self::assertSame('4 subtitles', $video->summary());
        self::assertSame(['.en.srt', 'Harbor.Lights.S01E04.eng.srt', 'English', 'English SDH'], array_map(static fn(SubtitleTreeTrack $track): string => $track->name, $video->tracks));
        self::assertSame('1 file, 4 subtitles', $tree->summary());
    }

    public function testATrackCarriesItsLanguageNameFlagsFormatAndEveryRefusal(): void
    {
        $tracks = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000)->videos[0]->tracks;

        self::assertSame(['en'], $tracks[0]->languageCodes);
        self::assertSame('English', $tracks[0]->languageName);
        self::assertSame('SRT', $tracks[0]->formatLabel);
        self::assertTrue($tracks[0]->external);
        self::assertSame(
            ['name' => '', 'clean' => '', 'fix' => '', 'edit' => '', 'spelling' => '', 'sync' => '', 'speech' => '', 'convert' => '', 'cover' => '', 'extract' => SubtitleActionRules::EXTRACT_EXTERNAL, 'embed' => '', 'trash' => ''],
            $tracks[0]->refusals,
            'An external file beside an MKV can be embedded into it, which the video path tells.',
        );
        self::assertSame(SubtitleActionRules::CONVERT_EMBEDDED_SRT, $tracks[2]->refusals['convert']);
        self::assertSame(SubtitleActionRules::EMBED_EMBEDDED, $tracks[2]->refusals['embed']);
        self::assertTrue($tracks[3]->imageBased);
        self::assertSame(SubtitleActionRules::IMAGE_BASED, $tracks[3]->refusals['clean']);
        self::assertSame(2, $tracks[2]->trackNumber, 'A track is numbered by its stream order, as the task reports name it.');
        self::assertSame('English, Track 2, English', $tracks[2]->chipTitle());
    }

    /**
     * A track a task wrote into a copy that waits in Staged Files says where it waits and what to do,
     * and never that Tesseract read it, which only a track read from pictures is.
     */
    public function testATrackOfACopyThatWaitsSaysItWaitsInTheCopy(): void
    {
        $track = (new SubtitleInventoryFactory())->waitingTrack(new WaitingVideoTrack(41, 4, self::VIDEO, '/tv/Harbor Lights/Season 01/.tmp/Harbor Lights - S01E04.mkv', 2, 'Converted from ASS', 'eng', 'en', 'srt', false, false, new SourceFingerprint(10, 1)));

        $statuses = $this->presenter()->present($this->inventory([$this->video([$track])]), 1000)->videos[0]->tracks[0]->statuses;

        self::assertSame([['kind' => 'waiting', 'label' => 'Waiting in Staged Files', 'title' => NameMark::fromStars(SubtitleTreePresenter::WAITING_TRACK)]], $statuses);
        self::assertStringNotContainsString('*', $statuses[0]['title'], 'A tooltip shows the names in their marks, never between asterisks.');
        self::assertSame('A task wrote this track into a copy of the video that waits in *Staged Files*. Correct it in the *Spelling* or the *Edit* step, then accept the copy on the *Staged Files* page.', SubtitleTreePresenter::WAITING_TRACK);
    }

    public function testAnExternalFileNotNamedAfterItsVideoSaysSoAndHowItMatched(): void
    {
        $tracks = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000)->videos[0]->tracks;

        self::assertSame(['name'], array_column($tracks[1]->statuses, 'kind'));
        self::assertStringEndsWith('It matched this video by S01E04 in the name.', $tracks[1]->statuses[0]['title']);
        self::assertSame([], $tracks[0]->statuses);
        self::assertSame(['image'], array_column($tracks[3]->statuses, 'kind'));
    }

    public function testATrackWithFewCuesForTheRuntimeIsMarkedUnlessItIsForced(): void
    {
        $video = $this->video([
            SubtitleSourceBuilder::embedded(4, self::VIDEO, cueCount: 31, uniqueId: '1', streamOrder: 2),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, cueCount: 31, uniqueId: '2', streamOrder: 3, forced: true),
        ]);

        $tracks = $this->presenter()->present($this->inventory([$video]), 1000)->videos[0]->tracks;

        self::assertSame(['few'], array_column($tracks[0]->statuses, 'kind'));
        self::assertSame([], $tracks[1]->statuses);
    }

    public function testTheReadDetailsFillTheCueCountAndReadsAsAndMarkTheChip(): void
    {
        $video = $this->tideTable();
        $external = $video->sources[0];
        $details = [4 => [
            $external->key() => SubtitleSourceDetails::read(new SourceFingerprint(4100, 1_700_000_500), 12, 'es'),
            $video->sources[1]->key() => SubtitleSourceDetails::unreadable(null, 'The storage holding it is not reachable.'),
        ]];

        $row = $this->presenter()->present($this->inventory([$video]), 1000, $details)->videos[0];

        self::assertTrue($row->detailsRead);
        self::assertSame(12, $row->tracks[0]->cueCount);
        self::assertTrue($row->tracks[0]->readsAsWarning);
        self::assertSame(['reads-as', 'few'], array_column($row->tracks[0]->statuses, 'kind'));
        self::assertSame('Reads as es', $row->tracks[0]->statuses[0]['label']);
        self::assertSame('Its text reads as Spanish.', $row->tracks[0]->statuses[0]['title']);
        self::assertSame('unreadable', $row->tracks[1]->statuses[0]['kind']);
        self::assertNull($row->tracks[1]->cueCount);
    }

    public function testAReadOnlyLibraryRefusesEveryActionWithItsReason(): void
    {
        $tree = (new SubtitleTreePresenter(new SubtitleActionRules(), FixedWritePolicy::readOnlyUnder(['/tv']), new LanguageUtils(), new SubtitleInventoryFactory()))
            ->present($this->inventory([$this->tideTable()]), 1000);

        foreach ($tree->videos[0]->tracks as $track) {
            self::assertSame(1, count(array_unique($track->refusals)));
            self::assertStringContainsString('read only', $track->refusals['name']);
        }
    }

    public function testTheLanguageFilterListsEveryLanguageOnceByName(): void
    {
        $video = $this->video([
            SubtitleSourceBuilder::external(4, '/tv/Show/Show - S01E04.fr.srt', 'fr'),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, language: 'de', uniqueId: '1'),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, language: '', uniqueId: '2', streamOrder: 3),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, language: 'fr', uniqueId: '3', streamOrder: 4),
        ]);

        $tree = $this->presenter()->present($this->inventory([$video]), 1000);

        self::assertSame(['fr' => 'French', 'de' => 'German', '??' => 'No language'], $tree->languages);
        self::assertSame([], $tree->videos[0]->tracks[2]->languageCodes);
    }

    /** A VobSub file with several languages is one row that names each, and the filter offers each of them. */
    public function testAFileWithSeveralLanguagesIsOneRowThatNamesEachAndTheFilterOffersEach(): void
    {
        $video = $this->video([SubtitleSourceBuilder::external(4, '/tv/Show/Show - S01E04.en.idx', 'en', fileLanguages: ['fr', 'de'])]);

        $tree = $this->presenter()->present($this->inventory([$video]), 1000);

        self::assertCount(1, $tree->videos[0]->tracks);
        self::assertSame(['fr' => 'French', 'de' => 'German'], $tree->languages);
        self::assertSame('French, German', $tree->videos[0]->tracks[0]->languageName);
        self::assertSame(['fr', 'de'], $tree->videos[0]->tracks[0]->languageCodes);
    }

    public function testTheShortIdIsStableAndDistinctPerSource(): void
    {
        $first = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000)->videos[0]->tracks;
        $again = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000)->videos[0]->tracks;

        $ids = array_map(static fn(SubtitleTreeTrack $track): string => $track->id, $first);
        self::assertSame($ids, array_map(static fn(SubtitleTreeTrack $track): string => $track->id, $again));
        self::assertCount(4, array_unique($ids));
        self::assertStringStartsWith('4-', $ids[0]);
    }

    public function testManyVideosOpenAndTheUnmatchedFilesAndNotesPassThrough(): void
    {
        $other = new VideoSubtitles(5, '/tv/Harbor Lights/Season 01/Harbor Lights - S01E05.mkv', 'Harbor Lights', [[1, 5]], '', null, new SourceFingerprint(1, 2), []);
        $unmatched = (new SubtitleInventoryFactory())->unmatched(
            '/tv/Harbor Lights/Season 01/Harbor.Lights.S01E06E07.srt',
            new SubtitleNameTags('srt', '', '', false, false, false, false),
            VideoMatch::unmatched(MatchOutcome::Ambiguous, 'The name holds two episodes, S01E06 and S01E07.'),
            null,
        );
        $inventory = new SubtitleInventory([$this->tideTable(), $other], [$unmatched], ['/tv/Harbor Lights/Season 01'], true);

        $tree = $this->presenter()->present($inventory, 2);

        self::assertTrue($tree->videos[0]->open);
        self::assertTrue($tree->videos[1]->open);
        self::assertSame('Harbor Lights', $tree->videos[1]->title, 'An episode with no name shows the title.');
        self::assertSame('No subtitles', $tree->videos[1]->summary());
        self::assertSame([['fileName' => 'Harbor.Lights.S01E06E07.srt', 'reason' => 'The name holds two episodes, S01E06 and S01E07.', 'opened' => false]], $tree->unmatched);
        self::assertTrue($this->presenter()->present($inventory, 2, openedPaths: ['/tv/Harbor Lights/Season 01/Harbor.Lights.S01E06E07.srt'])->unmatched[0]['opened']);
        self::assertSame(['/tv/Harbor Lights/Season 01'], $tree->unlistedFolders);
        self::assertTrue($tree->truncated);
        self::assertSame(2, $tree->limit);
    }

    public function testTheOpenedSubtitleFilesNameTheirRowsAndAVideoNamesNone(): void
    {
        $opened = '/tv/Harbor Lights/Season 01/Harbor.Lights.S01E04.eng.srt';

        $tree = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000, openedPaths: [$opened, self::VIDEO, '/tv/Elsewhere.srt']);

        self::assertSame([$tree->videos[0]->tracks[1]->id], $tree->openedIds);
        self::assertSame([], $this->presenter()->present($this->inventory([$this->tideTable()]), 1000)->openedIds);
    }

    public function testAnOpenedTrackNamesTheRowOfThatTrackAlone(): void
    {
        $tree = $this->presenter()->present($this->inventory([$this->tideTable()]), 1000, openedKeys: ['embedded:4:uid:555', 'embedded:9:uid:555', 'embedded:4:order:2']);

        self::assertSame([$tree->videos[0]->tracks[3]->id], $tree->openedIds);
    }

    public function testAnOpenedTrackAndAnOpenedFileAreBothCheckedInTheTreesOrder(): void
    {
        $tree = $this->presenter()->present(
            $this->inventory([$this->tideTable()]),
            1000,
            openedPaths: ['/tv/Harbor Lights/Season 01/Harbor.Lights.S01E04.eng.srt'],
            openedKeys: ['embedded:4:uid:333'],
        );

        self::assertSame([$tree->videos[0]->tracks[1]->id, $tree->videos[0]->tracks[2]->id], $tree->openedIds);
    }

    public function testAnOpenedVobSubDataFileNamesTheRowOfItsPair(): void
    {
        $video = $this->video([SubtitleSourceBuilder::external(4, '/tv/Show/Show - S01E04.idx')]);

        $tree = $this->presenter()->present($this->inventory([$video]), 1000, openedPaths: ['/tv/Show/Show - S01E04.sub']);

        self::assertSame([$tree->videos[0]->tracks[0]->id], $tree->openedIds);
    }

    public function testAnOpenedFileTwoVideosShareIsOpenedUnderTheFirst(): void
    {
        $path = '/tv/Show/Show - S01E04.en.srt';
        $copy = new VideoSubtitles(5, '/tv/Show/Show - S01E04.mp4', 'Show', [[1, 4]], '', null, new SourceFingerprint(1, 2), [SubtitleSourceBuilder::external(5, $path)]);

        $tree = $this->presenter()->present($this->inventory([$this->video([SubtitleSourceBuilder::external(4, $path)]), $copy]), 1000, openedPaths: [$path]);

        self::assertSame([$tree->videos[0]->tracks[0]->id], $tree->openedIds);
    }

    private function presenter(?WritePolicy $policy = null): SubtitleTreePresenter
    {
        return new SubtitleTreePresenter(new SubtitleActionRules(), $policy ?? FixedWritePolicy::readAndWrite(), new LanguageUtils(), new SubtitleInventoryFactory());
    }

    private function tideTable(): VideoSubtitles
    {
        return $this->video([
            SubtitleSourceBuilder::external(4, '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04 - The Tide Table.en.srt'),
            SubtitleSourceBuilder::external(4, '/tv/Harbor Lights/Season 01/Harbor.Lights.S01E04.eng.srt', 'en', MatchEvidenceKind::SeasonEpisode),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, uniqueId: '333', streamOrder: 2),
            SubtitleSourceBuilder::embedded(4, self::VIDEO, SubtitleFormat::Pgs, uniqueId: '555', streamOrder: 4, title: 'English SDH'),
        ]);
    }

    /** @param list<SubtitleSource> $sources */
    private function video(array $sources): VideoSubtitles
    {
        return new VideoSubtitles(4, self::VIDEO, 'Harbor Lights', [[1, 4]], 'The Tide Table', 3094.0, new SourceFingerprint(1000, 1_700_000_000), $sources);
    }

    /** @param list<VideoSubtitles> $videos */
    private function inventory(array $videos): SubtitleInventory
    {
        return new SubtitleInventory($videos, [], [], false);
    }
}
