<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;
use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleTrackState;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\SubtitleApply\SubtitleTrackEditPlanner;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\BuildsSubtitleApplyRouter;

final class SubtitleTrackEditPlannerTest extends TestCase
{
    use BuildsSubtitleApplyRouter;

    private const string VIDEO = '/tv/Show/Season 01/Show - S01E04.mkv';

    public function testTheEntryKeepsEveryStreamAndChangesOnlyThePlannedTrack(): void
    {
        $outcome = self::outcome(
            new SubtitleTrackState('en', false, false, false, false),
            new SubtitleTrackState('fr', true, false, false, false),
            new SubtitleNameChange(language: 'fr', role: SubtitleRoleChoice::Default),
        );

        $entry = $this->planner(self::record())->entry(4, self::VIDEO, [2 => $outcome]);

        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        $plan = TrackEditPlan::fromArray(['version' => 2, 'entries' => [$entry->getValue()]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $tracks = $plan->getValue()->entries()[0]->tracks;
        self::assertSame([StreamKind::Video, StreamKind::Audio, StreamKind::Text, StreamKind::Text], array_map(static fn($track): StreamKind => $track->streamKind, $tracks));
        self::assertSame(['11', '22', '333', '444'], array_map(static fn($track): ?string => $track->uid, $tracks));
        self::assertSame('fra', $tracks[2]->languageEdit);
        self::assertSame(TrackFlagEdit::On, $tracks[2]->flags['default']);
        self::assertSame(TrackFlagEdit::Off, $tracks[2]->flags['forced'], 'A chosen role writes both marks.');
        self::assertSame(TrackFlagEdit::Leave, $tracks[2]->flags['hearing_impaired'], 'A flag left on Keep is left.');
        self::assertSame('leave', $tracks[2]->titleEdit->operation);
        self::assertNull($tracks[3]->languageEdit);
        self::assertSame(['leave'], array_values(array_unique(array_map(static fn(TrackFlagEdit $edit): string => $edit->value, $tracks[3]->flags))));
        self::assertSame('leave', $tracks[3]->titleEdit->operation);
        self::assertSame('mkv', $plan->getValue()->entries()[0]->container);
    }

    public function testAChosenFlagIsWrittenWhateverMediaInfoReported(): void
    {
        $outcome = self::outcome(
            new SubtitleTrackState('en', false, false, true, false),
            new SubtitleTrackState('en', false, false, true, true),
            new SubtitleNameChange(sdh: SubtitleFlagChoice::On),
        );

        $entry = $this->planner(self::record())->entry(4, self::VIDEO, [3 => $outcome]);

        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        $plan = TrackEditPlan::fromArray(['version' => 2, 'entries' => [$entry->getValue()]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $track = $plan->getValue()->entries()[0]->tracks[3];
        self::assertSame(TrackFlagEdit::On, $track->flags['hearing_impaired']);
        self::assertSame(TrackFlagEdit::Leave, $track->flags['forced']);
        self::assertNull($track->languageEdit);
    }

    public function testEveryFlagAndTheTitleReachTheEntry(): void
    {
        $outcome = self::outcome(
            new SubtitleTrackState('en', false, false, false, false, original: true, title: 'English'),
            new SubtitleTrackState('en', false, false, false, false, visualImpaired: true, commentary: true, title: 'Commentary'),
            new SubtitleNameChange(ad: SubtitleFlagChoice::On, commentary: SubtitleFlagChoice::On, original: SubtitleFlagChoice::Off, title: 'Commentary'),
        );

        $entry = $this->planner(self::record())->entry(4, self::VIDEO, [2 => $outcome]);

        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        $plan = TrackEditPlan::fromArray(['version' => 2, 'entries' => [$entry->getValue()]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $track = $plan->getValue()->entries()[0]->tracks[2];
        self::assertSame(
            [TrackFlagEdit::On, TrackFlagEdit::On, TrackFlagEdit::Off, TrackFlagEdit::Leave, TrackFlagEdit::Leave],
            [$track->flags['visual_impaired'], $track->flags['commentary'], $track->flags['original'], $track->flags['default'], $track->flags['forced']],
        );
        self::assertSame(['set', 'Commentary'], [$track->titleEdit->operation, $track->titleEdit->value]);
    }

    public function testATrackTheStoredMediaInfoDoesNotHoldOrAMissingRecordFails(): void
    {
        $outcome = self::outcome(new SubtitleTrackState('en', false, false, false, false), new SubtitleTrackState('fr', false, false, false, false), new SubtitleNameChange(language: 'fr'));

        self::assertTrue($this->planner(self::record())->entry(4, self::VIDEO, [9 => $outcome])->isFailure());
        self::assertTrue($this->planner(null)->entry(4, self::VIDEO, [2 => $outcome])->isFailure());
    }

    public function testARemovalKeepsEveryOtherStreamAsItIs(): void
    {
        $entry = $this->planner(self::record())->removal(4, self::VIDEO, [3]);

        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        $plan = TrackEditPlan::fromArray(['version' => 2, 'entries' => [$entry->getValue()]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $tracks = $plan->getValue()->entries()[0]->tracks;
        self::assertSame(['11', '22', '333'], array_map(static fn($track): ?string => $track->uid, $tracks), 'Edit Tracks drops the stream the entry leaves out.');
        self::assertSame([0, 1, 2], array_map(static fn($track): int => $track->sourceStreamOrder, $tracks));
        self::assertNull($tracks[2]->languageEdit);
        self::assertSame(['leave'], array_values(array_unique(array_map(static fn(TrackFlagEdit $edit): string => $edit->value, $tracks[2]->flags))));
    }

    public function testARemovalOfATrackTheStoredMediaInfoDoesNotHoldFails(): void
    {
        self::assertTrue($this->planner(self::record())->removal(4, self::VIDEO, [2, 9])->isFailure());
        self::assertTrue($this->planner(null)->removal(4, self::VIDEO, [2])->isFailure());
    }

    public function testUnchangedTitlesStayExplicitAndContainersAreLowercase(): void
    {
        $state = new SubtitleTrackState('en', false, false, false, false, title: 'English');
        $outcome = self::outcome($state, $state, new SubtitleNameChange(title: 'English'));
        $entry = $this->planner(self::record())->entry(4, '/tv/Show.MKV', [2 => $outcome]);
        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        self::assertSame('mkv', $entry->getValue()['container']);
        self::assertTitleLeft($entry->getValue(), 0);
        self::assertTitleLeft($entry->getValue(), 2);

        $noTitle = self::outcome($state, new SubtitleTrackState('en', false, false, false, false, title: 'Other'), new SubtitleNameChange());
        $entry = $this->planner(self::record())->entry(4, self::VIDEO, [2 => $noTitle]);
        self::assertTrue($entry->isSuccess(), $entry->getMessage());
        self::assertTitleLeft($entry->getValue(), 2);

        $removed = $this->planner(self::record())->removal(4, self::VIDEO, [3]);
        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertTitleLeft($removed->getValue(), 2);
    }

    /** @param array<string, mixed> $entry */
    private static function assertTitleLeft(array $entry, int $index): void
    {
        $tracks = $entry['tracks'];
        self::assertIsArray($tracks);
        $track = $tracks[$index];
        self::assertIsArray($track);
        self::assertSame(['operation' => 'leave'], $track['title_edit']);
    }

    private static function record(): MediaInfoRecord
    {
        return self::mkvRecord(4, [
            ['stream_order' => 2, 'unique_id' => '333', 'format' => 'UTF-8', 'language' => 'en'],
            ['stream_order' => 3, 'unique_id' => '444', 'format' => 'UTF-8', 'language' => 'en', 'title' => 'English SDH'],
        ]);
    }

    private static function outcome(SubtitleTrackState $now, SubtitleTrackState $after, SubtitleNameChange $change): SubtitleNameOutcome
    {
        return new SubtitleNameOutcome('embedded:4:uid:333', $change, false, $now, $after, '', '', true, false, '');
    }

    private function planner(?MediaInfoRecord $record): SubtitleTrackEditPlanner
    {
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('findRecordByMediaFileId')->willReturn($record === null ? Result::success() : Result::successWithObject($record));
        $resultHandler = new ResultHandler(new SpyLogger());

        return new SubtitleTrackEditPlanner($repository, new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())), new LanguageUtils(), $resultHandler);
    }

    /** Edit Tracks refuses a file that gained a track since, so both entries list every track. */
    public function testALabelAndARemovalListEveryTrackTheyWereMadeFrom(): void
    {
        $outcome = self::outcome(new SubtitleTrackState('en', false, false, false, false), new SubtitleTrackState('fr', false, false, false, false), new SubtitleNameChange(language: 'fr'));
        $planner = $this->planner(self::record());

        foreach ([$planner->entry(4, self::VIDEO, [2 => $outcome]), $planner->removal(4, self::VIDEO, [2])] as $entry) {
            $plan = TrackEditPlan::fromArray(['version' => 2, 'entries' => [$entry->getValue()]]);
            self::assertTrue($plan->isSuccess(), $plan->getMessage());
            $source = $plan->getValue()->entries()[0]->source;
            self::assertSame(['11', '22', '333', '444'], array_column($source, 'uid'));
            self::assertSame([0, 1, 2, 3], array_column($source, 'streamOrder'));
        }
    }
}
