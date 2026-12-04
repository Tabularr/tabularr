<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\SubtitleApply\PlanRefusal;
use App\Tasks\SubtitleApply\SubtitleEmbedPlanAdmission;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleEmbedPlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleEmbedPlanAdmissionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $video = '';
    private string $other = '';
    private string $srt = '';

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('embed-plan-admission');
        $this->video = $dir . '/Show - S01E04.mkv';
        $this->other = $dir . '/Show - S01E05.mkv';
        $this->srt = $dir . '/Show - 1x04.en.forced.srt';
        file_put_contents($this->video, str_repeat('v', 64));
        file_put_contents($this->other, str_repeat('v', 64));
        file_put_contents($this->srt, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        clearstatcache();
    }

    public function testARunWithoutAPlanEmbedsWhatTheTaskFinds(): void
    {
        $admission = SubtitleEmbedPlanAdmissionFactory::withoutPlan();

        self::assertFalse($admission->isPlanRun());
        self::assertNull($admission->refusal($this->video));
        self::assertNull($admission->sidecars($this->video));
    }

    public function testThePlannedVideoEmbedsThePlannedFilesWithTheirMarks(): void
    {
        $admission = $this->admission();

        self::assertTrue($admission->isPlanRun());
        self::assertNull($admission->refusal($this->video));
        self::assertSame(
            [['path' => $this->srt, 'extension' => 'srt', 'language' => 'en', 'forced' => true, 'hearing' => false]],
            $admission->sidecars($this->video),
            'A file matched by its episode number embeds although its name does not start with the video\'s.',
        );
    }

    public function testAVideoThePlanDoesNotNameIsSkipped(): void
    {
        self::assertSame(PlanRefusal::NotPlanned, $this->admission()->refusal($this->other));
    }

    public function testAChangedVideoOrFileIsSkippedWithTheReason(): void
    {
        $admission = $this->admission();
        file_put_contents($this->srt, 'changed', FILE_APPEND);

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->video));

        unlink($this->srt);
        self::assertSame(PlanRefusal::Unreadable, $admission->refusal($this->video));
    }

    public function testAVideoChangeRefusesUnchangedSidecars(): void
    {
        $admission = $this->admission();
        file_put_contents($this->video, 'changed', FILE_APPEND);
        clearstatcache();

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->video));
        unlink($this->video);
        self::assertSame(PlanRefusal::Unreadable, $admission->refusal($this->video));
    }

    public function testATimestampChangeInvalidatesACachedStat(): void
    {
        $admission = $this->admission();
        $mtime = (int) filemtime($this->srt);
        touch($this->srt, $mtime + 60);
        self::assertIsInt(filemtime($this->srt));
        touch($this->srt, $mtime + 120);

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->video));
    }

    public function testSidecarExtensionsAreLowercase(): void
    {
        $upper = dirname($this->srt) . '/Upper.en.SRT';
        rename($this->srt, $upper);
        $this->srt = $upper;

        $sidecars = $this->admission()->sidecars($this->video);
        self::assertNotNull($sidecars);
        self::assertArrayHasKey(0, $sidecars);
        self::assertSame('srt', $sidecars[0]['extension']);
    }

    private function admission(): SubtitleEmbedPlanAdmission
    {
        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [[
            'video_id' => 4,
            'path' => $this->video,
            'fingerprint' => ['size' => (int) filesize($this->video), 'mtime' => (int) filemtime($this->video)],
            'files' => [[
                'path' => $this->srt,
                'fingerprint' => ['size' => (int) filesize($this->srt), 'mtime' => (int) filemtime($this->srt)],
                'language' => 'en',
                'forced' => true,
            ]],
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return SubtitleEmbedPlanAdmissionFactory::forPlan($plan->getValue());
    }

}
