<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\ServarrWebhookSetup;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;
use App\Web\Setup\SetupTriggers;
use App\Web\Setup\SetupWebhookJobs;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The Webhook connection Setup tests and writes, against answers shaped as Sonarr 4, Radarr 6,
 * and Lidarr 3.1 gave them in the lab on 2026-11-22.
 */
final class ServarrWebhookSetupTest extends TestCase
{
    private ?SpyLogger $logger = null;

    /** @var list<array{method: string, url: string, body: mixed, headers: array<mixed>, options: array<mixed>}> */
    private array $sent = [];

    /** @var array<string, array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string}> method and path suffix => answer */
    private array $answers = [];

    public function testTheBodyChecksImportUpgradeAndRenameAndLeavesTheFileDeleteEventsOff(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('POST', '/notification/test', 200, '{}');

        $checked = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Check', 'http://192.168.1.10:7676/hooks/check', 'code-for-a-test'));

        self::assertTrue($checked->isSuccess(), $checked->getMessage());
        self::assertSame(MediaManagerWebhookReach::Reached, $checked->getValue()->reach);
        $body = $this->bodyOf('POST', '/notification/test');
        self::assertTrue($body['onDownload']);
        self::assertTrue($body['onUpgrade']);
        self::assertTrue($body['onRename']);
        self::assertFalse($body['onEpisodeFileDelete']);
        self::assertFalse($body['onEpisodeFileDeleteForUpgrade']);
        self::assertFalse($body['onGrab']);
        self::assertSame('Check', $body['name']);
        self::assertSame([
            'url' => 'http://192.168.1.10:7676/hooks/check',
            'method' => 1,
            'username' => 'token',
            'password' => 'code-for-a-test',
            'headers' => [],
        ], array_column(Cast::toList($body['fields']), 'value', 'name'));
        self::assertArrayNotHasKey('presets', $body);
        self::assertStringNotContainsString('code-for-a-test', $this->sent[1]['url'], 'the token never travels in a URL');
        self::assertSame(['On File Import', 'On File Upgrade', 'On Rename'], $this->webhookSetup()->checkedEvents('sonarr'));
        self::assertSame(['On Release Import', 'On Upgrade', 'On Rename'], $this->webhookSetup()->checkedEvents('lidarr'));
    }

    /** Sonarr 4 answers a refused connection with a 500 carrying its reason. */
    public function testAnAddressThatRefusesTheConnectionGotNoAnswer(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('POST', '/notification/test', 500, '{"message":"Connection refused (localhost:7676)","description":"System.Net.Http.HttpRequestException"}');

        $checked = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Check', 'http://localhost:7676/hooks/check', 'code'));

        self::assertTrue($checked->isSuccess());
        self::assertSame(MediaManagerWebhookReach::NoAnswer, $checked->getValue()->reach);
        self::assertSame('Connection refused (localhost:7676)', $checked->getValue()->detail);
    }

    /** A server that answers with an HTTP error was reached, but it is not this install. */
    public function testAServerThatAnswers401WasReachedButRefused(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('POST', '/notification/test', 400, '[{"propertyName":"Url","errorMessage":"Unable to send test message: Unable to post to webhook: HTTP request failed: [401:Unauthorized] [POST] at [http://x/hooks/check]","severity":"error"}]');

        $check = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Check', 'http://x/hooks/check', 'code'))->getValue();

        self::assertSame(MediaManagerWebhookReach::Refused, $check->reach);
        self::assertSame('HTTP request failed: [401:Unauthorized] [POST] at [http://x/hooks/check]', $check->detail);
    }

    /** Radarr refuses a test named like a connection it holds before sending anything. */
    public function testARefusedFieldIsAFailureRatherThanNoAnswer(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('POST', '/notification/test', 400, '[{"propertyName":"Name","errorMessage":"Should be unique","severity":"error"}]');

        $checked = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://x/hooks/check', 'code'));

        self::assertTrue($checked->isFailure());
        self::assertSame('Sonarr refused the test: Should be unique', $checked->getMessage());
    }

