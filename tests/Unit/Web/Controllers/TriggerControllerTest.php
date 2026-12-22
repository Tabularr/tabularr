<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\ApiTokenRepository;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\AppAddress;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventRecorder;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhook;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Controllers\TriggerController;
use App\Web\Http\Request;
use App\Web\Http\RequestTimeLimit;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CsrfService;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Services\MediaManagerTriggerWebhook;
use App\Web\Services\SubtitleManagerTriggerWebhook;
use App\Web\Setup\AddressCheckCode;
use App\Web\Setup\AppReachCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\WebhookReadersFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\UnusedTempPath;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Triggers page's controller over the real schema: the wizard saves each source, the
 * row actions write, and the list and activity views read what was stored.
 */
final class TriggerControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;
    private TriggerRepository $triggers;
    private TriggerReceiptRepository $receipts;
    private TaskPresetRepository $presets;
    private ApiTokenRepository $tokens;
    private TriggerController $controller;

    /** The address the fake Bazarr's webhook calls. */
    private string $bazarrUrl = '';

    /** @var list<array{string, string}> each URL and token written into the fake Bazarr */
    private array $bazarrWrites = [];

    /** Whether the fake Bazarr answers when asked for its webhook. */
    private bool $bazarrAnswers = true;

    /** Whether the address Tabularr checks before it writes Bazarr's webhook leads to this Tabularr, rather than a server that answers every request. */
    private bool $addressLeadsHere = true;

    /** The check codes of this test's install, which the fake address hands to the hook when it leads here. */
    private AddressCheckCode $checkCode;

    protected function setUp(): void
    {
        $_SESSION['_csrf_token'] = 'tok';
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('DELETE FROM task_presets');

        $resultHandler = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $this->presets = new TaskPresetRepository($mainDatabase, $runners, $logger, $resultHandler, $registry);
        $this->tokens = new ApiTokenRepository($mainDatabase, $logger, $runners);
        $this->receipts = new TriggerReceiptRepository($mainDatabase, $runners, $logger);
        $readers = WebhookReadersFactory::create();
        $this->triggers = new TriggerRepository($mainDatabase, $runners, $logger, $resultHandler, $registry, $this->presets, $this->tokens, $readers, $this->receipts);

        $this->checkCode = new AddressCheckCode(UnusedTempPath::with('address-check-', '.key'));
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('tok');
        $this->controller = new TriggerController(
            $this->triggers,
            $this->receipts,
            $registry,
            $this->presets,
            $this->tokens,
            $readers,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $csrf,
            $resultHandler,
            $logger,
            new MercureSettings('', null, null, false),
            $this->subtitleWebhook($resultHandler, $logger),
            $this->appWebhook($resultHandler, $logger),
            new AppAddress(self::createStub(Config::class)),
            new PlainHttpVisitor(new AuthPolicyFactory(self::createStub(Config::class)), self::createStub(Config::class)),
        );
    }

    /** The service that adds a trigger's webhook to Sonarr, Radarr, or Lidarr, here with no such connection. */
    private function appWebhook(ResultHandler $resultHandler, LoggerInterface $logger): MediaManagerTriggerWebhook
    {
        $connections = self::createStub(ConnectionRegistry::class);
        $setups = new MediaManagerWebhookSetups([]);

        return new MediaManagerTriggerWebhook(
            $connections,
            $setups,
            new AppReachCheck($connections, $setups, new AddressCheckCode(UnusedTempPath::with('address-check-', '.key')), self::createStub(HttpClient::class), $resultHandler, new RequestTimeLimit()),
            $this->triggers,
            $this->tokens,
            new AppAddress(self::createStub(Config::class)),
            new RequestTimeLimit(),
            self::createStub(EventRecorder::class),
            $resultHandler,
            $logger,
            new TaskRegistry(),
        );
    }

    /** The service that writes a trigger into a Bazarr connection, here a fake that writes nothing out. */
    private function subtitleWebhook(ResultHandler $resultHandler, LoggerInterface $logger): SubtitleManagerTriggerWebhook
    {
        $bazarr = new Connection('bazarr', 'Bazarr', 'bazarr', true, 'bazarr.invalid', 6767, false, '', 'key', '');
        $connections = self::createStub(ConnectionRegistry::class);
        $connections->method('getEnabledConnections')->willReturn(['bazarr' => $bazarr]);
        $connections->method('getConnections')->willReturn(['bazarr' => $bazarr]);
        $connections->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $id === 'bazarr' ? $bazarr : null);
        $setup = new class ($this) implements SubtitleManagerWebhookSetup {
            public function __construct(private readonly TriggerControllerTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function installed(Connection $connection): Result
            {
                return $this->test->bazarrAnswers()
                    ? Result::successWithNullableObject($this->test->bazarrWebhook(), SubtitleManagerWebhook::class, '', LogLevel::Debug)
                    : Result::dependencyFailure('Bazarr did not answer.', LogLevel::Notice);
            }

            public function install(Connection $connection, string $url, #[\SensitiveParameter] string $token): Result
            {
                $this->test->bazarrWrote($url, $token);

                return Result::success();
            }
        };

        // The address the wizard's URL starts with, which hands the check code to this test's hook
        // when it leads here and answers 200 without it when it is a server that answers every request.
        $address = new class ($this) extends HttpClient {
            public function __construct(private readonly TriggerControllerTest $test)
            {
                // No parent constructor: nothing is sent.
            }

            public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
            {
                $this->test->checkArrived($headers);

                return ['ok' => true, 'status' => 200, 'body' => '{}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            }
        };

        return new SubtitleManagerTriggerWebhook(
            $connections,
            new SubtitleManagerWebhookSetups(['bazarr' => $setup]),
            $this->triggers,
            $this->tokens,
            new AppReachCheck($connections, new MediaManagerWebhookSetups([]), $this->checkCode, $address, $resultHandler, new RequestTimeLimit()),
            new RequestTimeLimit(),
            self::createStub(EventRecorder::class),
            $resultHandler,
            $logger,
        );
    }

    /**
     * Hands the check code Tabularr posted to this test's hook, as the hook does, when the address
     * leads to this Tabularr.
     *
     * @param array<int, string> $headers
     */
    public function checkArrived(#[\SensitiveParameter] array $headers): void
    {
        foreach ($headers as $header) {
            if ($this->addressLeadsHere && str_starts_with($header, 'Authorization: Bearer ')) {
                $this->checkCode->accept(substr($header, strlen('Authorization: Bearer ')));
            }
        }
    }

    public function bazarrAnswers(): bool
    {
        return $this->bazarrAnswers;
    }

    public function bazarrWebhook(): ?SubtitleManagerWebhook
    {
        return $this->bazarrUrl === '' ? null : new SubtitleManagerWebhook($this->bazarrUrl, true);
    }

    public function bazarrWrote(string $url, #[\SensitiveParameter] string $token): void
    {
        $this->bazarrWrites[] = [$url, $token];
        $this->bazarrUrl = $url;
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return array<string, array{string}> */
    public static function sources(): array
    {
        return ['sonarr' => ['sonarr'], 'radarr' => ['radarr'], 'lidarr' => ['lidarr'], 'bazarr' => ['bazarr'], 'script' => ['script']];
    }

    /** The wizard's Save stores every source, enabled, with its preset and token. */
    #[DataProvider('sources')]
    public function testTheWizardSavesEachSource(string $source): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $preset = self::assertSucceeded($this->presets->createPreset('Keep forced', $task));
        $token = $this->token();

        $response = $this->controller->create($this->post('/ui/settings/triggers', [
            'name' => '  ' . ucfirst($source) . ' hook ', 'source' => $source, 'task_key' => $task,
            'preset_ids' => [(string) $preset], 'token_id' => $token,
        ]));

        self::assertSame(201, $response->getStatusCode());
        $id = $this->payloadInt($response, 'id');
        $trigger = self::assertSucceeded($this->triggers->getById($id));
        self::assertSame(ucfirst($source) . ' hook', $trigger->name);
        self::assertSame($source, $trigger->source);
        self::assertSame([$preset], $trigger->presetIds);
        self::assertSame($token, $trigger->tokenId);
        self::assertTrue($trigger->isEnabled);
    }

    /** Edit Tracks keeps several presets in the order the wizard sent them. */
    public function testTheWizardSavesEditTracksPresetsInOrder(): void
    {
        $task = TaskKeys::of(EditTracks::class);
        $first = self::assertSucceeded($this->presets->createPreset('Audio', $task));
        $second = self::assertSucceeded($this->presets->createPreset('Subtitles', $task));

        $response = $this->controller->create($this->post('/ui/settings/triggers', [
            'name' => 'Tracks', 'source' => 'sonarr', 'task_key' => $task, 'preset_ids' => [$second, $first, $second], 'token_id' => $this->token(),
        ]));

        self::assertSame([$second, $first], self::assertSucceeded($this->triggers->getById($this->payloadInt($response, 'id')))->presetIds);
    }

    public function testARefusedSaveAnswers400WithTheRepositorysReason(): void
    {
        $this->trigger('Sonarr imports');

        $response = $this->controller->create($this->post('/ui/settings/triggers', [
            'name' => 'sonarr IMPORTS', 'source' => 'sonarr', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'token_id' => $this->token('tbr_b'),
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('A trigger named \"sonarr IMPORTS\" already exists.', $response->getBody());
    }

    public function testATokenThatMayNotFireIsRefused(): void
    {
        $response = $this->controller->create($this->post('/ui/settings/triggers', [
            'name' => 'Sonarr', 'source' => 'sonarr', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class),
            'token_id' => $this->token('tbr_launch', ['tasks:run']),
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('lacks the triggers:fire scope', $response->getBody());
    }

    /** An update replaces the fields and keeps whether the trigger is enabled. */
    public function testAnUpdateReplacesTheFieldsAndKeepsTheEnabledState(): void
    {
        $id = $this->trigger('Sonarr imports');
        self::assertSucceeded($this->triggers->setEnabled($id, false));
        $token = $this->token('tbr_other');

        $response = $this->controller->update($this->post('/ui/settings/triggers/' . $id, [
            'name' => 'Bazarr subtitles', 'source' => 'bazarr', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'token_id' => $token,
        ], $id));

        self::assertSame(200, $response->getStatusCode());
        $trigger = self::assertSucceeded($this->triggers->getById($id));
        self::assertSame('Bazarr subtitles', $trigger->name);
        self::assertSame('bazarr', $trigger->source);
        self::assertSame($token, $trigger->tokenId);
        self::assertFalse($trigger->isEnabled);
    }

    public function testTheSwitchTurnsATriggerOffAndOn(): void
    {
        $id = $this->trigger('Sonarr imports');

        self::assertSame(200, $this->controller->setEnabled($this->post('/x', ['enabled' => false], $id))->getStatusCode());
        self::assertFalse(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
        self::assertSame(200, $this->controller->setEnabled($this->post('/x', ['enabled' => true], $id))->getStatusCode());
        self::assertTrue(self::assertSucceeded($this->triggers->getById($id))->isEnabled);
    }

    public function testAMissingTriggerAnswers404(): void
    {
        self::assertSame(404, $this->controller->setEnabled($this->post('/x', ['enabled' => true], 404))->getStatusCode());
        self::assertSame(404, $this->controller->delete($this->post('/x', [], 404))->getStatusCode());
    }

    public function testDeleteRemovesTheTriggerAndItsActivity(): void
    {
        $id = $this->trigger('Sonarr imports');
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Queued, 'Download', 1, null, 12));

        self::assertSame(200, $this->controller->delete($this->post('/x', [], $id))->getStatusCode());

        self::assertTrue($this->triggers->getById($id)->isFileNotFoundFailure());
        self::assertSame([], self::assertSucceeded($this->receipts->listForTrigger($id)));
    }

    /** The list names the task, the presets and the newest receipt of each trigger. */
    public function testTheListShowsEachTriggerWithItsNewestRequest(): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $preset = self::assertSucceeded($this->presets->createPreset('Keep forced', $task));
        $id = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', $task, [$preset], $this->token(), true));
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Rejected, null, 0, 'The request carried another token.'));
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Queued, 'Download', 1, null, 77));

        $html = $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody();

        self::assertStringContainsString('Sonarr imports', $html);
        self::assertStringContainsString('Clean Subtitle Files', $html);
        self::assertStringContainsString('Preset: Keep forced', $html);
        self::assertStringContainsString('Accepted', $html);
        self::assertStringNotContainsString('Rejected', $html, 'Only the newest receipt shows in the list.');
        self::assertStringNotContainsString('Needs a token', $html);
    }

    /** @return array<string, array{string}> */
    public static function tokenStates(): array
    {
        return [
            'no token'     => ['none'],
            'revoked'      => ['revoked'],
            'expired'      => ['expired'],
            'not scoped'   => ['unscoped'],
            'deleted'      => ['deleted'],
        ];
    }

    /**
     * A trigger whose token cannot authenticate never holds a receipt, because the guard
     * answers 401 first, so the row reads the token's own state.
     */
    #[DataProvider('tokenStates')]
    public function testARowSaysWhenItsTriggerNeedsAToken(string $state): void
    {
        $task = TaskKeys::of(CleanSubtitleFiles::class);
        $token = $this->token();
        $id = self::assertSucceeded($this->triggers->create('Sonarr imports', 'sonarr', $task, [], $token, true));
        match ($state) {
            'none'     => $this->db->exec('UPDATE triggers SET token_id = NULL WHERE id = ' . $id),
            'revoked'  => self::assertSucceeded($this->tokens->revoke($token)),
            'expired'  => $this->db->exec("UPDATE api_tokens SET expires_at = '2020-01-01 00:00:00' WHERE id = " . $token),
            'unscoped' => $this->db->exec("UPDATE api_tokens SET scopes = '[\"tasks:run\"]' WHERE id = " . $token),
            'deleted'  => $this->db->exec('DELETE FROM api_tokens WHERE id = ' . $token),
            default    => null,
        };

        $html = $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody();

        self::assertStringContainsString('Needs a token.', $html);
    }

    public function testTheActivityListsTheTriggersReceipts(): void
    {
        $id = $this->trigger('Sonarr imports');
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Queued, 'Download', 2, null, 4411));
        self::assertSucceeded($this->receipts->record($id, TriggerOutcome::Ignored, null, 0, 'The trigger is disabled.'));

        $html = $this->controller->activity(new Request('GET', '/settings/triggers/' . $id . '/activity', routeParams: ['id' => $id]))->getBody();

        self::assertSame(2, substr_count($html, 'class="triggers-receipt"'));
        self::assertStringContainsString('/tasks?job=4411', $html);
        self::assertStringContainsString('The trigger is disabled.', $html);
    }

    public function testTheActivityOfAMissingTriggerSaysSo(): void
    {
        $html = $this->controller->activity(new Request('GET', '/settings/triggers/9/activity', routeParams: ['id' => 9]))->getBody();

        self::assertStringContainsString('This trigger no longer exists.', $html);
    }

    /** The page renders the list and the wizard together. */
    public function testThePageCarriesTheListAndTheWizard(): void
    {
        $this->trigger('Sonarr imports');

        $html = $this->controller->index(new Request('GET', '/settings/triggers'))->getBody();

        self::assertStringContainsString('id="triggers-list"', $html);
        self::assertStringContainsString('id="webhook-setup-modal"', $html);
        self::assertStringContainsString('data-trigger-name="Sonarr imports"', $html);
    }

    /** The wizard of a Bazarr trigger offers to set it in each Bazarr connection. */
    public function testTheWizardOffersToSetTheTriggerInEachBazarrConnection(): void
    {
        $html = $this->controller->index(new Request('GET', '/settings/triggers'))->getBody();

        self::assertStringContainsString('data-wizard-set-subtitle-webhook="bazarr" data-wizard-set-name="Bazarr" title="Set in Bazarr" data-title-value><span class="btn__cut">Set in <bdi>Bazarr</bdi></span></button>', $html);
    }

    /**
     * Set in Bazarr writes the trigger's URL and token into Bazarr's webhook, and when that webhook
     * calls an address that is not this trigger it answers the address and writes nothing until
     * the person answers Replace.
     */
    public function testSettingABazarrTriggerAsksBeforeItReplacesAnotherAddress(): void
    {
        $id = self::assertSucceeded($this->triggers->create('Bazarr subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $this->token(), true));
        $url = 'http://192.168.1.10:7676/hooks/triggers/' . self::assertSucceeded($this->triggers->getById($id))->uid . '/bazarr-subtitles';
        $this->bazarrUrl = 'http://autopulse.invalid:2875/triggers/bazarr';

        $asked = $this->controller->writeSubtitleManagerWebhook($this->post('/ui/settings/triggers/' . $id . '/subtitle-manager-webhook', ['connection' => 'bazarr', 'url' => $url], $id));
        self::assertSame(200, $asked->getStatusCode());
        self::assertSame(['written' => false, 'current' => 'http://autopulse.invalid:2875/triggers/bazarr', 'message' => ''], $this->payload($asked));
        self::assertSame([], $this->bazarrWrites);

        $written = $this->controller->writeSubtitleManagerWebhook($this->post('/ui/settings/triggers/' . $id . '/subtitle-manager-webhook', ['connection' => 'bazarr', 'url' => $url, 'replace' => true], $id));
        self::assertTrue($this->payload($written)['written']);
        self::assertSame([[$url, 'tbr_trigger']], $this->bazarrWrites);

        // Bazarr now calls this trigger, so a second write asks nothing.
        $this->controller->writeSubtitleManagerWebhook($this->post('/ui/settings/triggers/' . $id . '/subtitle-manager-webhook', ['connection' => 'bazarr', 'url' => $url], $id));
        self::assertCount(2, $this->bazarrWrites);
    }

    /**
     * Set in Bazarr writes the token only to an address that leads to this Tabularr, because Bazarr
     * sends it at its next subtitle event, and a mistyped address where another server answers every
     * request would receive it.
     */
    public function testSetInBazarrWritesNoTokenToAnAddressThatDoesNotLeadToThisTabularr(): void
    {
        $id = self::assertSucceeded($this->triggers->create('Bazarr subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $this->token(), true));
        $url = 'http://192.168.1.11:7676/hooks/triggers/' . self::assertSucceeded($this->triggers->getById($id))->uid . '/bazarr-subtitles';
        $this->addressLeadsHere = false;

        $refused = $this->controller->writeSubtitleManagerWebhook($this->post('/x', ['connection' => 'bazarr', 'url' => $url], $id));

        self::assertSame(502, $refused->getStatusCode());
        self::assertStringContainsString('Tabularr sent its own check message to http://192.168.1.11:7676 and reached a server that did not answer as Tabularr, so it did not set the webhook of Bazarr or send it the token.', $refused->getBody());
        self::assertSame([], $this->bazarrWrites);

        $this->addressLeadsHere = true;
        $written = $this->controller->writeSubtitleManagerWebhook($this->post('/x', ['connection' => 'bazarr', 'url' => $url], $id));
        self::assertTrue($this->payload($written)['written']);
        self::assertCount(1, $this->bazarrWrites);
    }

    /**
     * Deleting a Bazarr trigger leaves Bazarr's one webhook as it is, because a person may rely on
     * it, so the delete's answer says that Bazarr still calls the deleted trigger and where to clear
     * it, or that Tabularr could not ask, and says nothing of a webhook that calls anything else.
     */
    public function testDeletingABazarrTriggerSaysBazarrStillCallsIt(): void
    {
        $token = $this->token();
        $id = self::assertSucceeded($this->triggers->create('Bazarr subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token, true));
        $this->bazarrUrl = 'http://192.168.1.10:7676/hooks/triggers/' . self::assertSucceeded($this->triggers->getById($id))->uid . '/bazarr-subtitles';

        $deleted = $this->payload($this->controller->delete($this->post('/x', [], $id)));

        self::assertSame([[
            'line'  => 'The webhook of Bazarr still calls the deleted trigger, because Bazarr keeps one webhook, which Tabularr leaves as it is. Clear it in Bazarr under ' . SettingsPath::of('Settings', 'Application', 'General', 'Incoming Webhooks') . ', or under ' . SettingsPath::of('Settings', 'General', 'External Integrations') . ' before Bazarr 1.6.1.',
            'error' => true,
        ]], $deleted['webhooks']);

        $other = self::assertSucceeded($this->triggers->create('Other subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token, true));
        self::assertSame([], $this->payload($this->controller->delete($this->post('/x', [], $other)))['webhooks'], 'a webhook that calls another trigger says nothing');

        $unanswered = self::assertSucceeded($this->triggers->create('Unanswered subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token, true));
        $this->bazarrAnswers = false;
        self::assertSame([[
            'line'  => 'Bazarr did not answer, so if its webhook calls this trigger, it still does. Clear it in Bazarr under ' . SettingsPath::of('Settings', 'Application', 'General', 'Incoming Webhooks') . ', or under ' . SettingsPath::of('Settings', 'General', 'External Integrations') . ' before Bazarr 1.6.1.',
            'error' => true,
        ]], $this->payload($this->controller->delete($this->post('/x', [], $unanswered)))['webhooks']);
    }

    /** Only the trigger's own URL, for a Bazarr trigger, is written. */
    public function testOnlyABazarrTriggersOwnUrlIsWritten(): void
    {
        $bazarr = self::assertSucceeded($this->triggers->create('Bazarr subtitles', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $this->token(), true));
        $sonarr = $this->trigger('Sonarr imports');
        $sonarrUid = self::assertSucceeded($this->triggers->getById($sonarr))->uid;

        $otherUrl = $this->controller->writeSubtitleManagerWebhook($this->post('/x', ['connection' => 'bazarr', 'url' => 'http://192.168.1.10:7676/hooks/triggers/' . $sonarrUid], $bazarr));
        $sonarrTrigger = $this->controller->writeSubtitleManagerWebhook($this->post('/x', ['connection' => 'bazarr', 'url' => 'http://192.168.1.10:7676/hooks/triggers/' . $sonarrUid], $sonarr));

        self::assertSame([400, 400], [$otherUrl->getStatusCode(), $sonarrTrigger->getStatusCode()]);
        self::assertSame([], $this->bazarrWrites);
    }

    /**
     * The wizard offers what Run Task offers: Move Files needs a plan a trigger cannot send, and
     * a database backup has nothing to do with a path. The system tasks follow the rest.
     */
    public function testTheWizardOffersOnlyTheTasksATriggerCanStartWithTheSystemTasksLast(): void
    {
        $html = $this->controller->index(new Request('GET', '/settings/triggers'))->getBody();

        $found = preg_match('/id="wizard-task"\s+data-combo="([^"]*)"/', $html, $match) === 1 ? $match[1] : '';
        self::assertNotSame('', $found);
        $config = json_decode(html_entity_decode($found, ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['options'] ?? null);
        $labels = array_column($config['options'], 'label');

        self::assertContains('Convert VTT Subtitles to SRT Tracks', $labels);
        self::assertContains('Library Scan', $labels);
        self::assertNotContains('Move Files', $labels);
        self::assertNotContains('Back Up Database', $labels);
        foreach (['Remux', 'Extract Audio', 'Extract Video', 'Re-read MediaInfo', 'Re-read Absolute Numbers'] as $kept) {
            self::assertContains($kept, $labels);
        }
        foreach (['Join Video Parts', 'Split Multi-Episode Files', 'Cover Burned-in Subtitles', 'Retime Embedded Subtitles', 'Retime Subtitle Files', 'Add Titles Back to Media Manager', 'Remove .plexmatch Files', 'Unlock Titles and Summaries in Media Servers', 'Export Table View as CSV', 'Re-read Release Facts', 'Rebuild Music Credits', 'Rebuild Title Metadata', 'Sync Title Tags', 'Save Watch History', 'Find Unrecorded Trash Files', 'Get Recent Changes from Metadata Providers'] as $hidden) {
            self::assertNotContains($hidden, $labels);
        }
        self::assertContains('Find Mixed Streaming Platforms', $labels);
        self::assertContains('Read Detailed MediaInfo', $labels, 'A trigger may read the Detailed MediaInfo of the files it is called for.');
        self::assertContains('Add SRT Tracks from ASS or VTT Subtitles', $labels);
        self::assertContains('Add SRT Tracks from Image-Based Subtitles', $labels);
        $answerYes = [];
        foreach ((new \App\Tasks\Execution\TaskRegistry())->all() as $definition) {
            if ($definition->triggerable() === \App\Tasks\Contracts\Triggerable::Yes) {
                $answerYes[] = $definition->getLabel();
            }
        }
        self::assertEqualsCanonicalizing($answerYes, $labels, 'The wizard offers each task a trigger may start once, and no other.');
        $divider = array_keys(array_filter($config['options'], static fn(mixed $option): bool => is_array($option) && ($option['separator'] ?? false) === true));
        self::assertCount(1, $divider);
        self::assertSame('Deep Scan & Update', $labels[$divider[0] + 1]);
        self::assertContains('Scan & Update', array_slice($labels, $divider[0] + 1));
    }

    /**
     * A trigger saved for Retime Subtitle Files before a trigger could no longer start it stays
     * in the list, shown off with the reason and a switch that cannot turn it on.
     */
    public function testAnOldTriggerOfATaskATriggerCannotStartIsListedOffWithTheReason(): void
    {
        $this->db->exec("INSERT INTO triggers (uid, name, source, task_key, is_enabled, created_at, updated_at) VALUES ('" . \App\Tasks\Triggers\TriggerUid::generate() . "', 'Retimes', 'sonarr', 'e4fe9391', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

        $html = $this->controller->listPartial(new Request('GET', '/ui/settings/triggers/list'))->getBody();

        self::assertSame(1, preg_match('/<tr [^>]*class="triggers-row is-disabled"[^>]*data-trigger-name="Retimes".*?<\/tr>/s', $html, $row), $html);
        $row = $row[0] ?? '';
        self::assertStringContainsString(htmlspecialchars('A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it. The trigger stays off, and you can change its task or delete it.', ENT_QUOTES), $row);
        self::assertStringNotContainsString(' checked', $row);
        self::assertMatchesRegularExpression('/<input type="checkbox" role="switch"[^>]* disabled/', $row);
        self::assertStringNotContainsString('Needs a token', $row, 'The row names why it is off and nothing else.');
    }

    /**
     * The tasks that work on a fixed target rather than the files a trigger names, by task key,
     * with the target their refusal names.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function fixedTargetTasks(): iterable
    {
        yield 'Rebuild Title Metadata' => ['ea85805a', 'Rebuild Title Metadata', 'every title'];
        yield 'Sync Title Tags' => ['15411cb5', 'Sync Title Tags', 'every tag mapping'];
        yield 'Save Watch History' => ['eaed39c0', 'Save Watch History', 'the media servers'];
        yield 'Find Unrecorded Trash Files' => ['ee46c31f', 'Find Unrecorded Trash Files', 'every trash folder'];
        yield 'Get Recent Changes from Metadata Providers' => ['dd26fdf5', 'Get Recent Changes from Metadata Providers', 'every title a metadata provider changed'];
    }

    /**
     * A trigger saved for a task that works on a fixed target, such as Save Watch History, which
     * saves every media server's history whatever files a trigger names, stays in the list off
     * with the reason, as the other refused tasks do.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fixedTargetTasks')]
    public function testAnOldTriggerOfATaskThatWorksOnAFixedTargetIsListedOffWithTheReason(string $taskKey, string $label, string $target): void
    {
        $this->db->exec("INSERT INTO triggers (uid, name, source, task_key, is_enabled, created_at, updated_at) VALUES ('" . \App\Tasks\Triggers\TriggerUid::generate() . "', 'Old trigger', 'sonarr', '" . $taskKey . "', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

        $html = $this->controller->listPartial(new Request('GET', '/ui/settings/triggers/list'))->getBody();

        self::assertSame(1, preg_match('/<tr [^>]*class="triggers-row is-disabled"[^>]*data-trigger-name="Old trigger".*?<\/tr>/s', $html, $row), $html);
        $row = $row[0] ?? '';
        self::assertStringContainsString(htmlspecialchars('A trigger cannot start ' . $label . ', because it works on ' . $target . ' and not on the files that just changed, so every call from another app would do all of its work again. The trigger stays off, and you can change its task or delete it.', ENT_QUOTES), $row);
        self::assertStringNotContainsString(' checked', $row);
        self::assertMatchesRegularExpression('/<input type="checkbox" role="switch"[^>]* disabled/', $row);
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM triggers WHERE name = 'Old trigger'"), 'Nothing deletes the trigger.');
    }

    /** @param list<string> $scopes */
    private function token(string $value = 'tbr_trigger', array $scopes = ['triggers:fire']): int
    {
        return self::assertSucceeded($this->tokens->create('Sonarr', $value, $scopes, [], null));
    }

    private function trigger(string $name): int
    {
        return self::assertSucceeded($this->triggers->create($name, 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], $this->token('tbr_' . md5($name)), true));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body, ?int $id = null): Request
    {
        return new Request('POST', $path, body: $body, routeParams: $id === null ? [] : ['id' => $id]);
    }

    /** @return array<string, mixed> */
    private function payload(Response $response): array
    {
        $json = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $data = $json['data'] ?? null;
        self::assertIsArray($data);

        return Cast::toStringKeyedArray($data);
    }

    private function payloadInt(Response $response, string $key): int
    {
        $json = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $data = $json['data'] ?? null;
        self::assertIsArray($data);
        $value = $data[$key] ?? null;
        self::assertIsInt($value);

        return $value;
    }

    public function testTheListRechecksPresetOptionsAndAnInvalidTriggerCanBeRepaired(): void
    {
        $task = TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class);
        $preset = self::assertSucceeded($this->presets->createPreset('Locking', $task, '', ['release_groups' => ['Netflix']]));
        $id = self::assertSucceeded($this->triggers->create('Imports', 'sonarr', $task, [$preset], $this->token(), true));
        $reason = 'Add Release Group Tags requires Release Groups to Tag.';
        self::assertStringNotContainsString($reason, $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody());
        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Locking', 'task_key' => $task, 'options' => []]));
        $html = $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody();
        self::assertStringContainsString('Cannot run. ' . $reason, $html);
        self::assertStringContainsString('data-trigger-id="' . $id . '"', $html);
        self::assertSame([$preset], self::assertSucceeded($this->triggers->getById($id))->presetIds);
        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'Locking', 'task_key' => $task, 'options' => ['release_groups' => ['Group']]]));
        self::assertSucceeded($this->triggers->update($id, 'Fixed imports', 'sonarr', $task, [$preset], null));
        self::assertStringNotContainsString($reason, $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody());
    }

    /**
     * A preset edited after its trigger was saved, so that a track position is its only rule,
     * shows on the trigger's row, because the list reads the presets as they are now.
     */
    public function testTheListSaysWhenAPresetRemovesATrackByItsPositionAlone(): void
    {
        $task = TaskKeys::of(\App\Tasks\User\Audio\RemoveAudioTracks::class);
        $preset = self::assertSucceeded($this->presets->createPreset('French', $task, '', ['languages_to_remove' => ['fr']]));
        self::assertSucceeded($this->triggers->create('Imports', 'sonarr', $task, [$preset], $this->token(), true));
        $reason = 'Cannot run. Remove Audio Tracks cannot be started by a trigger with Audio Positions to Remove as its only rule';
        self::assertStringNotContainsString($reason, $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody());

        self::assertSucceeded($this->presets->updatePreset($preset, ['preset_name' => 'French', 'task_key' => $task, 'options' => ['track_positions' => ['2']]]));

        self::assertStringContainsString($reason, $this->controller->listPartial(new Request('GET', '/settings/triggers/list'))->getBody());
    }

}
