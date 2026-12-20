<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\PlanRefusal;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class VideoSubtitlePlanAdmissionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $planned = '';
    private string $other = '';

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('video-plan-admission');
        $this->planned = $dir . '/Show - S01E04.mkv';
        $this->other = $dir . '/Show - S01E05.mkv';
        file_put_contents($this->planned, str_repeat('v', 64));
        file_put_contents($this->other, str_repeat('v', 64));
        clearstatcache();
    }

    public function testARunWithoutAPlanChangesWhatTheTaskSelects(): void
    {
        $admission = VideoSubtitlePlanAdmissionFactory::withoutPlan();

        self::assertFalse($admission->isPlanRun());
        self::assertNull($admission->refusal($this->other));
        self::assertFalse($admission->tracksMoved($this->other, self::tracks([2 => '1'])));
        self::assertNull($admission->plannedTracks($this->other));
    }

    /** A subtitle file plan belongs to the external tasks, so it narrows no video task. */
    public function testASubtitleFilePlanIsNotAVideoPlanRun(): void
    {
        $registry = new TaskPlanRegistry();
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [[
            'video_id' => 1,
            'path' => $this->other . '.en.srt',
            'fingerprint' => ['size' => 1, 'mtime' => 1],
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $registry->initialize($plan->getValue(), []);

        $admission = new VideoSubtitlePlanAdmission($registry, SubtitleFilePlanAdmissionFactory::reader());

        self::assertFalse($admission->isPlanRun());
        self::assertNull($admission->refusal($this->other));
        self::assertNull($admission->plannedTracks($this->other));
    }

    public function testThePlannedVideoIsAdmittedWithItsTracksAndTheirChoices(): void
    {
        $admission = $this->admission([
            ['stream_order' => 3, 'unique_id' => '444', 'line_overrides' => ['1000:abc' => 'remove']],
            ['stream_order' => 2, 'unique_id' => '333'],
        ]);

        self::assertTrue($admission->isPlanRun());
        self::assertNull($admission->refusal($this->planned));
        self::assertFalse($admission->tracksMoved($this->planned, self::tracks([2 => '333', 3 => '444', 4 => '555'])));

        $planned = $admission->plannedTracks($this->planned);
        self::assertNotNull($planned);
        self::assertSame([2, 3], $planned->streamOrders());
        self::assertSame(['1000:abc' => 'remove'], $planned->lineOverrides(self::track(3, '444')));
        self::assertSame([], $planned->lineOverrides(self::track(2, '333')));
    }

    public function testTheCuesOfAnEditAreGivenByTrackAndOnlyForThePlannedVideo(): void
    {
        $cue = ['start' => 1000, 'end' => 2000, 'text' => 'Edited', 'from' => '1000:abc'];
        $admission = $this->admission([['stream_order' => 3, 'unique_id' => '444', 'cues' => [$cue]], ['stream_order' => 2]]);

        self::assertEquals([3 => [new \App\MediaProcessing\Subtitles\Cues\EditedCue(1000, 2000, 'Edited', '1000:abc')]], $admission->editedCues($this->planned));
        self::assertSame([], $admission->editedCues($this->other));
        self::assertSame([], VideoSubtitlePlanAdmissionFactory::withoutPlan()->editedCues($this->planned));
    }

    public function testAVideoThePlanDoesNotNameIsSkipped(): void
    {
        self::assertSame(PlanRefusal::NotPlanned, $this->admission([['stream_order' => 2]])->refusal($this->other));
    }

    /** The plan is dated with the stored size and time, which a live stat must still match. */
    public function testAVideoThatChangedAfterItsPreviewIsSkipped(): void
    {
        $admission = $this->admission([['stream_order' => 2]]);
        file_put_contents($this->planned, 'grown', FILE_APPEND);

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->planned));
    }

    public function testAVideoThatIsGoneIsSkippedAsUnreadable(): void
    {
        $admission = $this->admission([['stream_order' => 2]]);
        unlink($this->planned);

        self::assertSame(PlanRefusal::Unreadable, $admission->refusal($this->planned));
    }

    public function testACachedTimestampDoesNotHideAVideoChange(): void
    {
        $admission = $this->admission([['stream_order' => 2]]);
        $mtime = (int) filemtime($this->planned);
        touch($this->planned, $mtime + 60);

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->planned));
    }

    public function testAPlannedTrackMissingFromTheVideoRefusesTheVideo(): void
    {
        self::assertTrue($this->admission([['stream_order' => 6, 'unique_id' => '666']])->tracksMoved($this->planned, self::tracks([2 => '333'])));
    }

    /** Another track now sits at the planned stream order, so the plan no longer applies. */
    public function testAPlannedTrackWithAnotherUniqueIdRefusesTheVideo(): void
    {
        self::assertTrue($this->admission([['stream_order' => 2, 'unique_id' => '333']])->tracksMoved($this->planned, self::tracks([2 => '999'])));
    }

    /** A container with no unique ids, such as MP4 read from MediaInfo, is matched by stream order alone. */
    public function testATrackWithoutAUniqueIdIsMatchedByStreamOrder(): void
    {
        $admission = $this->admission([['stream_order' => 2, 'unique_id' => null]]);

        self::assertFalse($admission->tracksMoved($this->planned, self::tracks([2 => ''])));
        self::assertFalse($this->admission([['stream_order' => 2, 'unique_id' => '333']])->tracksMoved($this->planned, self::tracks([2 => ''])));
    }

    /** @param list<array<string, mixed>> $tracks */
    private function admission(array $tracks): VideoSubtitlePlanAdmission
    {
        /** @var list<array{stream_order: int, unique_id?: string|null, line_overrides?: array<string, 'keep'|'remove'>}> $tracks */
        return VideoSubtitlePlanAdmissionFactory::forPlan(VideoSubtitlePlanAdmissionFactory::planFor($this->planned, $tracks));
    }

    /** @param array<int, string> $uidsByStreamOrder */
    private static function tracks(array $uidsByStreamOrder): SubtitleTrackCollection
    {
        $tracks = [];
        foreach ($uidsByStreamOrder as $streamOrder => $uid) {
            $tracks[] = self::track($streamOrder, $uid);
        }

        return new SubtitleTrackCollection($tracks);
    }

    private static function track(int $streamOrder, string $uid): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setStreamOrder($streamOrder);
        $track->setUid($uid);

        return $track;
    }

}
