<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Script\ScriptTargetSender;
use App\Tasks\User\Convert\Remux;
use App\Web\Controllers\NotificationController;
use App\Web\Http\Request;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Notifications\HostScript;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Settings → Notifications against the real container: the save rules, blank fields that keep
 * a stored secret, the reveal, the switch and the test that refuse a target that cannot send,
 * and a page that never prints an address, a header or a signing secret.
 */
final class NotificationControllerTest extends SettingsControllerFixture
{
    private const string URL = 'https://hooks.example.test/private-path-4f1c';
    private const string HEADERS = "Authorization: Bearer private-header-9d2e\nX-Room: Lounge";

    protected function setUp(): void
    {
        parent::setUp();
        // The Test button flushes at once, which would start a real sender process.
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(Result::successWithBool(false));
        $this->replace(NotificationSenderLauncher::class, $launcher);
    }

    public function testASavedWebhookKeepsItsEventsAndThePagePrintsNoSecret(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
            'kind'    => 'webhook',
            'name'    => 'Home Automation',
            'url'     => self::URL,
            'headers' => self::HEADERS,
            'events'  => [
                'task.finished' => ['tasks' => [TaskKeys::of(Remux::class)], 'changedOnly' => false],
                'health.alert'  => [],
            ],
            'path_mappings' => [['remote' => '/data/media', 'local' => '/media']],
        ])));

        self::assertSame(201, $status, (string) json_encode($payload));
        $target = $this->target($this->arrayValue($this->arrayValue($payload)['data'])['id']);
        self::assertTrue($target->isEnabled);
        self::assertSame(self::URL, $target->secrets['url']);
        self::assertSame(['Authorization' => 'Bearer private-header-9d2e', 'X-Room' => 'Lounge'], $target->secrets['headers']);
        self::assertIsString($target->secrets['signingSecret']);
        self::assertStringStartsWith('whsec_', $target->secrets['signingSecret']);
        self::assertSame([['remote' => '/data/media', 'local' => '/media']], $target->pathMappings);
        self::assertSame([
            'health.alert'  => ['severity' => 'warning'],
            'task.finished' => ['tasks' => [TaskKeys::of(Remux::class)], 'startedBy' => 'anyone', 'changedOnly' => false],
        ], $this->subscriptions($target->id));

        $page = $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody();
        self::assertStringContainsString('Home Automation', $page);
        self::assertStringContainsString('id="notification-target-modal"', $page);
        foreach (['private-path-4f1c', 'private-header-9d2e', substr($target->secrets['signingSecret'], 6)] as $secret) {
            self::assertStringNotContainsString($secret, $page . $this->logs());
        }
    }

    /**
     * With no media server, Media Server Shows the Wrong Episode says once what it needs and
     * cannot be checked, because it would never come. With a Plex, it is offered as before.
     */
    public function testAnEventThatNeedsAMediaServerSaysSoUntilOneIsConnected(): void
    {
        $row = static function (string $page): string {
            self::assertSame(1, preg_match('~<div class="notification-event" data-event="episode\.mismatch">(.*?)</label>~s', $page, $match));

            return $match[1] ?? '';
        };

        $page = function (): string {
            $this->controller()->index(new Request('GET', '/settings/notifications'));

            return $this->realRenderer->render('pages/settings/notifications.php', \App\Core\Utils\Cast::toStringKeyedArray($this->rendered['pages/settings/notifications.php']));
        };
        $without = $row($page());
        self::assertStringContainsString('<span class="choice-card__desc" data-event-needs>Needs a media server</span>', $without);
        self::assertStringContainsString('data-event-toggle disabled>', $without);

        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400,
                'ssl' => false, 'base_url' => '', 'api_key' => 'key']];

            return $document;
        });
        $with = $row($page());
        self::assertStringNotContainsString('Needs a media server', $with);
        self::assertStringContainsString('data-event-toggle>', $with);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedProvider(): iterable
    {
        yield 'no name' => [['name' => ' '], 'A target needs a name.'];
        yield 'a name that is not UTF-8' => [['name' => "Caf\xe9"], 'A target name must be valid UTF-8 text.'];
        yield 'a name in use' => [['name' => 'Taken'], 'A target named "Taken" already exists.'];
        yield 'a type not installed' => [['kind' => 'carrier-pigeon'], 'No target type named "carrier-pigeon" is installed.'];
        yield 'no address' => [['url' => ''], 'has no http or https address'];
        yield 'an address that is not http' => [['url' => 'ftp://hooks.example.test/in'], 'has no http or https address'];
        yield 'a header the app writes' => [['headers' => 'Content-Type: text/plain'], 'The Content-Type header is written by Tabularr'];
        yield 'a header line with no colon' => [['headers' => 'Authorization'], 'Write each header on its own line'];
        yield 'half a path rule' => [['path_mappings' => [['remote' => '/data', 'local' => '']]], 'A path rule needs both halves'];
        yield 'an event no target receives' => [['events' => ['test' => []]], 'A target cannot receive "test".'];
        yield 'a condition the event does not take' => [['events' => ['title.added' => ['severity' => 'error']]], 'takes no condition named "severity"'];
        yield 'a task this install lacks' => [['events' => ['task.failed' => ['tasks' => ['f00dcafe']]]], 'names a task this install does not have'];
        yield 'a library this install lacks' => [['events' => ['title.added' => ['libraries' => [404]]]], 'names a library this install does not have'];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('refusedProvider')]
    public function testASaveRefusesWhatCannotBeSent(array $fields, string $reason): void
    {
        $this->created('Taken', ['url' => self::URL]);

        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
            'kind' => 'webhook', 'name' => 'Receiver', 'url' => self::URL, 'events' => ['update.available' => []],
            ...$fields,
        ])));

        self::assertSame(400, $status);
        $message = $this->arrayValue($this->arrayValue($payload)['error'])['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString($reason, $message);
        self::assertSame(['Taken'], array_map(static fn(NotificationTarget $t): string => $t->name, $this->targets()));
    }

    public function testBlankSecretFieldsKeepTheStoredValuesUntilHeadersAreCleared(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL, 'headers' => ['X-Room' => 'Lounge'], 'signingSecret' => 'whsec_AAAA']);
        $edit = ['name' => 'Living Room', 'url' => '', 'headers' => '', 'events' => ['update.available' => []]];

        self::assertSame(200, $this->controller()->update($this->routed('/ui/settings/notifications/' . $id, $id, $edit))->getStatusCode());
        $kept = $this->target($id);
        self::assertSame('Living Room', $kept->name);
        self::assertSame(['url' => self::URL, 'headers' => ['X-Room' => 'Lounge'], 'signingSecret' => 'whsec_AAAA'], $kept->secrets);
        self::assertSame(['update.available' => []], $this->subscriptions($id));

        self::assertSame(200, $this->controller()->update($this->routed('/ui/settings/notifications/' . $id, $id, [...$edit, 'headers_cleared' => true]))->getStatusCode());
        self::assertSame(['url' => self::URL, 'signingSecret' => 'whsec_AAAA'], $this->target($id)->secrets);
    }

    public function testEachChatTypeSavesItsAddressAndAWrongOneIsRefused(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $addresses = [
            'discord' => ['https://discord.com/api/webhooks/1234/private-token-77ab', 'https://discord.com/channels/1/2', 'has no Discord webhook address'],
            'ntfy'    => ['https://ntfy.example.test/private-topic-88cd', 'https://ntfy.example.test/', 'has no topic address'],
            'apprise' => ['http://apprise.example.test/notify/private-key-99ef', 'http://apprise.example.test/', 'has no Apprise API address'],
        ];
        foreach ($addresses as $kind => [$good, $bad, $reason]) {
            [$refused, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
                'kind' => $kind, 'name' => 'Wrong ' . $kind, 'url' => $bad, 'events' => ['task.failed' => []],
            ])));
            self::assertSame(400, $refused, $kind);
            $message = $this->arrayValue($this->arrayValue($payload)['error'])['message'] ?? null;
            self::assertIsString($message);
            self::assertStringContainsString($reason, $message);

            [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
                'kind' => $kind, 'name' => 'Phone ' . $kind, 'url' => $good, 'token' => $kind === 'ntfy' ? 'tk_private-55aa' : '', 'events' => ['task.failed' => []],
            ])));
            self::assertSame(201, $status, (string) json_encode($payload));
            $target = $this->target($this->arrayValue($this->arrayValue($payload)['data'])['id']);
            self::assertSame($kind === 'ntfy' ? ['url' => $good, 'token' => 'tk_private-55aa'] : ['url' => $good], $target->secrets, $kind);
        }

        $page = $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody();
        self::assertStringContainsString('Phone discord', $page);
        foreach (['private-token-77ab', 'private-topic-88cd', 'private-key-99ef', 'tk_private-55aa'] as $secret) {
            self::assertStringNotContainsString($secret, $page . $this->logs());
        }
    }

    public function testAnAppriseTagIsStoredOpensTheDialogAndABlankOneRemovesIt(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
            'kind' => 'apprise', 'name' => 'Apprise', 'url' => 'http://apprise.example.test/notify/locked', 'tag' => ' devops ', 'events' => ['task.failed' => []],
        ])));
        self::assertSame(201, $status, (string) json_encode($payload));
        $id = $this->arrayValue($this->arrayValue($payload)['data'])['id'];
        self::assertIsInt($id);
        self::assertSame(['tag' => 'devops'], $this->target($id)->settings);
        self::assertStringContainsString('&quot;tag&quot;:&quot;devops&quot;', $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody());

        $edit = ['name' => 'Apprise', 'url' => '', 'tag' => '', 'events' => ['task.failed' => []]];
        self::assertSame(200, $this->controller()->update($this->routed('/x', $id, $edit))->getStatusCode());
        self::assertSame([], $this->target($id)->settings);
    }

    public function testADiscordNameIsStoredOpensTheDialogAndABlankOneRemovesIt(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $body = ['kind' => 'discord', 'name' => 'Discord', 'url' => 'https://discord.com/api/webhooks/1234/private-token-77ab', 'post_as' => ' Tabularr ', 'events' => ['task.failed' => []]];
        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', $body)));
        self::assertSame(201, $status, (string) json_encode($payload));
        $id = $this->arrayValue($this->arrayValue($payload)['data'])['id'];
        self::assertIsInt($id);
        self::assertSame(['postAs' => 'Tabularr'], $this->target($id)->settings);
        self::assertStringContainsString('&quot;postAs&quot;:&quot;Tabularr&quot;', $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody());

        self::assertSame(400, $this->controller()->update($this->routed('/x', $id, [...$body, 'url' => '', 'post_as' => 'Discord Alerts']))->getStatusCode());
        self::assertSame(200, $this->controller()->update($this->routed('/x', $id, [...$body, 'url' => '', 'post_as' => '']))->getStatusCode());
        self::assertSame([], $this->target($id)->settings);
    }

    public function testAChatTargetSavesItsMessageChoicesForTheEventsItReceives(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $body = [
            'kind' => 'discord', 'name' => 'Discord', 'url' => 'https://discord.com/api/webhooks/1234/private-token-77ab',
            'events'   => ['task.failed' => [], 'title.added' => []],
            'messages' => [
                'task.failed'   => ['template' => ' {subject} failed: {error} ', 'hiddenFacts' => ['duration']],
                'title.added'   => ['template' => '{message}', 'hiddenFacts' => []],
                'scan.finished' => ['template' => '{folder}', 'hiddenFacts' => []],
            ],
        ];
        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', $body)));
        self::assertSame(201, $status, (string) json_encode($payload));
        $id = $this->arrayValue($this->arrayValue($payload)['data'])['id'];
        self::assertIsInt($id);

        self::assertSame(['messages' => ['task.failed' => ['template' => '{subject} failed: {error}', 'hiddenFacts' => ['duration']]]], $this->target($id)->settings);
        $page = $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody();
        self::assertStringContainsString(ViewEscape::escape('"messages":{"task.failed":{"template":"{subject} failed: {error}"'), $page);
        self::assertStringContainsString('data-message-fact="started_by"', $page);

        $refused = [...$body, 'messages' => ['task.failed' => ['template' => 'Look at {poster}']]];
        [$status, $payload] = $this->jsonResponse($this->controller()->update($this->routed('/x', $id, $refused)));
        self::assertSame(400, $status);
        self::assertSame("Task Failed's message names {poster}, which this event does not carry.", $this->arrayValue($this->arrayValue($payload)['error'])['message'] ?? null);

        $webhook = $this->controller()->create($this->post('/ui/settings/notifications', [...$body, 'kind' => 'webhook', 'name' => 'Hook', 'url' => self::URL]));
        self::assertSame(201, $webhook->getStatusCode());
        $hook = array_values(array_filter($this->targets(), static fn(NotificationTarget $target): bool => $target->name === 'Hook'));
        self::assertSame([], $hook[0]->settings ?? null, 'A webhook sends the envelope, so it stores no message choices.');
    }

    public function testABlankTokenKeepsTheStoredOneUntilItIsRemoved(): void
    {
        $created = $this->service(NotificationTargetRepository::class)->create('Phone', 'ntfy', true, [], ['url' => 'https://ntfy.sh/alerts', 'token' => 'tk_kept']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $id = $created->getValue();
        $edit = ['name' => 'Phone', 'url' => '', 'token' => '', 'events' => ['task.failed' => []]];

        self::assertSame(200, $this->controller()->update($this->routed('/x', $id, $edit))->getStatusCode());
        self::assertSame(['url' => 'https://ntfy.sh/alerts', 'token' => 'tk_kept'], $this->target($id)->secrets);
        [$status, $payload] = $this->jsonResponse($this->controller()->reveal($this->routed('/x', $id, ['field' => 'token'])));
        self::assertSame([200, 'tk_kept'], [$status, $this->arrayValue($this->arrayValue($payload)['data'])['value']]);

        self::assertSame(200, $this->controller()->update($this->routed('/x', $id, [...$edit, 'token_cleared' => true]))->getStatusCode());
        self::assertSame(['url' => 'https://ntfy.sh/alerts'], $this->target($id)->secrets);
    }

    /** A stored token or header set follows an address change only to the same server. */
    public function testAStoredCredentialFollowsAnAddressOnlyToTheSameServer(): void
    {
        $created = $this->service(NotificationTargetRepository::class)->create('Phone', 'ntfy', true, [], ['url' => 'https://ntfy.sh/alerts', 'token' => 'tk_kept']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $phone = $created->getValue();
        $edit = ['name' => 'Phone', 'token' => '', 'events' => ['task.failed' => []]];

        self::assertSame(200, $this->controller()->update($this->routed('/x', $phone, [...$edit, 'url' => 'https://NTFY.sh:443/other-topic']))->getStatusCode());
        self::assertSame(['url' => 'https://NTFY.sh:443/other-topic', 'token' => 'tk_kept'], $this->target($phone)->secrets);
        self::assertSame(200, $this->controller()->update($this->routed('/x', $phone, [...$edit, 'url' => 'https://ntfy.example.net/alerts']))->getStatusCode());
        self::assertSame(['url' => 'https://ntfy.example.net/alerts'], $this->target($phone)->secrets);
        self::assertSame(200, $this->controller()->update($this->routed('/x', $phone, [...$edit, 'url' => 'https://ntfy.sh/alerts', 'token' => 'tk_new']))->getStatusCode());
        self::assertSame(['url' => 'https://ntfy.sh/alerts', 'token' => 'tk_new'], $this->target($phone)->secrets);

        $hook = $this->created('Home Automation', ['url' => self::URL, 'headers' => ['Authorization' => 'Bearer x']]);
        $hookEdit = ['name' => 'Home Automation', 'headers' => '', 'events' => ['task.failed' => []]];
        $samePath = rtrim(self::URL, '/') . '/another-path';
        self::assertSame(200, $this->controller()->update($this->routed('/x', $hook, [...$hookEdit, 'url' => $samePath]))->getStatusCode());
        self::assertSame(['Authorization' => 'Bearer x'], $this->target($hook)->secrets['headers'] ?? null);
        self::assertSame(200, $this->controller()->update($this->routed('/x', $hook, [...$hookEdit, 'url' => 'https://hooks.example.net/in']))->getStatusCode());
        self::assertArrayNotHasKey('headers', $this->target($hook)->secrets);
        self::assertSame('https://hooks.example.net/in', $this->target($hook)->secrets['url'] ?? null);
    }

    public function testARevealAnswersOneStoredValueAndNothingElse(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL, 'headers' => ['Authorization' => 'Bearer x', 'X-Room' => 'Lounge']]);

        foreach (['url' => self::URL, 'headers' => "Authorization: Bearer x\nX-Room: Lounge"] as $field => $value) {
            [$status, $payload] = $this->jsonResponse($this->controller()->reveal($this->routed('/x', $id, ['field' => $field])));
            self::assertSame([200, $value], [$status, $this->arrayValue($this->arrayValue($payload)['data'])['value']]);
        }
        self::assertSame(400, $this->controller()->reveal($this->routed('/x', $id, ['field' => 'name']))->getStatusCode());
        self::assertSame(404, $this->controller()->reveal($this->routed('/x', $id + 1, ['field' => 'url']))->getStatusCode());
    }

    public function testATargetThatCannotSendIsNeitherSwitchedOnNorTested(): void
    {
        $id = $this->created('Imported', [], false);

        [$status, $payload] = $this->jsonResponse($this->controller()->setEnabled($this->routed('/x', $id, ['enabled' => true])));
        self::assertSame(400, $status);
        self::assertStringContainsString('Cannot send.', (string) json_encode($payload));
        self::assertFalse($this->target($id)->isEnabled);
        self::assertSame(400, $this->controller()->test($this->routed('/x', $id))->getStatusCode());

        $off = $this->created('Switched Off', ['url' => self::URL], false);
        [$status, $payload] = $this->jsonResponse($this->controller()->test($this->routed('/x', $off)));
        self::assertSame(400, $status);
        self::assertStringContainsString('Switch the target on to test it.', (string) json_encode($payload));
        self::assertSame(200, $this->controller()->setEnabled($this->routed('/x', $off, ['enabled' => true]))->getStatusCode());
        self::assertTrue($this->target($off)->isEnabled);
    }

    public function testATestWritesOneDeliveryForTheTargetItNames(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL]);
        $other = $this->created('Other', ['url' => self::URL]);

        [$status, $payload] = $this->jsonResponse($this->controller()->test($this->routed('/x', $id)));

        self::assertSame(202, $status);
        $eventId = $this->arrayValue($this->arrayValue($payload)['data'])['eventId'];
        self::assertSame([[$eventId, 'test']], array_map(static fn(NotificationDelivery $d): array => [$d->eventId, $d->eventKind], $this->deliveries($id)));
        self::assertSame([], $this->deliveries($other));
    }

    /** A delivery a preview stored would be sent by whichever server next starts a sender. */
    public function testAServerThatRunsNoJobsRefusesATestAndStoresNoDelivery(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL]);

        putenv('APP_DISABLE_JOBS=1');
        try {
            [$status, $payload] = $this->jsonResponse($this->controller()->test($this->routed('/x', $id)));
        } finally {
            putenv('APP_DISABLE_JOBS');
        }

        self::assertSame(400, $status);
        self::assertStringContainsString('This server runs no jobs', (string) json_encode($payload));
        self::assertSame([], $this->deliveries($id));
    }

    public function testDeleteRemovesTheTargetItsEventsAndItsLog(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL]);
        self::assertSame(202, $this->controller()->test($this->routed('/x', $id))->getStatusCode());
        self::assertCount(1, $this->deliveries($id));

        self::assertSame(200, $this->controller()->delete($this->routed('/x', $id))->getStatusCode());

        self::assertSame([], $this->targets());
        self::assertSame([], $this->subscriptions($id));
        self::assertSame([], $this->deliveries($id));
    }

    public function testRegeneratingTheSigningSecretAnswersTheNewOne(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL, 'signingSecret' => 'whsec_AAAA']);

        [$status, $payload] = $this->jsonResponse($this->controller()->regenerateSigningSecret($this->routed('/x', $id)));

        self::assertSame(200, $status);
        $minted = $this->arrayValue($this->arrayValue($payload)['data'])['value'];
        self::assertIsString($minted);
        self::assertNotSame('whsec_AAAA', $minted);
        self::assertSame($minted, $this->target($id)->secrets['signingSecret']);
        self::assertSame(self::URL, $this->target($id)->secrets['url']);
    }

    /**
     * A Script target is approved for its file as it is when switched on, and a switch off
     * drops the approval. The page shows the folder, its files and the warning.
     */
    public function testAScriptTargetIsApprovedWhenSwitchedOnAndThePageWarns(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $name = HostScript::recorder(AppDataRoot::scriptsDir(), 'home');
        $path = AppDataRoot::scriptsDir() . '/' . $name;
        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
            'kind' => 'script', 'name' => 'Home Script', 'script' => $name, 'time_limit' => '30', 'events' => ['update.available' => []],
        ])));
        self::assertSame(201, $status, (string) json_encode($payload));
        $id = $this->arrayValue($this->arrayValue($payload)['data'])['id'];
        self::assertIsInt($id);
        $target = $this->target($id);
        self::assertTrue($target->isEnabled);
        self::assertSame($name, $target->scriptName);
        self::assertSame(hash_file('sha256', $path), $target->scriptSha256);
        self::assertSame([ScriptTargetSender::SETTING_TIME_LIMIT => 30], $target->settings);

        $page = $this->controller()->index(new Request('GET', '/settings/notifications'))->getBody();
        self::assertStringContainsString("A script runs as Tabularr's own account and can read, change, or delete anything Tabularr can.", $page);
        self::assertStringContainsString(ViewEscape::shownPath(PathNormalizer::forDisplay(PathNormalizer::normalize(AppDataRoot::scriptsDir()))), $page);
        self::assertStringContainsString(htmlspecialchars((string) json_encode([$name]), ENT_QUOTES), $page);

        self::assertSame(200, $this->controller()->setEnabled($this->routed('/ui/settings/notifications/' . $id . '/enabled', $id, ['enabled' => false]))->getStatusCode());
        self::assertNull($this->target($id)->scriptSha256);
        file_put_contents($path, "\n", FILE_APPEND);
        self::assertSame(200, $this->controller()->setEnabled($this->routed('/ui/settings/notifications/' . $id . '/enabled', $id, ['enabled' => true]))->getStatusCode());
        self::assertSame(hash_file('sha256', $path), $this->target($id)->scriptSha256);

        file_put_contents($path, "\n", FILE_APPEND);
        $list = $this->controller()->listPartial(new Request('GET', '/settings/notifications/list'))->getBody();
        self::assertStringContainsString($name . ' changed since the target was switched on.', $list);
        $repository = $this->service(NotificationTargetRepository::class);
        self::assertTrue($repository->switchOffChangedScript($id, (string) $this->target($id)->scriptSha256)->getValue());
        $list = $this->controller()->listPartial(new Request('GET', '/settings/notifications/list'))->getBody();
        self::assertStringContainsString('Switched off because ' . $name . ' changed.', $list);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedScriptProvider(): iterable
    {
        yield 'no script' => ['', 'Choose the script this target runs.'];
        yield 'a parent folder' => ['../outside.cmd', 'is not the name of a file in'];
        yield 'a folder' => ['sub', 'is a folder'];
        yield 'a file that is not there' => ['missing.cmd', 'No file named missing.cmd'];
        yield 'a file the host cannot run' => ['notes.txt', HostPlatform::current()->isWindows() ? 'cannot run on Windows' : 'needs the executable bit'];
    }

    #[DataProvider('refusedScriptProvider')]
    public function testAScriptSaveRefusesAFileTheFolderRulesRefuse(string $script, string $reason): void
    {
        mkdir(AppDataRoot::scriptsDir() . '/sub', 0777, true);
        file_put_contents(AppDataRoot::scriptsDir() . '/notes.txt', 'notes');

        [$status, $payload] = $this->jsonResponse($this->controller()->create($this->post('/ui/settings/notifications', [
            'kind' => 'script', 'name' => 'Refused', 'script' => $script, 'events' => ['update.available' => []],
        ])));

        self::assertSame(400, $status);
        $message = $this->arrayValue($this->arrayValue($payload)['error'])['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString($reason, $message);
        self::assertSame([], $this->targets());
    }

    private function controller(): NotificationController
    {
        return $this->service(NotificationController::class);
    }

    /** @param array<string, mixed> $body */
    private function routed(string $path, int $id, array $body = []): Request
    {
        return new Request('POST', $path, [], [], $body, ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $secrets */
    private function created(string $name, array $secrets, bool $enabled = true): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, 'webhook', $enabled, [], $secrets);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    private function target(mixed $id): NotificationTarget
    {
        $found = $this->service(NotificationTargetRepository::class)->find(is_int($id) ? $id : 0);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $target = $found->getValue();
        self::assertInstanceOf(NotificationTarget::class, $target);

        return $target;
    }

    /** @return list<NotificationTarget> */
    private function targets(): array
    {
        $all = $this->service(NotificationTargetRepository::class)->all();
        self::assertTrue($all->isSuccess(), $all->getMessage());

        return $all->getValue();
    }

    /** @return array<string, array<string, mixed>> */
    private function subscriptions(int $id): array
    {
        $all = $this->service(NotificationTargetRepository::class)->subscriptionsByTarget();
        self::assertTrue($all->isSuccess(), $all->getMessage());
        $mine = $all->getValue()[$id] ?? [];
        ksort($mine);

        return $mine;
    }

    /** @return list<NotificationDelivery> */
    private function deliveries(int $id): array
    {
        $listed = $this->service(NotificationDeliveryRepository::class)->listForTarget($id, 50);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        return $listed->getValue();
    }

}
