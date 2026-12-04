<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\SubtitleApply\PlanRefusal;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleFilePlanAdmissionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $planned = '';
    private string $other = '';

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('subtitle-plan-admission');
        $this->planned = $dir . '/Show - S01E04.en.srt';
        $this->other = $dir . '/Show - S01E05.en.srt';
        file_put_contents($this->planned, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        file_put_contents($this->other, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        clearstatcache();
    }

    public function testARunWithoutAPlanAdmitsEveryFile(): void
    {
        $admission = SubtitleFilePlanAdmissionFactory::withoutPlan();

        self::assertFalse($admission->isPlanRun());
        self::assertNull($admission->refusal($this->other));
        self::assertSame([], $admission->lineOverrides($this->other));
    }

    public function testARunWithAnotherTasksPlanIsNotASubtitlePlanRun(): void
    {
        $registry = new TaskPlanRegistry();
        $move = MovePlan::fromArray(['version' => 1, 'destination_dir' => dirname($this->planned) . '/moved', 'entries' => [['media_file_id' => 1, 'path' => $this->other]]]);
        self::assertTrue($move->isSuccess(), $move->getMessage());
        $registry->initialize($move->getValue(), []);

        $admission = new SubtitleFilePlanAdmission($registry, SubtitleFilePlanAdmissionFactory::reader());

        self::assertFalse($admission->isPlanRun());
        self::assertNull($admission->refusal($this->other));
    }

    public function testThePlannedFileIsAdmittedWithItsLineChoices(): void
    {
        $admission = $this->admission(['1000:abc' => 'keep']);

        self::assertTrue($admission->isPlanRun());
        self::assertNull($admission->refusal($this->planned));
        self::assertSame(['1000:abc' => 'keep'], $admission->lineOverrides($this->planned));
        self::assertSame([], $admission->lineOverrides($this->other));
    }

    public function testAFileThePlanDoesNotNameIsSkipped(): void
    {
        self::assertSame(PlanRefusal::NotPlanned, $this->admission()->refusal($this->other));
    }

    public function testAChangedFileIsSkipped(): void
    {
        $admission = $this->admission();
        file_put_contents($this->planned, "A longer body than before.\n", FILE_APPEND);
        clearstatcache();

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->planned));
    }

    public function testATouchedFileIsSkippedEvenWhenItsSizeIsTheSame(): void
    {
        $admission = $this->admission();
        touch($this->planned, (int) filemtime($this->planned) + 60);
        clearstatcache();

        self::assertSame(PlanRefusal::Changed, $admission->refusal($this->planned));
    }

    public function testADeletedFileIsSkippedAsUnreadable(): void
    {
        $admission = $this->admission();
        unlink($this->planned);
        clearstatcache();

        self::assertSame(PlanRefusal::Unreadable, $admission->refusal($this->planned));
    }

    public function testAPlanEntryWithLineChoicesSaysSo(): void
    {
        $admission = $this->admission(['1000:abc' => 'keep']);

        self::assertNull($admission->refusal($this->planned));
        self::assertTrue($admission->carriesLineChoices($this->planned));
        self::assertFalse($this->admission()->carriesLineChoices($this->planned));
        self::assertFalse(SubtitleFilePlanAdmissionFactory::withoutPlan()->carriesLineChoices($this->planned));
    }

    /** @param array<string, 'keep'|'remove'> $overrides */
    private function admission(array $overrides = []): SubtitleFilePlanAdmission
    {
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [[
            'video_id' => 4,
            'path' => $this->planned,
            'fingerprint' => ['size' => (int) filesize($this->planned), 'mtime' => (int) filemtime($this->planned)],
            'line_overrides' => $overrides,
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return SubtitleFilePlanAdmissionFactory::forPlan($plan->getValue());
    }

}
