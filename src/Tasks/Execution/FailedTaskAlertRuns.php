<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * The runs a {@see FailedTaskHealthCheck} item counts, and what dismissing that item does to them.
 *
 * An item counts the unreviewed error runs of its failure cause above its dismissal cursor. A
 * dismissal names the fingerprint the page rendered, so a run that failed after the render is
 * never reviewed by it. `tasks.health_dismiss_review` holds the remembered choice.
 */
final readonly class FailedTaskAlertRuns
{
    public const string SETTING_KEY = 'tasks.health_dismiss_review';

    public function __construct(
        private TaskJobRepository     $jobs,
        private NoticeRepository      $notices,
        private Config                $config,
        private AppSettingsRepository $appSettings,
    ) {}

    /** Whether `$key` is one of the two task failure items. */
    public function covers(string $key): bool
    {
        return array_key_exists($key, FailedTaskHealthCheck::CAUSES);
    }

    /** The stored choice, which is `Ask` until the user remembers one. */
    public function storedChoice(): HealthDismissReview
    {
        return HealthDismissReview::fromStored($this->config->settingString(self::SETTING_KEY));
    }

    /**
     * Stores the choice the dialog's Remember This Choice box carried.
     *
     * @return Result<bool> True when a row was written.
     */
    public function remember(HealthDismissReview $choice): Result
    {
        return $this->appSettings->upsertRaw(self::SETTING_KEY, $choice->value);
    }

    /**
     * The ids of the runs item `$key` counts up to `$throughId`, the fingerprint a page rendered.
     *
     * @return Result<list<int>>
     */
    public function runIds(string $key, int $throughId): Result
    {
        if (!$this->covers($key)) {
            /** @var Result<list<int>> $none */
            $none = Result::successWithArray([], 'Not a task failure item: ' . $key, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        $dismissals = $this->notices->all(NoticeKind::Health);
        if ($dismissals->isFailure()) {
            return $dismissals;
        }
        $dismissal = $dismissals->getValue()[$key] ?? null;
        $cursor = $dismissal === null ? 0 : (int) $dismissal->fingerprint;

        return $this->jobs->alertedFailureIds($cursor, $throughId, FailedTaskHealthCheck::CAUSES[$key]);
    }

    /**
     * Marks the runs item `$key` counts up to `$throughId` reviewed, with the source `health`.
     *
     * It runs before the dismissal moves the cursor, because the cursor is the lower bound.
     *
     * @return Result<int> The number of runs marked.
     */
    public function review(string $key, int $throughId): Result
    {
        $ids = $this->runIds($key, $throughId);
        if ($ids->isFailure()) {
            return $ids;
        }

        return $this->jobs->setReviewed($ids->getValue(), true, ReviewSource::Health);
    }
}
