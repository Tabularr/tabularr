<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\AppSettingsRepository;
use App\Core\Health\HealthSeverity;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Health\BulkDeletionGuardHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * The half of the refusal that makes it usable.
 *
 * Without this the guard turns a mass deletion into an install that silently declines to
 * apply its own config.json, which from the outside is indistinguishable from an install
 * where editing config.json does nothing at all.
 */
final class BulkDeletionGuardHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testNothingIsReportedWhenNoSyncHasBeenRefused(): void
    {
        self::assertSame([], $this->check([])->issues());
    }

    public function testARefusedSyncIsReportedWithBothCountsAndTheShare(): void
    {
        $issues = $this->check([
            'config_sync.blocked_affected'   => 136787,
            'config_sync.blocked_live_total' => 136994,
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame(BulkDeletionGuardHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('136,787', $issues[0]->message);
        self::assertStringContainsString('136,994', $issues[0]->message);
        self::assertStringContainsString('99.8%', $issues[0]->message);
        self::assertSame('/settings/status#health', $issues[0]->actionUrl, 'the user needs somewhere to go, not just a number');
    }

    /**
     * The message has to carry both ways out, because nothing in the input tells them
     * apart: a config.json that does not know this database, and a config.json that
     * really did drop those libraries. A save on the Libraries page is neither, because after a
     * restore it keeps what the person means to remove.
     */
    public function testTheMessageNamesBothAnswersAndNoSaveOnTheLibrariesPage(): void
    {
        $issues = $this->check([
            'config_sync.blocked_affected'   => 136787,
            'config_sync.blocked_live_total' => 136994,
        ])->issues();

        self::assertStringContainsString('This happens when config.json does not match the database, as it can after a restore. In the Health section of the ' . SettingsPath::Status->value . ' page', $issues[0]->message);
        self::assertStringContainsString('page, press Remove Held Libraries when the libraries were taken out of config.json on purpose, or press Keep Held Libraries when config.json is wrong', $issues[0]->message);
        self::assertStringContainsString("as it can be after a restore, and config.json then takes the libraries in Tabularr's database in place of its own.", $issues[0]->message);
        self::assertStringContainsString('correct the libraries in config.json', $issues[0]->message);
        self::assertStringContainsString('nothing was changed', $issues[0]->message);
        self::assertStringNotContainsString(SettingsPath::Libraries->value, $issues[0]->message);
    }

    /**
     * A zero counter is the retired record, not a refusal of nothing. The sync retires
     * these rows on completion, and a check that reported "0 files were not deleted"
     * would keep the topbar lit forever after the fault was fixed.
     */
    public function testAZeroedRecordIsNotReported(): void
    {
        self::assertSame([], $this->check([
            'config_sync.blocked_affected'   => 0,
            'config_sync.blocked_live_total' => 136994,
        ])->issues());
    }

    /**
     * Half a record, a count without its live total, is what a start stopped between the two writes
     * leaves. It holds the libraries, so it is a hold with its two answers rather than a check that
     * could not read, and the message gives the count it has and no share.
     */
    public function testAPartialRecordIsAHoldThatNamesItsCountAndBothAnswers(): void
    {
        $issues = $this->check(['config_sync.blocked_affected' => 136787])->issues();

        self::assertCount(1, $issues);
        self::assertSame(BulkDeletionGuardHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Libraries are on hold, because config.json would remove libraries', $issues[0]->title);
        self::assertStringContainsString('would take 136,787 indexed files out of the Media Table, so nothing was changed.', $issues[0]->message);
        self::assertStringContainsString('so it does not know how many files your libraries hold.', $issues[0]->message);
        self::assertStringContainsString('page, press Remove Held Libraries when the libraries were taken out of config.json on purpose, or press Keep Held Libraries when config.json is wrong', $issues[0]->message);
        self::assertStringContainsString('Either answer ends the hold.', $issues[0]->message);
        self::assertStringNotContainsString('%', $issues[0]->message);
        self::assertSame('/settings/status#health', $issues[0]->actionUrl);
    }

    /**
     * A hold record that does not read keeps Settings, Status from saying that no problem was
     * detected, because nobody knows then whether libraries are on hold.
     */
    public function testAnUnreadableSettingsStoreIsNotChecked(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::databaseFailure('app_settings unreadable'));

        self::assertNotChecked($this->checkOver($settings)->issues(), BulkDeletionGuardHealthCheck::KEY);
    }

    /** @param array<string, int> $stored */
    private function check(array $stored): BulkDeletionGuardHealthCheck
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(
            static fn(string $key): Result => Result::successWithArray(
                array_key_exists($key, $stored) ? ['value' => $stored[$key]] : [],
                '',
                LogLevel::Debug,
            ),
        );

        return $this->checkOver($settings);
    }

    private function checkOver(AppSettingsRepository $settings): BulkDeletionGuardHealthCheck
    {
        return new BulkDeletionGuardHealthCheck(new HeldConfigRemoval($settings, self::createStub(ResultHandler::class)));
    }
}
