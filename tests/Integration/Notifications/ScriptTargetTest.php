<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Health\HealthIssue;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationEnvelope;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationSender;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Script\ScriptChangedHealthCheck;
use App\Notifications\Script\ScriptEnvironment;
use App\Notifications\Script\ScriptProcess;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Script\ScriptTargetSender;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use App\Realtime\Mercure\MercurePublisher;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Notifications\HostScript;
use Tests\Support\Notifications\ScriptedPostClient;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The Script target through the real sender, running real scripts from a temporary data
 * folder on this host: the envelope on standard input and its variables, a nonzero exit, the
 * time limit, a webhook round beside a script, a file that changed since it was switched on,
 * and every refusal of the folder's rules.
 */
final class ScriptTargetTest extends ControllerDatabaseTest
{
    use BuildsDestinationPolicy;

    private int $now = 0;

    private SpyLogger $logger;

    private ScriptedPostClient $http;

    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time() + 60;
        $this->logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);
        $this->http = new ScriptedPostClient($this->logger, new TlsVerificationPolicy($config), self::destinationPolicy());
        $this->folder = AppDataRoot::scriptsDir();
        mkdir($this->folder, 0777, true);
    }

    public function testAScriptReadsTheEnvelopeOnStandardInputAndItsIdsInTheEnvironment(): void
    {
        $name = HostScript::recorder($this->folder);
        $target = $this->script('Recorder', $name);
        $body = $this->envelope(NotificationEvent::test($target, 'Recorder'));
        $delivery = $this->queue($target, $body);

        $this->send();

        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Delivered, $row->state, (string) $row->lastError);
        self::assertSame(0, $row->lastStatus);
        self::assertEquals(json_decode($body, true), json_decode((string) file_get_contents($this->folder . '/received.json'), true));
        $variables = $this->variables();
        $envelope = json_decode($body, true);
        self::assertIsArray($envelope);
        self::assertSame($envelope['id'], $variables[ScriptEnvironment::EVENT_ID] ?? null);
        self::assertSame('test', $variables[ScriptEnvironment::EVENT_TYPE] ?? null);
        self::assertSame($envelope['message'], $variables[ScriptEnvironment::EVENT_MESSAGE] ?? null);
        self::assertSame((string) $target, $variables[ScriptEnvironment::TARGET_ID] ?? null);
    }

    public function testANonzeroExitIsAFailedAttemptWithTheOutputsTail(): void
    {
        $name = HostScript::write($this->folder, 'fails', "echo starting\necho error: the disk is full 1>&2\nexit /b 3", "echo starting\necho 'error: the disk is full' >&2\nexit 3");
        $delivery = $this->queue($this->script('Failing', $name), '{"id":"x","type":"test","message":"m"}');

        $this->send();

        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Pending, $row->state);
        self::assertSame(1, $row->attempts);
        self::assertSame(3, $row->lastStatus);
        self::assertStringContainsString($name . ' failed with exit code 3', (string) $row->lastError);
        self::assertStringContainsString('the disk is full', (string) $row->lastError);
    }

    /** A script that prints a picture and then fails puts no part of it in the delivery's message. */
    public function testAFailedScriptsDataIsNotQuoted(): void
    {
        file_put_contents($this->folder . '/cover.bin', str_repeat("\x89PNG\x00\x01error in RAW-PICTURE\n", 50));
        $name = HostScript::write($this->folder, 'prints', "type \"%~dp0cover.bin\"\necho error: the disk is full 1>&2\nexit /b 3", "cat \"\$(dirname \"\$0\")/cover.bin\"\necho 'error: the disk is full' >&2\nexit 3");
        $delivery = $this->queue($this->script('Printing', $name), '{"id":"x","type":"test","message":"m"}');

        $this->send();

        $said = (string) $this->row($delivery)->lastError;
        self::assertStringContainsString('the disk is full', $said);
        self::assertStringNotContainsString('RAW-PICTURE', $said);
    }

    public function testARunPastItsTimeLimitIsEndedAndCountsAsFailed(): void
    {
        $name = HostScript::write($this->folder, 'hangs', "ping -n 30 127.0.0.1 >NUL\nexit /b 0", "sleep 30\nexit 0");
        $delivery = $this->queue($this->script('Hanging', $name, [ScriptTargetSender::SETTING_TIME_LIMIT => 1]), '{"id":"x","type":"test","message":"m"}');

        $started = microtime(true);
        $this->send();
        $elapsed = microtime(true) - $started;

        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Pending, $row->state);
        self::assertNull($row->lastStatus);
        self::assertStringContainsString($name . ' ran past its time limit of 1 s and was ended.', (string) $row->lastError);
        self::assertLessThan(15.0, $elapsed, 'The sender waited for the script past its limit.');
    }

    public function testAWebhookRoundRunsBesideAScript(): void
    {
        $script = $this->queue($this->script('Recorder', HostScript::recorder($this->folder)), '{"id":"x","type":"test","message":"m"}');
        $webhook = $this->queue($this->webhook('Hook'), '{"n":1}');

        $this->send();

        self::assertSame(NotificationDeliveryState::Delivered, $this->row($script)->state);
        self::assertSame(NotificationDeliveryState::Delivered, $this->row($webhook)->state);
        self::assertSame([[$webhook]], $this->http->deliveryIdsByRound());
    }

    public function testAScriptThatChangedSwitchesItsTargetOffAndDoesNotRun(): void
    {
        $name = HostScript::recorder($this->folder);
        $target = $this->script('Recorder', $name);
        file_put_contents($this->folder . '/' . $name, "\n", FILE_APPEND);
        $delivery = $this->queue($target, '{"id":"x","type":"test","message":"m"}');

        $this->send();

        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Failed, $row->state);
        self::assertSame(0, $row->attempts, 'A changed script counted as an attempt.');
        self::assertSame('Recorder was switched off because its script, ' . $name . ', changed. Switch it on again to run the new version.', $row->lastError);
        self::assertFileDoesNotExist($this->folder . '/received.json');
        $stored = $this->target($target);
        self::assertFalse($stored->isEnabled);
        self::assertTrue($stored->isOffForChangedScript());

        $issues = $this->service(ScriptChangedHealthCheck::class)->issues();
        self::assertSame([ScriptChangedHealthCheck::KEY], array_map(static fn(HealthIssue $issue): string => $issue->key, $issues));
        self::assertSame('Recorder was switched off because its script, ' . $name . ', changed.', $issues[0]->title);

        self::assertTrue($this->service(NotificationTargetRepository::class)->setScriptEnabled($target, true, (string) hash_file('sha256', $this->folder . '/' . $name))->isSuccess());
        self::assertSame([], $this->service(ScriptChangedHealthCheck::class)->issues());
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedProvider(): iterable
    {
        yield 'no script' => ['', 'names no script'];
        yield 'a parent folder' => ['../outside.cmd', 'is not the name of a file in'];
        yield 'a subfolder path' => ['sub/inner.cmd', 'is not the name of a file in'];
        yield 'a folder' => ['sub', 'is a folder'];
        yield 'a file that is not there' => ['missing.cmd', 'No file named missing.cmd'];
        yield 'a file the host cannot run' => ['notes.txt', HostPlatform::current()->isWindows() ? 'cannot run on Windows' : 'needs the executable bit'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedProvider')]
    public function testARefusedFileFailsItsDeliveryUnsent(string $scriptName, string $reason): void
    {
        mkdir($this->folder . '/sub');
        file_put_contents($this->folder . '/sub/inner.cmd', "@echo off\r\n");
        file_put_contents($this->folder . '/notes.txt', 'notes');
        file_put_contents(dirname($this->folder) . '/outside.cmd', "@echo off\r\n");
        $created = $this->service(NotificationTargetRepository::class)->create('Refused', ScriptTargetModule::KIND, true, [], [], [], $scriptName === '' ? null : $scriptName, str_repeat('0', 64));
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $target = $created->getValue();

        self::assertStringContainsString($reason, (string) $this->scriptSender()->refusal($this->target($target)));
        $delivery = $this->queue($target, '{"id":"x","type":"test","message":"m"}');
        $this->send();

        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Failed, $row->state);
        self::assertSame(0, $row->attempts);
        self::assertStringContainsString($reason, (string) $row->lastError);
        self::assertTrue($this->target($target)->isEnabled, 'A refused file switched its target off.');
    }

    private function send(): void
    {
        $sent = $this->sender()->run(60, 0);
        self::assertTrue($sent->isSuccess(), $sent->getMessage());
    }

    private function sender(): NotificationSender
    {
        $types = new NotificationTargetTypes(
            [WebhookTargetModule::class, ScriptTargetModule::class],
            [WebhookTargetSender::class => new WebhookTargetSender(), ScriptTargetSender::class => $this->scriptSender()],
        );
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishNotificationDelivered')->willReturn(Result::noOp('Recorded.', LogLevel::Debug));

        return new NotificationSender(
            $this->service(NotificationDeliveryRepository::class),
            $this->service(NotificationTargetRepository::class),
            $types,
            $this->http,
            new SystemMonotonicClock(),
            new ResultHandler($this->logger),
            $this->logger,
            $publisher,
            fn(): int => $this->now,
        );
    }

    private function scriptSender(): ScriptTargetSender
    {
        return new ScriptTargetSender(
            new HandFilledFolder($this->folder),
            new ScriptProcess(new SystemMonotonicClock(), $this->service(TempPathProvider::class), $this->logger),
            $this->service(NotificationTargetRepository::class),
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    /**
     * A Script target that is on, approved for the file as it is now.
     *
     * @param array<string, mixed> $settings
     */
    private function script(string $name, string $scriptName, array $settings = []): int
    {
        $sha256 = (string) hash_file('sha256', $this->folder . '/' . $scriptName);
        $created = $this->service(NotificationTargetRepository::class)->create($name, ScriptTargetModule::KIND, true, $settings, [], [], $scriptName, $sha256);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    private function webhook(string $name): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, WebhookTargetModule::KIND, true, [], ['url' => 'https://hooks.example.test/' . rawurlencode($name)]);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    /** The envelope a real flush stores for `$event`. */
    private function envelope(NotificationEvent $event): string
    {
        return (string) json_encode(NotificationEnvelope::toArray($event, ['target' => ['id' => $event->targetId, 'name' => 'Recorder']]));
    }

    private function queue(int $targetId, string $body): int
    {
        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts([
            new NotificationDeliveryDraft('event-' . bin2hex(random_bytes(4)), NotificationEventType::Test, $targetId, 'Target ' . $targetId, $body, null),
        ]);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $ids = array_map(static fn(NotificationDelivery $delivery): int => $delivery->id, $this->service(NotificationDeliveryRepository::class)->listForTarget($targetId, 1000)->getValue());
        self::assertNotSame([], $ids);

        return max([0, ...$ids]);
    }

    private function row(int $id): NotificationDelivery
    {
        $row = $this->db->querySingle('SELECT * FROM runtime.notification_deliveries WHERE id = ' . $id, true);
        self::assertIsArray($row, 'Delivery ' . $id . ' is gone.');
        /** @var array<string, mixed> $row an ASSOC row is keyed by column name */

        return NotificationDelivery::fromRow($row);
    }

    private function target(int $id): NotificationTarget
    {
        $found = $this->service(NotificationTargetRepository::class)->find($id)->getValue();
        self::assertInstanceOf(NotificationTarget::class, $found);

        return $found;
    }

    /** @return array<string, string> the TABULARR_ variables the recorder wrote */
    private function variables(): array
    {
        $variables = [];
        foreach (preg_split('/\R/', trim((string) file_get_contents($this->folder . '/env.txt'))) ?: [] as $line) {
            $equals = strpos($line, '=');
            if ($equals !== false) {
                $variables[substr($line, 0, $equals)] = substr($line, $equals + 1);
            }
        }

        return $variables;
    }
}
