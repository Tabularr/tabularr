<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Config\AppSettingsRepository;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Whether Fetch Other Orders owes the library its one run after an update.
 *
 * A version before {@see FIRST_FULL_SCAN_VERSION} fetched the other episode orders of a series
 * only when its files did not fit the aired order, so a library it scanned holds only the aired
 * order of most series. The first start after an update from such a version marks the run owed,
 * {@see FetchOtherOrdersCatchUpDuty} starts the task while it is owed, and a run that reaches its
 * end with an answer for every series settles it. A run that left series without an answer, because
 * TMDB or TVDB was down, did not answer in time, or was held by the connection monitor, keeps it
 * owed and sets when the task asks them again, and a run its time limit stopped keeps it owed with
 * no wait. A new install records no earlier version, and its first scan fetches every order, so it
 * owes nothing.
 */
class FetchOtherOrdersOwed
{
    /** The `app_settings` row that holds the mark, which is no setting a person changes. */
    public const string KEY = 'episode_orders.fetch_owed';

    /** The `app_settings` row that holds when the owed run asks again the series that had no answer, '' for no wait. */
    public const string ASK_AGAIN_KEY = 'episode_orders.fetch_owed_retry_at';

    /**
     * The first build whose library scans fetch every episode order of each series they find,
     * the develop commit that brought it, so every release and build before it owes the run.
     */
    public const string FIRST_FULL_SCAN_VERSION = '0.1.0.22228-beta';

    public function __construct(private readonly AppSettingsRepository $settings) {}

    /** Whether a start after the version given, '' for none, owes the run. */
    public static function owedAfter(string $lastSeen): bool
    {
        return $lastSeen !== '' && AppVersion::compare($lastSeen, self::FIRST_FULL_SCAN_VERSION) < 0;
    }

    /**
     * Marks the run owed where the version this install ran before is older than
     * {@see FIRST_FULL_SCAN_VERSION}.
     *
     * @return Result<bool> whether the run is owed now
     */
    public function markAfterUpdate(string $lastSeen): Result
    {
        if (!self::owedAfter($lastSeen)) {
            return Result::successWithBool(false, 'Scans of version ' . $lastSeen . ' fetched every episode order, so no run is owed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $marked = $this->settings->upsertRaw(self::KEY, '1');

        return $marked->isFailure()
            ? $marked
            : Result::successWithBool(true, NameMark::fromStars('*Fetch Other Orders* runs once, because version ') . $lastSeen . ' did not fetch every episode order in its scans.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<bool> whether the run is owed */
    public function owed(): Result
    {
        $row = $this->settings->getByKey(self::KEY);

        return $row->isFailure() ? $row : Result::successWithBool(Cast::toBool($row->getValue()['value'] ?? false), '', LogLevel::Debug);
    }

    /**
     * When the owed run asks again the series that had no answer, in the database's datetime
     * format, or '' when it waits for nothing.
     *
     * @return Result<string>
     */
    public function retryAt(): Result
    {
        $row = $this->settings->getByKey(self::ASK_AGAIN_KEY);

        return $row->isFailure() ? $row : Result::successWithString(Cast::toString($row->getValue()['value'] ?? ''), '', LogLevel::Debug);
    }

    /**
     * Keeps the run owed and asks again at this time, in the database's datetime format, because
     * the run left series without an answer.
     *
     * @return Result<bool> whether the row changed
     */
    public function askAgainAt(string $at): Result
    {
        return $this->settings->upsertRaw(self::ASK_AGAIN_KEY, $at);
    }

    /**
     * Settles the run, because a run reached its end.
     *
     * @return Result<bool> whether the mark changed
     */
    public function settle(): Result
    {
        return $this->settings->upsertRaw(self::KEY, '0');
    }
}
