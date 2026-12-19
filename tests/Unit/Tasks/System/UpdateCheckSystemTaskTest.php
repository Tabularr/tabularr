<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Updates\ThrowawaySigningKey;

/** Pins update-check outcomes and the progress messages consumed by the monitor. */
final class UpdateCheckSystemTaskTest extends TestCase
{
    public function testValidationAcceptsTheSystemContext(): void
    {
        $rows = [];
        $calls = [];
        $result = $this->task('', '', 200, $rows, $calls)->validate($this->context());
        self::assertSame([true, 'Input validated.', LogLevel::Debug, 'UpdateCheckSystemTask', []], [
            $result->isSuccess(), $result->getMessage(), $result->getLogLevel(), $result->getCategory(), $calls,
        ]);
    }

    /** An unconfigured feed completes without recording a check. */
    public function testUnconfiguredFeedCompletesWithoutARequestOrStateWrite(): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $message = 'No update feed is configured, so there is nothing to check.';
        $result = $this->task('', '', 200, $rows, $calls)->execute($this->context(), $this->reporter($events));
        self::assertSame([true, 'UpdateCheckSystemTask', ['completed', $message, false], [['running', 100, $message, null, 'info']], [], []], [
            $result->isSuccess(), $result->getCategory(), $this->outcome($result), $events, $calls, $rows,
        ]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function releases(): iterable
    {
        yield 'available' => ['9.9.9-beta', true];
        yield 'current' => [AppVersion::full(), false];
        yield 'older' => ['0.0.1-beta', false];
    }

    /**
     * The terminal message distinguishes a new release from an unchanged installation, and a build
     * newer than every release is called newer than the newest release rather than a release.
     */
    #[DataProvider('releases')]
    public function testSuccessfulChecksReportWhetherTheFindingIsNotable(string $version, bool $notable): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $body = json_encode(['schema' => 1, 'channels' => [AppVersion::channelKey() => [
            'version' => $version, 'released' => '2026-09-01', 'notes_url' => 'https://host.test/notes',
        ]]], JSON_THROW_ON_ERROR);
        $result = $this->task('https://host.test/feed', $body, 200, $rows, $calls)->execute($this->context(), $this->reporter($events));
        $message = match (true) {
            $notable                        => 'Update available: ' . $version . ' (this installation runs ' . AppVersion::full() . ').',
            $version === AppVersion::full() => AppVersion::full() . ' is the newest release on the ' . AppVersion::channelKey() . ' channel.',
            default                         => AppVersion::full() . ' is newer than ' . $version . ', the newest release on the '
                . AppVersion::channelKey() . ' channel.',
        };
        self::assertSame([true, $message, 'UpdateCheckSystemTask', ['completed', $message, $notable], [
            ['running', 10, 'Reading the release feed...', null, 'info'], ['running', 100, $message, null, 'info'],
        ], ['https://host.test/feed'], $version, ''], [
            $result->isSuccess(), $result->getMessage(), $result->getCategory(), $this->outcome($result), $events, $calls,
            $rows['updates.state.latest_version'] ?? null, $rows['updates.state.last_error'] ?? null,
        ]);
    }