    public function testInstallAddsAWebhookTheAppDoesNotHold(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":4,"name":"Discord","implementation":"Discord","fields":[]}]');
        $this->answer('POST', '/notification', 201, '{"id":5}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.10:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        $body = $this->bodyOf('POST', '/notification');
        self::assertArrayNotHasKey('id', $body);
        self::assertSame('Tabularr', $body['name']);
    }

    /** A list of connections that is no list says nothing of the webhooks there, so a second one is not added. */
    public function testInstallAddsNothingWhenTheConnectionsAreNotListed(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '{"message":"Login required"}');
        $this->answer('POST', '/notification', 201, '{"id":5}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.10:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isFailure());
        self::assertSame([], array_filter($this->sent, static fn(array $request): bool => $request['method'] !== 'GET'));
    }

    public function testInstallUpdatesTheWebhookOfTheSameNameAndKeepsItsTags(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"tabularr","implementation":"Webhook","tags":[3],"fields":[]}]');
        $this->answer('PUT', '/notification/9', 202, '{"id":9}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.10:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        $body = $this->bodyOf('PUT', '/notification/9');
        self::assertSame(9, $body['id']);
        self::assertSame([3], $body['tags']);
    }

    /**
     * Moving a webhook to a new port asks the app for the most of any Setup step, so its waits added
     * up fit in {@see SetupTriggers::APP_STEP_SECONDS}, and a job that starts in time ends before
     * {@see SetupWebhookJobs::STALE_SECONDS} reads it as stopped. The move reads the webhook the app
     * holds, then sets the webhook up again, which reads it once more, checks the address, and writes.
     */
    public function testThePortMoveOfOneAppFitsInTheSetupStepAndEndsBeforeTheStalePoint(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"Tabularr","implementation":"Webhook","fields":[{"name":"url","value":"http://192.168.1.10:7676/hooks/triggers/2/sonarr-library-scan"}]}]');
        $this->answer('POST', '/notification/test', 200, '{}');
        $this->answer('PUT', '/notification/9', 202, '{"id":9}');
        $setup = $this->webhookSetup();

        $steps = [
            $setup->installedUrl($this->sonarr(), 'Tabularr'),
            $setup->installedUrl($this->sonarr(), 'Tabularr'),
            $setup->check($this->sonarr(), new MediaManagerWebhook('Tabularr Address Check', 'http://192.168.1.10:7677/hooks/check', 'code')),
            $setup->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.10:7677/hooks/triggers/2/sonarr-library-scan', 'token')),
        ];
        foreach ($steps as $step) {
            self::assertTrue($step->isSuccess(), $step->getMessage());
        }

        $waits = array_sum(array_map(static fn(array $request): int => Cast::toInt($request['options']['timeout'] ?? 0), $this->sent));
        self::assertSame(['GET', 'GET', 'GET', 'POST', 'GET', 'GET', 'PUT'], array_column($this->sent, 'method'), 'five reads and two tests');
        self::assertSame(105, $waits);
        self::assertGreaterThanOrEqual($waits + 15, SetupTriggers::APP_STEP_SECONDS, 'the step keeps 15 seconds for the work of Tabularr itself');
        self::assertGreaterThanOrEqual(SetupWebhookJobs::START_SECONDS + $waits + 15, SetupWebhookJobs::STALE_SECONDS);
    }

    /**
     * A task trigger's webhook checks only the import and upgrade events, because a rename moves a
     * file the library already holds, so it leaves On Rename off even where an earlier add checked it.
     */
    public function testATaskTriggersWebhookLeavesOnRenameOff(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"Tabularr: Add Release Group Tags","implementation":"Webhook","onGrab":false,"onDownload":true,"onUpgrade":true,"onRename":true,"onEpisodeFileDelete":true,"onEpisodeFileDeleteForUpgrade":false,"includeHealthWarnings":false,"supportsOnGrab":false,"tags":[],"fields":[]}]');
        $this->answer('PUT', '/notification/9', 202, '{"id":9}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr: Add Release Group Tags', 'http://192.168.1.10:7676/hooks/triggers/2/add-release-group-tags', 'token-for-a-test', renames: false));

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        $body = $this->bodyOf('PUT', '/notification/9');
        self::assertSame([true, true, false], [$body['onDownload'], $body['onUpgrade'], $body['onRename']]);
        self::assertTrue($body['onEpisodeFileDelete'], 'an event the user checked stays theirs');
    }

    /** An event the user checked in the app, such as a file delete event, is theirs to uncheck. */
    public function testInstallKeepsTheEventsTheUserCheckedInTheWebhook(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"Tabularr","implementation":"Webhook","onGrab":false,"onDownload":false,"onUpgrade":true,"onRename":true,"onEpisodeFileDelete":true,"onEpisodeFileDeleteForUpgrade":false,"includeHealthWarnings":true,"supportsOnGrab":false,"onRemovedByTheApp":true,"tags":[],"fields":[]}]');
        $this->answer('PUT', '/notification/9', 202, '{"id":9}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.10:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        $body = $this->bodyOf('PUT', '/notification/9');
        self::assertTrue($body['onEpisodeFileDelete']);
        self::assertTrue($body['includeHealthWarnings']);
        self::assertSame([true, true, true], [$body['onDownload'], $body['onUpgrade'], $body['onRename']], "Setup's own events stay checked");
        self::assertSame([false, false], [$body['onGrab'], $body['onEpisodeFileDeleteForUpgrade']]);
        self::assertTrue($body['supportsOnGrab'], 'what the app supports is not an event');
        self::assertArrayNotHasKey('onRemovedByTheApp', $body, 'an event the app no longer lists is not sent');
    }

    /** The app tests a webhook before it saves it, and a test that reached nothing saves nothing. */
    public function testInstallReportsAnAddressTheAppCouldNotReach(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[]');
        $this->answer('POST', '/notification', 500, '{"message":"An error occurred while sending the request."}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://172.18.0.1:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isFailure());
        self::assertSame('Sonarr saved no webhook, because its test got no answer from http://172.18.0.1:7676: An error occurred while sending the request.', $installed->getMessage());
    }

    /**
     * A webhook's URL names its trigger in its path, so a refusal names only the address the app
     * called, even where the app's own reason quotes the whole URL.
     */
    public function testARefusalNamesOnlyTheAddressEvenWhereTheAppQuotesTheUrl(): void
    {
        $url = 'http://172.18.0.1:7699/hooks/triggers/c02e6a91/sonarr-scan';
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[]');
        $this->answer('POST', '/notification', 500, '{"message":"Unable to post to ' . $url . ': Connection refused"}');

        $unreached = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', $url, 'token-for-a-test'));

        self::assertTrue($unreached->isFailure());
        self::assertStringNotContainsString('/hooks/', $unreached->getMessage());
        self::assertSame('Sonarr saved no webhook, because its test got no answer from http://172.18.0.1:7699: Unable to post to http://172.18.0.1:7699: Connection refused', $unreached->getMessage());

        $this->answer('POST', '/notification', 400, '[{"propertyName":"Url","errorMessage":"Unable to send test message to ' . $url . '"}]');
        $refused = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', $url, 'token-for-a-test'));

        self::assertTrue($refused->isFailure());
        self::assertStringNotContainsString('/hooks/', $refused->getMessage());
    }

    /** The line that says which address a webhook calls names the address and not its trigger. */
    public function testTheInstalledUrlsLineNamesOnlyItsAddress(): void
    {
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"Tabularr","implementation":"Webhook","fields":[{"name":"url","value":"http://a:7676/hooks/triggers/2/x"}]}]');

        self::assertSame('Sonarr calls http://a:7676.', $this->webhookSetup()->installedUrl($this->sonarr(), 'Tabularr')->getMessage());
    }

    /**
     * A 500 whose reason is the app's own, such as its database being locked, is the app's answer and not
     * a test that reached nothing, so the save and the check say that the app answered with an error.
     */
    public function testAServerErrorOfTheAppItselfIsTheAppsOwnAnswer(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[]');
        $this->answer('POST', '/notification', 500, '{"message":"The database is locked"}');
        $this->answer('POST', '/notification/test', 500, '{"message":"database is locked","description":"System.Data.SQLite.SQLiteException"}');

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://172.18.0.1:7676/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));
        $checked = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Check', 'http://localhost:7676/hooks/check', 'code'));

        self::assertTrue($installed->isFailure());
        self::assertSame('Sonarr saved no webhook, because it answered with an error of its own: The database is locked', $installed->getMessage());
        self::assertTrue($checked->isFailure());
        self::assertSame('Sonarr could not send its test message, because it answered with an error of its own: database is locked', $checked->getMessage());
    }

    /**
     * The app answered the list and the template, so a save that takes longer than the wait is the
     * app's own test of the new address, which a firewall that drops the port holds. The answer says
     * so, names the app and the port, and carries a reason a caller reads without the words.
     */
    public function testInstallThatTimesOutWhileTheAppTestsTheAddressNamesThePort(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[{"id":4,"name":"Tabularr","implementation":"Webhook","fields":[]}]');
        $this->answers['PUT /notification/4'] = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out after 40001 milliseconds with 0 bytes received', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => ''];

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'http://192.168.1.170:7677/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isFailure());
        self::assertSame(MediaManagerWebhookSaveFailure::TestUnanswered, $installed->getFailureReason());
        self::assertSame(
            'Sonarr did not save the webhook within 40 seconds. Sonarr sends a test message to http://192.168.1.170:7677 before it saves a webhook, '
            . 'and that message got no answer, which is what happens when a firewall on the computer that runs Tabularr does not allow port 7677.',
            $installed->getMessage(),
        );
    }

    /**
     * The app answered the template, so a test that takes longer than the wait is the app waiting on
     * the address, which a firewall that drops the port holds. The check says the address got no
     * answer, rather than that the app did not answer Tabularr.
     */
    public function testACheckThatTimesOutWhileTheAppTestsTheAddressGotNoAnswer(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answers['POST /notification/test'] = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out after 40001 milliseconds with 0 bytes received', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => ''];

        $checked = $this->webhookSetup()->check($this->sonarr(), new MediaManagerWebhook('Tabularr Address Check', 'http://172.18.0.1:7698/hooks/check', 'code'));

        self::assertTrue($checked->isSuccess());
        self::assertSame(MediaManagerWebhookReach::NoAnswer, $checked->getValue()->reach);
        self::assertSame('Sonarr sent its test message to http://172.18.0.1:7698, and it got no answer within 40 seconds.', $checked->getValue()->detail);
    }

    /** A save the app never took, such as a refused connection, still says the app did not answer. */
    public function testInstallThatTheAppNeverTookStillSaysItDidNotAnswer(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[]');
        $this->answers['POST /notification'] = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to connect', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];

        $installed = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr', 'https://tabularr.example/hooks/triggers/2/sonarr-library-scan', 'token-for-a-test'));

        self::assertTrue($installed->isFailure());
        self::assertNull($installed->getFailureReason());
        self::assertSame('Tabularr could not ask Sonarr to save the webhook, because it did not answer.', $installed->getMessage());
    }

    /**
     * A request the app did not answer writes the one line every connection's failed request
     * writes, naming the connection, the request, and why, and the HTTP client writes none beside it.
     */
    public function testARequestTheAppDidNotAnswerWritesOneLineThatNamesTheConnection(): void
    {
        $this->answers['GET /notification'] = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to connect to sonarr.test port 8989: Connection refused', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];

        $found = $this->webhookSetup()->installedUrl($this->sonarr(), 'Tabularr');

        self::assertTrue($found->isFailure());
        $logFailure = array_map(static fn(array $sent): mixed => $sent['options']['log_failure'] ?? true, $this->sent);
        self::assertSame(array_fill(0, count($logFailure), false), $logFailure);
        $lines = $this->logger?->messagesAt(\App\Core\Models\LogLevel::Notice) ?? [];
        self::assertCount(1, $lines);
        self::assertSame('Sonarr did not answer at sonarr.test:8989; nothing is accepting connections there. GET http://sonarr.test:8989/api/v3/notification: Failed to connect to sonarr.test port 8989: Connection refused', $lines[0]);
    }

    /** An answer that refused the request writes the line once, and the message the page shows stays a sentence. */
    public function testARefusedRequestWritesOneLine(): void
    {
        $this->answer('GET', '/notification', 401, '');

        self::assertTrue($this->webhookSetup()->installedUrl($this->sonarr(), 'Tabularr')->isFailure());

        $lines = $this->logger?->messagesAt(\App\Core\Models\LogLevel::Notice) ?? [];
        self::assertCount(1, $lines);
        self::assertSame('Sonarr at sonarr.test:8989 refused the API key. GET http://sonarr.test:8989/api/v3/notification: HTTP 401', $lines[0]);
    }

    public function testInstalledUrlReadsTheWebhookOfThatName(): void
    {
        $this->answer('GET', '/notification', 200, '[{"id":9,"name":"Tabularr","implementation":"Webhook","fields":[{"name":"url","value":"http://a:7676/hooks/triggers/2/x"}]}]');

        self::assertSame('http://a:7676/hooks/triggers/2/x', $this->webhookSetup()->installedUrl($this->sonarr(), 'Tabularr')->getValue());
        self::assertSame('', $this->webhookSetup()->installedUrl($this->sonarr(), 'Other')->getValue());
    }

    /** The trigger wizard reads every Webhook connection by its id, name, and URL, and nothing of another kind. */
    public function testWebhooksListsEachWebhookByItsIdNameAndUrl(): void
    {
        $this->answer('GET', '/notification', 200, (string) json_encode([
            ['id' => 3, 'name' => 'Tabularr', 'implementation' => 'Webhook', 'fields' => [['name' => 'url', 'value' => 'http://a:7676/hooks/triggers/2/x']]],
            ['id' => 5, 'name' => 'Discord', 'implementation' => 'Discord', 'fields' => [['name' => 'url', 'value' => 'https://discord.example/hook']]],
            ['id' => 7, 'name' => 'Tabularr: Imports', 'implementation' => 'Webhook', 'fields' => []],
        ]));

        self::assertSame(
            [['id' => 3, 'name' => 'Tabularr', 'url' => 'http://a:7676/hooks/triggers/2/x'], ['id' => 7, 'name' => 'Tabularr: Imports', 'url' => '']],
            $this->webhookSetup()->webhooks($this->sonarr())->getValue(),
        );
    }

    /** A removal deletes the webhook by its id, and a webhook that is gone already counts as removed. */
    public function testRemoveDeletesTheWebhookAndTakesOneGoneAlready(): void
    {
        $this->answer('DELETE', '/notification/7', 200, '{}');
        $this->answer('DELETE', '/notification/8', 404, '');
        $this->answer('DELETE', '/notification/9', 0, '');

        $removed = $this->webhookSetup()->remove($this->sonarr(), 7, 'Tabularr: Imports');
        $gone = $this->webhookSetup()->remove($this->sonarr(), 8, 'Tabularr: Old');
        $unanswered = $this->webhookSetup()->remove($this->sonarr(), 9, 'Tabularr: Other');

        self::assertTrue($removed->isSuccess());
        self::assertSame('Removed the webhook "Tabularr: Imports" from Sonarr.', $removed->getMessage());
        self::assertTrue($gone->isSuccess());
        self::assertTrue($unanswered->isFailure());
        self::assertSame('Tabularr could not ask Sonarr to remove the webhook "Tabularr: Other", because it did not answer.', $unanswered->getMessage());
        self::assertSame(['DELETE', 'DELETE', 'DELETE'], array_column($this->sent, 'method'));
    }

    /**
     * A save the app refused because its test of the address failed carries a reason the trigger
     * wizard reads to name Tabularr Address as the fix, and a field the app refused carries none.
     */
    public function testASaveWhoseTestFailedSaysSoWithoutTheWords(): void
    {
        $this->answer('GET', '/notification/schema', 200, $this->schema());
        $this->answer('GET', '/notification', 200, '[]');
        $this->answer('POST', '/notification', 500, '{"message":"An error occurred while sending the request."}');
        $unreached = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr: Imports', 'http://172.18.0.1:7676/hooks/triggers/2/imports', 'token-for-a-test'));
        $this->answer('POST', '/notification', 400, '[{"propertyName":"Url","errorMessage":"Unable to post to webhook: [401:Unauthorized]"}]');
        $refused = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr: Imports', 'http://172.18.0.1:7676/hooks/triggers/2/imports', 'token-for-a-test'));
        $this->answer('POST', '/notification', 400, '[{"propertyName":"Name","errorMessage":"Should be unique"}]');
        $field = $this->webhookSetup()->install($this->sonarr(), new MediaManagerWebhook('Tabularr: Imports', 'http://172.18.0.1:7676/hooks/triggers/2/imports', 'token-for-a-test'));

        self::assertTrue($unreached->isFailure() && $refused->isFailure() && $field->isFailure());
        self::assertSame(MediaManagerWebhookSaveFailure::TestFailed, $unreached->getFailureReason());
        self::assertSame(MediaManagerWebhookSaveFailure::TestFailed, $refused->getFailureReason());
        self::assertNull($field->getFailureReason());
    }

    public function testAnAppThatRefusesTheKeyCannotBeAsked(): void
    {
        $this->answer('GET', '/notification', 401, '');

        $found = $this->webhookSetup()->installedUrl($this->sonarr(), 'Tabularr');

        self::assertTrue($found->isFailure());
        self::assertSame('Tabularr could not ask Sonarr to list its connections, because it refused the API key.', $found->getMessage());
    }

    private function webhookSetup(): ServarrWebhookSetup
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://sonarr.test:8989');
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $headers = [], mixed $body = null, array $options = []): array {
            $this->sent[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers, 'options' => $options];
            foreach ($this->answers as $key => $answer) {
                [$answerMethod, $suffix] = explode(' ', $key, 2);
                if ($answerMethod === $method && str_ends_with($url, '/api/v3' . $suffix)) {
                    return $answer;
                }
            }
            self::fail('Nothing answers ' . $method . ' ' . $url);
        });

        return new ServarrWebhookSetup(new ServarrConnectionContextFactory($registry), $http, $this->logger ??= new SpyLogger());
    }

    private function answer(string $method, string $suffix, int $status, string $body): void
    {
        $this->answers[$method . ' ' . $suffix] = ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
    }

    /** @return array<string, mixed> */
    private function bodyOf(string $method, string $suffix): array
    {
        foreach ($this->sent as $request) {
            if ($request['method'] === $method && str_ends_with($request['url'], '/api/v3' . $suffix)) {
                self::assertIsArray($request['body']);

                return Cast::toStringKeyedArray($request['body']);
            }
        }
        self::fail('Nothing was sent to ' . $method . ' ' . $suffix);
    }

    private function sonarr(): Connection
    {
        return new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.test', 8989, false, '', 'key-for-a-test', '');
    }

    /** Sonarr 4's Webhook template, with the event flags it lists, trimmed of the others. */
    private function schema(): string
    {
        return (string) json_encode([
            ['implementation' => 'Discord', 'fields' => []],
            [
                'implementation' => 'Webhook',
                'name' => '',
                'onGrab' => false,
                'onDownload' => false,
                'onUpgrade' => false,
                'onRename' => false,
                'onEpisodeFileDelete' => false,
                'onEpisodeFileDeleteForUpgrade' => false,
                'includeHealthWarnings' => false,
                'supportsOnGrab' => true,
                'presets' => [],
                'tags' => [],
                'fields' => [
                    ['name' => 'url', 'value' => null],
                    ['name' => 'method', 'value' => 1],
                    ['name' => 'username', 'value' => null],
                    ['name' => 'password', 'value' => null],
                    ['name' => 'headers', 'value' => []],
                ],
            ],
        ]);
    }
}
