<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Files\AppDiskSpace;
use App\Core\Files\AppStorageVerdict;
use App\Core\Files\WriteProbeResult;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Web\Http\Request;
use App\Web\Services\MigrationGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The gate that stops a half-migrated database from serving.
 *
 * The behavior being pinned is a reversal. Previously a failed migration step was logged
 * and boot carried on, so the app served every request against a schema the code no longer
 * matched. An app that mostly worked, with unexplained 500s from whatever touched the
 * missing column. These cases assert the opposite: while the state file says running or
 * failed, nothing but the two file-backed endpoints gets through.
 */
final class MigrationGateTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $statePath = '';

    protected function setUp(): void
    {
        $this->statePath = $this->createTemporaryDirectory('gate-state') . '/gate-state.json';
    }

    private function state(): MigrationState
    {
        return new MigrationState($this->statePath);
    }

    private function gate(?AppStorageVerdict $storage = null, ?MigrationRunnerLauncher $launcher = null, bool $diskFull = false): MigrationGate
    {
        return new MigrationGate(
            $this->state(),
            new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views'),
            self::createStub(LoggerInterface::class),
            $storage ?? AppStorageVerdict::fromBootProbes([]),
            $launcher ?? $this->idleLauncher(),
            self::disk($diskFull),
        );
    }

    /** The disk as a health probe finds it now, full or with room. */
    private static function disk(bool $full): AppDiskSpace
    {
        $disk = self::createStub(AppDiskSpace::class);
        $disk->method('isFull')->willReturn($full);

        return $disk;
    }

    /**
     * A restore of a backup from an older version starts the migration runner once, from the
     * request that restored it. A runner that was not started then, or that ended before it
     * finished, leaves the state at running with nothing behind it, and this process is past
     * the start that would hand the work off again. So every request the gate holds asks for
     * the runner, the poll of the page included, and the page does not wait forever.
     */
    public function testEveryRequestHeldByARunningMigrationAsksForTheRunner(): void
    {
        self::assertSucceeded($this->state()->markRunning(167, 246, 'A step'));
        $launcher = $this->createMock(MigrationRunnerLauncher::class);
        $launcher->expects(self::exactly(3))->method('ensureRunning')
            ->willReturn(Result::success('A migration runner is already active.')->withCategory('test'));
        $gate = $this->gate(launcher: $launcher);

        self::assertNotNull($gate->blockingResponse($this->pageRequest('/media'), 'test-nonce'));
        self::assertNotNull($gate->blockingResponse($this->pageRequest('/migration-status'), 'test-nonce'));
        self::assertNotNull($gate->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce'));
    }

    /** Only a person ends these states, so no runner is started for them, and none for an open gate. */
    public function testNoRunnerIsAskedForWhenNothingIsRunning(): void
    {
        $launcher = $this->createMock(MigrationRunnerLauncher::class);
        $launcher->expects(self::never())->method('ensureRunning');
        $gate = $this->gate(launcher: $launcher);

        self::assertNull($gate->blockingResponse($this->pageRequest('/media'), 'test-nonce'));
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'V53', 'no such column: service'));
        self::assertNotNull($gate->blockingResponse($this->pageRequest('/media'), 'test-nonce'));
        self::assertSucceeded($this->state()->markTooOld(80, 81, 246));
        self::assertNotNull($gate->blockingResponse($this->pageRequest('/media'), 'test-nonce'));
    }

    /** A launcher that finds a runner up, which is what a request held by the gate nearly always meets. */
    private function idleLauncher(): MigrationRunnerLauncher
    {
        $launcher = self::createStub(MigrationRunnerLauncher::class);
        $launcher->method('ensureRunning')->willReturn(Result::success('A migration runner is already active.')->withCategory('test'));

        return $launcher;
    }

    private function pageRequest(string $path = '/'): Request
    {
        return new Request('GET', $path);
    }

    private function jsonRequest(string $path): Request
    {
        return new Request('GET', $path, [], ['Accept' => 'application/json']);
    }

    public function testAHealthyAppIsNotGatedAtAll(): void
    {
        self::assertNull($this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce'));
    }

    public function testAFailedMigrationRefusesOrdinaryPagesWith503(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'V53LibraryPathMediaServers', 'no such column: service'));

        $response = $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('The database could not be updated', $response->getBody());
    }

    /** The failure page must name the step and quote the error. That is its whole job. */
    public function testTheFailurePageNamesTheStepAndTheError(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'V53LibraryPathMediaServers', 'no such column: service'));

        $body = (string) $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce', static fn(): bool => true)?->getBody();

        self::assertStringContainsString('V53LibraryPathMediaServers', $body);
        self::assertStringContainsString('no such column: service', $body);
        self::assertStringContainsString('v52', $body);
        self::assertStringContainsString('v55', $body);
    }

    public function testARunningMigrationShowsProgressRatherThanAnError(): void
    {
        self::assertSucceeded($this->state()->markStepComplete(50, 52, 55, 'Adding search indexes'));

        $body = (string) $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce')?->getBody();

        self::assertStringContainsString('Updating the database', $body);
        self::assertStringContainsString('Adding search indexes', $body);
        self::assertStringNotContainsString('could not be updated', $body);
    }

    /**
     * The status endpoint has to stay reachable or the page polls into the gate it is
     * being served by, and an app that recovered would never be noticed.
     *
     * Answered. With the real payload. Rather than passed through. Returning null here
     * would send the poll down the ordinary pipeline: the settings hydrator, the one-time
     * worker bootstrap (config sync writes) and two process-spawning supervisors, all
     * run against the mid-migration schema, once per two-second poll.
     */
    public function testTheStatusEndpointIsAnsweredByTheGateItself(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));

        $response = $this->gate()->blockingResponse($this->pageRequest('/migration-status'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('failed', $decoded['status']);
        self::assertSame(52, $decoded['currentVersion']);
    }

    /**
     * A failed migration waits for a person, so an uptime monitor sees a 503, and the body
     * names the app and the reason, so the gate page still reaches whoever opens it.
     */
    public function testTheHealthEndpointIsAnsweredByTheGateItself(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));

        $response = $this->gate()->blockingResponse($this->pageRequest('/api/health'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok']);
        self::assertSame('tabularr', $decoded['service']);
        self::assertSame('failed', $decoded['status']);
    }

    /** A running migration ends by itself, so it answers 200 and pages nobody. */
    public function testARunningMigrationKeepsTheHealthEndpointAt200(): void
    {
        self::assertSucceeded($this->state()->markRunning(50, 55, 'a step'));

        $response = $this->gate()->blockingResponse($this->pageRequest('/api/health'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame([true, 'running'], [$decoded['ok'], $decoded['status']]);
    }

    /** Ungated, the same method backs the /api/health route. One owner for the shape. */
    public function testHealthResponseReportsIdleWhenNothingIsRecorded(): void
    {
        $response = $this->gate()->healthResponse();
        $decoded = json_decode($response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok']);
        self::assertSame('tabularr', $decoded['service']);
        self::assertSame('idle', $decoded['status']);
        self::assertSame('ok', $decoded['storage']);
    }

    /**
     * A runtime directory that gives the app's files to another account, as a squashed NFS
     * export does, fails `storage`, and a refused log directory does not.
     */
    public function testHealthResponseReportsAFailedDataFolder(): void
    {
        $squashed = AppStorageVerdict::fromBootProbes([
            'Db'      => WriteProbeResult::writable(3),
            'Runtime' => WriteProbeResult::notOwned('a file Tabularr creates there belongs to uid 1500, and Tabularr runs as uid 987', 3),
        ]);
        $response = $this->gate($squashed)->healthResponse();
        $decoded = json_decode($response->getBody(), true);
        self::assertSame(503, $response->getStatusCode(), 'A data folder Tabularr cannot use waits for a person.');
        self::assertIsArray($decoded);
        self::assertSame([false, 'idle', 'failed'], [$decoded['ok'], $decoded['status'], $decoded['storage']]);

        $logOnly = AppStorageVerdict::fromBootProbes(['Log' => WriteProbeResult::notWritable('Permission denied', 3)]);
        $response = $this->gate($logOnly)->healthResponse();
        $decoded = json_decode($response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($decoded);
        self::assertSame('ok', $decoded['storage']);
    }

    /**
     * A disk that filled after the start answers as it is when the probe asks, so a monitor
     * learns of it without a restart, and a full disk waits for a person.
     */
    public function testHealthResponseReportsADiskThatIsFullNow(): void
    {
        $response = $this->gate(diskFull: true)->healthResponse();
        $decoded = json_decode($response->getBody(), true);
        self::assertSame(503, $response->getStatusCode(), 'A full disk waits for a person.');
        self::assertIsArray($decoded);
        self::assertSame([false, 'idle', 'full'], [$decoded['ok'], $decoded['status'], $decoded['storage']]);

        $squashed = AppStorageVerdict::fromBootProbes(['Runtime' => WriteProbeResult::notOwned('another uid', 3)]);
        $decoded = json_decode($this->gate($squashed, diskFull: true)->healthResponse()->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('failed', $decoded['storage'], 'A folder the start found unusable stays failed, full or not.');
    }

    /**
     * The unauthenticated probe never names the build.
     *
     * `/api/health` is public by design, so every field in it is readable by anyone who
     * can reach the port, and a version is what turns "a Tabularr is here" into "a
     * Tabularr is here running a build with a published advisory against it".
     * Build identity belongs to the token-gated `/api/v1/system/status`.
     *
     * This is a regression test, not a precaution: `version` was added here in passing by
     * an unrelated commit a month after docs/VERSIONING.md recorded that it must not be,
     * and nothing noticed. A probe answering with *more* than it was asked for breaks
     * no caller. Asserted over the serialized body rather than the decoded keys so that
     * a value nested into some future sub-object cannot slip past.
     *
     * Both spellings are checked. `full()` is what leaked last time; VERSION alone is
     * what a "just the number, then" follow-up would leak next.
     */
    public function testTheAnonymousHealthProbeCarriesNoBuildIdentity(): void
    {
        $body = $this->gate()->healthResponse()->getBody();

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        foreach (['version', 'build', 'commit'] as $field) {
            self::assertArrayNotHasKey(
                $field,
                $decoded,
                sprintf(
                    '/api/health is unauthenticated and must not carry "%s". Build identity '
                    . 'goes on the token-gated /api/v1/system/status — see docs/VERSIONING.md.',
                    $field,
                ),
            );
        }

        self::assertStringNotContainsString(\App\Core\AppVersion::full(), $body);
        self::assertStringNotContainsString(\App\Core\AppVersion::VERSION, $body);
    }

    /**
     * A machine caller gets JSON. An HTMX request especially: swapping a full gate
     * document into a table cell would be worse than useless.
     */
    public function testMachineCallersGetJsonNotAPage(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));

        $response = $this->gate()->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('migration_failed', $decoded['code']);
    }

    /** @return iterable<string, array{string}> */
    public static function machinePaths(): iterable
    {
        yield 'the public API' => ['/api/v1/jobs'];
        yield 'a UI route'     => ['/ui/tasks/active-cards'];
    }

    /** A path under `/api/` or `/ui/` gets JSON even when the request asks for no type. */
    #[DataProvider('machinePaths')]
    public function testAMachinePathGetsJsonWithoutAnAcceptHeader(string $path): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));

        $response = $this->gate()->blockingResponse($this->pageRequest($path), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('migration_failed', $decoded['code']);
    }

    /**
     * The page for a database below the floor says it is too old, names both versions and the
     * two ways forward, and never says an update failed, because no step ran.
     */
    public function testATooOldDatabaseGetsItsOwnPageThatNeverSaysAnUpdateFailed(): void
    {
        self::assertSucceeded($this->state()->markTooOld(80, 81, 123));

        $response = $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce');

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertMatchesRegularExpression('#<title>Database too old\b#', $response->getBody());
        $text = $this->visibleText($response->getBody());
        foreach ([
            'This database is too old for this version',
            'The database is at schema v80, and this version of Tabularr updates databases from schema v81 onward.',
            'Nothing was changed. Tabularr waits here until the database is replaced.',
            'Database schema v80',
            'Oldest schema updated v81',
            'Schema of this version v123',
            'Restore a backup taken at schema v81 or later. Stop Tabularr, move tabularr.db with its -wal and -shm files out of the database folder, and start Tabularr again. The page that opens lists the backups.',
            'Or start a new database from that same page. It says what is kept and what starts over.',
            'names the database file.',
            'This page refreshes itself and opens Tabularr once it serves again.',
        ] as $sentence) {
            self::assertStringContainsString($sentence, $text);
        }
        foreach (['fail', 'part-way', 'could not be updated', 'Updating the database', 'Restart Tabularr'] as $wrong) {
            self::assertStringNotContainsStringIgnoringCase($wrong, $text);
        }
    }

    /** A machine caller learns the same, with a code of its own. */
    public function testATooOldDatabaseAnswersMachineCallersWithItsOwnCode(): void
    {
        self::assertSucceeded($this->state()->markTooOld(80, 81, 123));

        $api = $this->gate()->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce');
        $health = $this->gate()->blockingResponse($this->pageRequest('/api/health'), 'test-nonce');
        $status = $this->gate()->blockingResponse($this->pageRequest('/migration-status'), 'test-nonce');

        self::assertNotNull($api);
        self::assertSame(503, $api->getStatusCode());
        self::assertSame([
            'ok'    => false,
            'error' => 'The database is older than this release updates; Tabularr is not serving requests.',
            'code'  => 'migration_too_old',
        ], array_intersect_key((array) json_decode($api->getBody(), true), ['ok' => 1, 'error' => 1, 'code' => 1]));
        self::assertNotNull($health);
        self::assertSame(503, $health->getStatusCode(), 'A database too old to update waits for a person.');
        self::assertSame(['tabularr', 'too_old'], array_values(array_intersect_key((array) json_decode($health->getBody(), true), ['service' => 1, 'status' => 1])));
        self::assertNotNull($status);
        $state = (array) json_decode($status->getBody(), true);
        self::assertSame(['too_old', 80, 81, 0], [$state['status'] ?? null, $state['currentVersion'] ?? null, $state['oldestVersion'] ?? null, $state['stepsTotal'] ?? null]);
    }

    /**
     * A refused request is a notice, because the start already said why the app waits and
     * an open tab polling the API would otherwise add a warning per poll.
     */
    public function testARefusedRequestLogsANoticeRatherThanAWarning(): void
    {
        self::assertSucceeded($this->state()->markTooOld(80, 81, 123));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::stringContains('Refused /ui/tasks'));
        $logger->expects(self::never())->method('warning');

        (new MigrationGate($this->state(), new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views'), $logger, AppStorageVerdict::fromBootProbes([]), $this->idleLauncher(), self::disk(false)))
            ->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce');
    }

    /** A stopped update as the migrator records it after its tries, from a database 0.2.0-beta last opened. */
    private function stoppedState(): MigrationState
    {
        $state = $this->state();
        self::assertTrue($state->markRunning(347, 356, 'Giving each file its own line of versions', '/var/lib/tabularr/backups/pre_update_v0.2.1-beta_from_v347_20261218_225114.db', true, tries: 3, previousVersion: '0.2.0-beta')->isSuccess());
        self::assertTrue($state->markStopped($state->read(), 'The update ran out of the 128 MB of memory that PHP lets it use, so PHP stopped it and the step changed nothing.')->isSuccess());

        return $state;
    }

    /**
     * The page of a stopped update says that it stopped, at which step and after how many tries,
     * and for a visitor who may read why: the reason, the version to go back to with how this
     * install gets it, the backup that version then offers, and Try Again.
     */
    public function testAStoppedUpdateNamesTheVersionToGoBackToTheBackupAndTryAgain(): void
    {
        $this->stoppedState();

        $response = $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce', static fn(): bool => true);

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        $text = $this->visibleText((string) $response->getBody());
        self::assertStringContainsString('The Database Update Stopped The update failed at the same step 3 times, so Tabularr stopped trying.', $text);
        self::assertStringContainsString('Stopped at Step 2 of 10: Giving each file its own line of versions', $text);
        self::assertStringContainsString('The update ran out of the 128 MB of memory that PHP lets it use', $text);
        self::assertStringContainsString('Go back to Tabularr 0.2.0-beta, the version that last opened this database.', $text);
        self::assertStringContainsString('The older version then offers to restore the backup Tabularr made before the update, pre_update_v0.2.1-beta_from_v347_20261218_225114.db, and opens once it is restored.', $text);
        self::assertStringContainsString('Try Again', $text);
        self::assertStringNotContainsString('/var/lib/tabularr/backups', $text, 'The backup is named by its file name alone.');
    }

    /** A visitor who may not read why the update stopped learns neither the version nor the reason, and gets no Try Again. */
    public function testAStoppedUpdateShowsAStrangerNoVersionReasonOrTryAgain(): void
    {
        $this->stoppedState();

        $text = $this->visibleText((string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce', static fn(): bool => false)?->getBody());

        self::assertStringContainsString('The Database Update Stopped', $text);
        self::assertStringNotContainsString('0.2.0-beta', $text);
        self::assertStringNotContainsString('128 MB', $text);
        self::assertStringNotContainsString('Try Again', $text);
        self::assertStringContainsString('This page names that version and how to install it only in a browser that was signed in to Tabularr before the update', $text);
    }

    /** Try Again starts the tries over and comes back to the page, and only for a visitor who may act, from this site. */
    public function testTryAgainStartsTheTriesOverOnlyForAVisitorWhoMayActFromThisSite(): void
    {
        $state = $this->stoppedState();
        $post = static fn(array $headers): Request => new Request('POST', MigrationGate::TRY_AGAIN_PATH, [], ['Host' => 'tabularr.local:7676', ...$headers], ['back' => '/media']);

        $refused = $this->gate()->blockingResponse($post([]), 'test-nonce', static fn(): bool => false);
        self::assertSame(403, $refused?->getStatusCode());
        self::assertSame('Try Again is for a browser that may read why the update stopped.', $refused->getBody(), 'The answer has no stylesheet, so it holds the words alone.');
        $crossSite = $this->gate()->blockingResponse($post(['Origin' => 'https://elsewhere.example', 'Sec-Fetch-Site' => 'cross-site']), 'test-nonce', static fn(): bool => true);
        self::assertSame(403, $crossSite?->getStatusCode());
        self::assertSame(MigrationStatus::Stopped, $state->read()->status, 'A refused Try Again changes nothing.');

        $launcher = $this->createMock(MigrationRunnerLauncher::class);
        $launcher->expects(self::once())->method('ensureRunning')->willReturn(Result::success('Started.')->withCategory('test'));
        $accepted = $this->gate(launcher: $launcher)->blockingResponse($post(['Origin' => 'http://tabularr.local:7676', 'Sec-Fetch-Site' => 'same-origin']), 'test-nonce', static fn(): bool => true);

        self::assertSame(303, $accepted?->getStatusCode());
        self::assertSame('/media', $accepted->getHeaders()['Location'] ?? null);
        self::assertSame(MigrationStatus::Running, $state->read()->status);
        self::assertSame(0, $state->read()->tries);
    }

    /** The page's body text with its markup removed and its whitespace collapsed. */
    private function visibleText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|title)\b.*?</\1>#s', '', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * The status answer and a refused request need no sign-in, so they name the backup made
     * before the update by its file name, as the page does, and never by where it is on disk.
     */
    public function testTheBackupBeforeTheUpdateIsNamedWithoutItsFolder(): void
    {
        $backup = '/srv/private place/backups/pre_update_v0.1.0_from_v50_20261128_101500.db.gz';
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error', $backup));

        $status = $this->gate()->statusResponse()->getBody();
        self::assertStringNotContainsString('private place', $status);
        $decoded = json_decode($status, true);
        self::assertIsArray($decoded);
        self::assertSame(basename($backup), $decoded['updateBackup']);

        $refused = (string) $this->gate()->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce')?->getBody();
        self::assertStringContainsString(basename($backup), $refused);
        self::assertStringNotContainsString('private place', $refused);

        // The state file itself keeps the whole path, because the retry reads it from there.
        self::assertSame($backup, $this->state()->read()->updateBackup);
    }

    /**
     * The text of a failure can name folders on the computer Tabularr runs on, so the page shows
     * it only to a visitor the kernel says may read it, and gives anyone else a sentence that
     * names no folder. A gate asked without that answer shows it to nobody.
     */
    public function testTheErrorTextIsShownOnlyToAVisitorWhoMayReadIt(): void
    {
        $error = 'disk I/O error while writing /srv/private place/tabularr.db-wal';
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'V53LibraryPathMediaServers', $error));

        $allowed = (string) $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce', static fn(): bool => true)?->getBody();
        $refused = (string) $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce', static fn(): bool => false)?->getBody();
        $unasked = (string) $this->gate()->blockingResponse($this->pageRequest('/media'), 'test-nonce')?->getBody();

        self::assertStringContainsString('private place', $allowed);
        foreach ([$refused, $unasked] as $body) {
            self::assertStringNotContainsString('private place', $body);
            self::assertStringContainsString('V53LibraryPathMediaServers', $body, 'the step still shows');
            self::assertStringContainsString(
                'The message that says what went wrong can name folders on the computer Tabularr runs on, so this page shows it only in a browser that was signed in to Tabularr before the update, or in a browser on that computer.',
                $body,
            );
        }
    }

    /** The page of a backup that was not made hides its reason the same way, because the reason names the folder the copy is made in. */
    public function testTheReasonABackupWasNotMadeIsShownOnlyToAVisitorWhoMayReadIt(): void
    {
        self::assertSucceeded($this->state()->markNotBackedUp(50, 55, 'Backing up', 'The disk is full. The copy is made in /srv/private place/backup-work before it moves to the backup folder.'));

        $refused = (string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce', static fn(): bool => false)?->getBody();
        $allowed = (string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce', static fn(): bool => true)?->getBody();

        self::assertStringNotContainsString('private place', $refused);
        self::assertStringContainsString(
            'The message that says why the backup was not made can name folders on the computer Tabularr runs on, so this page shows it only in a browser that was signed in to Tabularr before the update, or in a browser on that computer.',
            $refused,
        );
        self::assertStringContainsString('private place', $allowed);
    }

    /** A running update has no failure text, so its page, which refreshes every few seconds, never asks about the visitor. */
    public function testARunningUpdateNeverAsksAboutTheVisitor(): void
    {
        self::assertSucceeded($this->state()->markStepComplete(50, 53, 55, 'Something'));

        $body = (string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce', static function (): bool {
            self::fail('the visitor was asked about');
        })?->getBody();

        self::assertStringContainsString('Updating the Database', $body);
    }

    /** The status answer and a refused request need no sign-in, so they carry no failure text at all, which the page does not read from them. */
    public function testTheStatusAnswerAndARefusalCarryNoFailureText(): void
    {
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'cannot open /srv/private place/tabularr.db'));

        $status = $this->gate()->statusResponse()->getBody();
        $refused = (string) $this->gate()->blockingResponse($this->jsonRequest('/ui/tasks'), 'test-nonce')?->getBody();

        foreach ([$status, $refused] as $body) {
            self::assertStringNotContainsString('private place', $body);
        }
        self::assertSame('cannot open /srv/private place/tabularr.db', $this->state()->read()->error, 'the state file keeps the text for the page');
    }

    /**
     * A partly updated database goes on without a new backup, so when the backup made before
     * the update is gone, the failure page says so rather than sending the person to it.
     */
    public function testTheFailurePageSaysWhenTheBackupBeforeTheUpdateIsGone(): void
    {
        $folder = $this->createTemporaryDirectory('gate-backups');
        $backup = $folder . '/pre_update_v0.1.0_from_v50_20261128_101500.db.gz';
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error', $backup));

        $gone = (string) preg_replace('/\s+/', ' ', (string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce')?->getBody());
        file_put_contents($backup, 'a backup');
        $there = (string) preg_replace('/\s+/', ' ', (string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce')?->getBody());

        $sentence = 'The backup Tabularr made before the update, <code><bdi>pre_update_v0.1.0_from_v50_20261128_101500.db.gz</bdi></code>, is no longer in its folder';
        self::assertStringContainsString($sentence, $gone);
        self::assertStringNotContainsString('gate-backups', $gone, 'the backup is named without its folder');
        self::assertStringNotContainsString($sentence, $there);
        self::assertStringContainsString('with the backup Tabularr made before the update, <code><bdi>pre_update_v0.1.0_from_v50_20261128_101500.db.gz</bdi></code>', $there);
    }

    /**
     * An update on throwaway data makes no backup, and both the progress page and the failure
     * page say so plainly rather than offering a backup that does not exist.
     */
    public function testThePagesSayWhenTheUpdateMadeNoBackup(): void
    {
        $sentence = "No backup was made before this update, because skip_update_backup and development_mode are both on in this data root's config.json.";
        self::assertSucceeded($this->state()->markRunning(50, 55, 'a step', '', false, true));
        $running = $this->visibleText((string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce')?->getBody());
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error', '', false, true));
        $failed = $this->visibleText((string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce')?->getBody());
        self::assertSucceeded($this->state()->markFailed(50, 52, 55, 'a step', 'an error'));
        $backedUp = $this->visibleText((string) $this->gate()->blockingResponse($this->pageRequest('/'), 'test-nonce')?->getBody());

        self::assertStringContainsString($sentence, $running);
        self::assertStringContainsString($sentence, $failed);
        self::assertStringNotContainsString('with the backup Tabularr made before the update', $failed);
        self::assertStringNotContainsString($sentence, $backedUp);
        self::assertTrue($this->state()->read()->toArray()['backupSkipped'] === false);
    }

    public function testStatusResponseReportsTheSnapshot(): void
    {
        self::assertSucceeded($this->state()->markStepComplete(50, 53, 55, 'Something'));

        $decoded = json_decode($this->gate()->statusResponse()->getBody(), true);

        self::assertIsArray($decoded);
        self::assertSame('running', $decoded['status']);
        self::assertSame(53, $decoded['currentVersion']);
        self::assertSame(60, $decoded['percent']);
    }
}