    /**
     * Only a check that finds a new version brings news a person acts on, which raises a desktop
     * notification for a run nobody started, so the daily check that finds the same version
     * raises none.
     */
    #[DataProvider('releases')]
    public function testOnlyACheckThatFindsANewVersionBringsNews(string $version, bool $news): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $body = json_encode(['schema' => 1, 'channels' => [AppVersion::channelKey() => [
            'version' => $version, 'released' => '2026-09-01', 'notes_url' => 'https://host.test/notes',
        ]]], JSON_THROW_ON_ERROR);
        $result = $this->task('https://host.test/feed', $body, 200, $rows, $calls)->execute($this->context(), $this->reporter($events));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertSame($news, $outcome->bringsNews());
    }

    /** @return iterable<string, array{string, int, string, ?FailureCause}> */
    public static function failures(): iterable
    {
        yield 'timeout' => ['', 0, 'Update check failed: The update feed could not be reached, so the newest release is unknown.', FailureCause::Internet];
        yield 'HTTP error' => ['', 503, 'Update check failed: Could not read the update feed at https://host.test/feed: HTTP 503', null];
        yield 'invalid JSON' => ['{', 200, 'Update check failed: The update feed is not signed, so nothing it says is used.', null];
    }

    /**
     * Feed failures reach the monitor with the service's reason, and an offline check with
     * the internet as its cause, which the job row keeps for Settings, Status.
     */
    #[DataProvider('failures')]
    public function testCheckFailureEndsWithFailedProgressAndPreservesTheReason(string $body, int $status, string $message, ?FailureCause $cause): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $result = $this->task('https://host.test/feed', $body, $status, $rows, $calls)->execute($this->context(), $this->reporter($events));
        self::assertSame([false, ResultSubtype::CommandFailure, 'UpdateService', $message, $cause, [
            ['running', 10, 'Reading the release feed...', null, 'info'], ['failed', 100, $message, null, 'error'],
        ]], [$result->isSuccess(), $result->getSubtype(), $result->getCategory(), $result->getMessage(), $result->getFailureReason(), $events]);
    }

    /** The schedule asks again tomorrow, so a broken feed ends its run quietly every day. */
    #[DataProvider('failures')]
    public function testAScheduledCheckThatFailsCompletesWithTheReason(string $body, int $status, string $message, ?FailureCause $cause): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $context = new TaskExecutionContext(83, TaskKeys::of(UpdateCheckSystemTask::class), [], [], null, triggerSource: ScheduledTaskLauncher::TRIGGER_SCHEDULE);
        $result = $this->task('https://host.test/feed', $body, $status, $rows, $calls)->execute($context, $this->reporter($events));

        self::assertSame([true, LogLevel::Info, ['completed', $message, false], ['running', 100, $message, null, 'info']], [
            $result->isSuccess(), $result->getLogLevel(), $this->outcome($result), $events[1],
        ]);
        self::assertNotSame('', $rows['updates.state.last_error']);
        self::assertNull($result->getFailureReason(), $cause === null ? '' : 'A completed run has no cause to file.');
    }

    /** A channel with nothing on it completes with the sentence that says so. */
    public function testAFeedWithNoReleaseCompletes(): void
    {
        $rows = [];
        $calls = [];
        $events = [];
        $result = $this->task('https://host.test/feed', '{"schema":1,"channels":{}}', 200, $rows, $calls)->execute($this->context(), $this->reporter($events));

        self::assertSame(['completed', 'The update feed lists no release on the ' . AppVersion::channelKey() . ' channel.', false], $this->outcome($result));
    }

    /**
     * Builds the real update chain over an in-memory settings store and a fake transport.
     * @param array<string, string> $rows
     * @param list<string> $calls
     */
    private function task(string $url, string $body, int $status, array &$rows, array &$calls): UpdateCheckSystemTask
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn($url);
        $config->method('settingString')->willReturn('');
        $settings = new UpdateSettings($config);
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $repository = self::createStub(AppSettingsRepository::class);
        $repository->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$rows): Result {
            $rows[$key] = $value;
            return Result::success('Recorded.');
        });
        $repository->method('compareAndSetString')->willReturnCallback(static function (string $key, string $expected, string $value) use (&$rows): Result {
            $rows[$key] = $value;
            return Result::successWithBool(true);
        });
        $repository->method('getByKey')->willReturnCallback(static function (string $key) use (&$rows): Result {
            return Result::successWithArray(['value' => $rows[$key] ?? '']);
        });
        $http = self::createStub(HttpClient::class);
        $key = new ThrowawaySigningKey();
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink) use (&$calls, $body, $status, $key): array {
            $calls[] = $url;
            if (!is_resource($sink)) {
                self::fail('The feed requires a writable response stream.');
            }
            fwrite($sink, json_validate($body) ? ThrowawaySigningKey::feed($body, '2026-12-01T10:00:00Z', [$key]) : $body);
            return ['ok' => $status === 200, 'status' => $status, 'body' => '', 'error' => null, 'errno' => $status === 0 ? CURLE_OPERATION_TIMEDOUT : CURLE_OK, 'content_type' => 'application/json'];
        });
        $installer = self::createStub(UpdateInstaller::class);
        $installer->method('isSupportedOnThisPlatform')->willReturn(true);
        return new UpdateCheckSystemTask(new UpdateService(
            new UpdateFeed($http, new UpdateManifestParser(), new UpdateFeedVerifier(new UpdateSigningKeys([$key->public])), new UpdateStateRepository($repository, $handler), $settings, $logger, $handler),
            new UpdateStateRepository($repository, $handler),
            $settings,
            $installer,
            $logger,
            $handler,
            new \App\Notifications\NotificationOutbox(self::createStub(\App\Notifications\NotificationTargetRepository::class)),
            new HostPackageManager(HostDistribution::Windows, 'Windows'),
        ), $settings);
    }

    /** @param list<array{string, int, string, ?string, string}> $events */
    private function reporter(array &$events): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        return $reporter;
    }

    /**
     * @param Result<TaskOutcome|null> $result
     * @return array{string, string, bool}|null
     */
    private function outcome(Result $result): ?array
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        return $outcome instanceof TaskOutcome ? [$outcome->terminalStatus(), $outcome->terminalMessage(), $outcome->notable()] : null;
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(83, TaskKeys::of(UpdateCheckSystemTask::class), [], [], null);
    }
}
