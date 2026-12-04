<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\AppDataRoot;
use App\Core\AppAddress;
use App\Core\Process\ProcessEnvironment;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Ntfy\NtfyTargetModule;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Outbound\OutboundRequestsOff;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * `bin/notification-worker.php` delivers to Discord, ntfy and Apprise targets that point at a
 * local stand-in, which checks each request against the service's documented shape, limits and
 * credentials. An Apprise target with a tag reaches a configuration whose services all carry
 * one.
 *
 * A Discord webhook that answers its first request 429 with `Retry-After: 1.5` gets the same
 * delivery again two seconds later, inside the same worker run. The Tabularr Address in config.json
 * reaches each request as its link.
 */
final class ChatTargetProcessTest extends ControllerDatabaseTest
{
    /** @var resource|null */
    private $receiver = null;

    private string $work = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = $this->root . '/receiver';
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->receiver)) {
            proc_terminate($this->receiver);
            proc_close($this->receiver);
            $this->receiver = null;
        }
        parent::tearDown();
    }

    public function testTheWorkerDeliversEachChatTypeInTheShapeItsServiceTakes(): void
    {
        $this->setAppAddress('http://tabularr.lab.test:7676/');
        $base = 'http://127.0.0.1:' . $this->startReceiver();
        $targets = [
            'discord'         => $this->target('Discord', DiscordTargetModule::KIND, ['url' => $base . '/api/webhooks/1234/lab-token']),
            'discord-limited' => $this->target('Discord Limited', DiscordTargetModule::KIND, ['url' => $base . '/api/webhooks/1234/ratelimited']),
            'ntfy'            => $this->target('ntfy', NtfyTargetModule::KIND, ['url' => $base . '/ntfy/private', 'token' => 'tk_lab']),
            'apprise'         => $this->target('Apprise', AppriseTargetModule::KIND, ['url' => str_replace('http://', 'http://admin:pw@', $base) . '/notify/locked']),
            'apprise-tagged'  => $this->target('Apprise Tagged', AppriseTargetModule::KIND, ['url' => $base . '/notify/tagged'], [AppriseTargetSender::SETTING_TAG => 'devops']),
        ];
        $drafts = [];
        foreach ($targets as $name => $targetId) {
            $envelope = ChatDeliveryFactory::taskFailed("'Convert *VTT* Subtitles' failed for @everyone.");
            $drafts[] = new NotificationDeliveryDraft('event-' . $name, NotificationEventType::TaskFailed, $targetId, $name, (string) json_encode($envelope), null);
        }
        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts($drafts);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        $this->runWorker();

        $received = $this->received();
        self::assertSame([], array_merge(...array_map(static fn(array $request): array => $request['problems'], $received)), 'A request broke its service rules.');
        self::assertSame(['apprise' => 2, 'discord' => 3, 'ntfy' => 1], $this->countBy($received));
        self::assertSame(5, $this->countRows("state = 'delivered'"));
        self::assertSame(1, $this->countRows("state = 'delivered' AND attempts = 2 AND last_status = 204"), 'The rate-limited delivery should land on its second attempt.');

        $limited = array_values(array_filter($received, static fn(array $request): bool => str_ends_with($request['path'], '/ratelimited')));
        self::assertSame([429, 204], array_column($limited, 'status'));
        self::assertGreaterThanOrEqual(1.5, $limited[1]['at'] - $limited[0]['at'], 'The retry came before Retry-After allowed it.');

        /** @var array<string, array<string, mixed>> $byService */
        $byService = [];
        foreach ($received as $request) {
            $decoded = json_decode($request['body'], true);
            self::assertIsArray($decoded);
            $byService[$request['service']] = $decoded;
        }
        $embeds = $byService['discord']['embeds'] ?? null;
        self::assertIsArray($embeds);
        self::assertIsArray($embeds[0] ?? null);
        self::assertSame(
            ['title' => 'Task Failed: Convert \\*VTT\\* Subtitles\\_v2', 'url' => 'http://tabularr.lab.test:7676/tasks?job=43880'],
            array_intersect_key($embeds[0], array_flip(['title', 'url'])),
        );
        self::assertSame('http://tabularr.lab.test:7676/tasks?job=43880', $byService['ntfy']['click']);
        self::assertSame(
            ['topic' => 'private', 'title' => 'Task Failed: Convert *VTT* Subtitles_v2', 'priority' => 4],
            array_intersect_key($byService['ntfy'], array_flip(['topic', 'title', 'priority'])),
        );
        self::assertSame('failure', $byService['apprise']['type']);
        self::assertIsString($byService['apprise']['body']);
        self::assertStringEndsWith("\n\nhttp://tabularr.lab.test:7676/tasks?job=43880", $byService['apprise']['body']);
    }

    /**
     * @param array<string, mixed> $secrets
     * @param array<string, mixed> $settings
     */
    private function target(string $name, string $kind, array $secrets, array $settings = []): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, $kind, true, $settings, $secrets);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    private function setAppAddress(string $address): void
    {
        $path = $this->root . '/config.json';
        $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config'][AppAddress::KEY] = $address;
        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function runWorker(): void
    {
        // A ParaTest worker can carry a variable named with digits alone, which getenv() would
        // hand to CreateProcess as a block it refuses.
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/notification-worker.php'],
            [0 => ['file', $this->nullDevice(), 'r'], 1 => ['file', $this->work . '/worker.out', 'w'], 2 => ['file', $this->work . '/worker.err', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $until = microtime(true) + 90;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $until) {
                proc_terminate($process);
                self::fail('The worker was still running after 90 seconds.');
            }
            usleep(50_000);
        }
        proc_close($process);
        self::assertSame(0, $status['exitcode'], 'The worker failed: ' . file_get_contents($this->work . '/worker.err'));
    }

    private function startReceiver(): int
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/Http/chat_service_receiver.php', $this->work . '/port', $this->work . '/requests.ndjson', '120'],
            [0 => ['file', $this->nullDevice(), 'r'], 1 => ['file', $this->work . '/receiver.out', 'w'], 2 => ['file', $this->work . '/receiver.err', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->receiver = $process;
        $until = microtime(true) + 15;
        while (microtime(true) < $until) {
            $port = (int) @file_get_contents($this->work . '/port');
            if ($port > 0) {
                // The worker the test starts inherits the outbound request switch, so the receiver is its one stand-in.
                OutboundRequestsOff::allowStandIn($port);

                return $port;
            }
            usleep(20_000);
        }
        self::fail('The receiver never reported its port.');
    }

    /** @return list<array{service: string, path: string, status: int, problems: list<string>, headers: array<string, string>, body: string, at: float}> */
    private function received(): array
    {
        $received = [];
        foreach (array_filter(explode("\n", (string) @file_get_contents($this->work . '/requests.ndjson'))) as $line) {
            /** @var array{service: string, path: string, status: int, problems: list<string>, headers: array<string, string>, body: string, at: float} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $received[] = $request;
        }

        return $received;
    }

    /**
     * @param list<array{service: string}> $rows
     * @return array<string, int>
     */
    private function countBy(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $key = $row['service'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    private function countRows(string $where): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.notification_deliveries WHERE ' . $where);
    }

    private function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }
}
