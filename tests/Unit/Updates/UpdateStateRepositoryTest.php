<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppSettingsRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Updates\ReleaseArtifact;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Verifies update-state reads and independent persistence failures. */
final class UpdateStateRepositoryTest extends TestCase
{
    /** Verifies trimmed state values and absent-row defaults. */
    public function testStateValuesAreTrimmedAndMissingRowsStayEmpty(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => Result::successWithArray($key === 'updates.state.latest_version' ? [] : ['value' => "  value \n"], 'State read.'));
        $logger = new SpyLogger();
        $state = (new UpdateStateRepository($settings, new ResultHandler($logger)))->load();
        self::assertSame(['value', '', 'value', 'value', 'value', 'value', 'value', []], [$state->checkedAt, $state->latestVersion, $state->notesUrl, $state->error, $state->fileUrl, $state->fileSha256, $state->feedRefusal, $state->beforeYouUpdate]);
        self::assertCount(8, $logger->entries);
    }

    /** Failed state reads leave empty display values and log each failure with its origin. */
    public function testFailedStateReadsAreLoggedBeforeReturningEmptyValues(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => Result::databaseFailure('State read refused for ' . $key));
        $logger = new SpyLogger();
        $state = (new UpdateStateRepository($settings, new ResultHandler($logger)))->load();

        self::assertSame(['', '', '', '', '', '', 'This installation could not read whether the update feed passed its check.', []], [$state->checkedAt, $state->latestVersion, $state->notesUrl, $state->error, $state->fileUrl, $state->fileSha256, $state->feedRefusal, $state->beforeYouUpdate]);
        self::assertCount(8, $logger->entries);
        foreach (['last_checked_at', 'latest_version', 'notes_url', 'last_error', 'file_url', 'file_sha256', 'feed_refusal', 'before_you_update'] as $index => $key) {
            $entry = $logger->entries[$index];
            self::assertSame('State read refused for updates.state.' . $key, $entry['message']);
            self::assertSame(LogLevel::Error, $entry['level']);
            self::assertSame(UpdateStateRepository::class . ($key === 'feed_refusal' ? '::refusal' : '::read'), $entry['origin']);
        }
    }

    /** Verifies persistence attempts after an independent state write fails. */
    public function testEveryStateWriteRunsWhenOneWriteFails(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $calls = [];
        $settings->expects(self::exactly(7))->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$calls): Result {
            $calls[$key] = $value;
            return $key === 'updates.state.latest_version' ? Result::databaseFailure('Write refused.') : Result::success();
        });
        $result = (new UpdateStateRepository($settings, new ResultHandler(new SpyLogger())))->recordSuccess('2026-10-10 12:00:00', '9.0.0', 'https://example.test/notes', new ReleaseArtifact('https://example.test/a.deb', str_repeat('ab', 32), 10));
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(['updates.state.last_checked_at' => '2026-10-10 12:00:00', 'updates.state.latest_version' => '9.0.0', 'updates.state.notes_url' => 'https://example.test/notes', 'updates.state.file_url' => 'https://example.test/a.deb', 'updates.state.file_sha256' => str_repeat('ab', 32), 'updates.state.before_you_update' => '', 'updates.state.last_error' => ''], $calls);
    }
}
