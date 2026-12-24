<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\RowCast;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationSenderLock;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Webhook\WebhookSignature;
use App\Notifications\Webhook\WebhookTargetModule;
use Tests\Support\Outbound\OutboundRequestsOff;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Real sender processes against a real receiver on loopback.
 *
 * Two senders that skip the lock, as two do on a data root where `flock()` does not lock,
 * deliver each row once and each target's rows in order, because each claims a row before it
 * sends it. `bin/notification-worker.php` itself delivers a signed request, and a second one
 * exits while the first holds the lock.
 */
final class NotificationSenderProcessTest extends ControllerDatabaseTest
{
    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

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

    public function testTwoSendersWithoutTheLockDeliverEachRowOnceAndInOrder(): void
    {
        // One sender has at most four requests open, one for each target of its round, so the
        // fifth is the other sender's. The receiver answers none before it, so neither sender can
        // have sent everything while the other has not begun.
        $port = $this->startReceiver(400, SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONCURRENCY + 1);
        $targets = [];
        // Eight targets are two rounds' worth, so each sender finds heads the other has not
        // claimed. With four or fewer the first sender's round claims every head.
        for ($index = 1; $index <= 8; $index++) {
            $targets[] = $this->webhook('Target ' . $index, 'http://127.0.0.1:' . $port . '/target-' . $index);
        }
        $this->queue($targets, 3);

        $first = $this->start(dirname(__DIR__, 2) . '/Support/Notifications/run_sender.php', $this->work);
        $second = $this->start(dirname(__DIR__, 2) . '/Support/Notifications/run_sender.php', $this->work);
        $until = microtime(true) + 90;
        while (count(glob($this->work . '/started-*') ?: []) < 2 && microtime(true) < $until) {
            usleep(10_000);
        }
        touch($this->work . '/go');
        $pids = [$this->finish($first), $this->finish($second)];

        $received = $this->received();
        $rowIds = $this->rowIdsByMessageId();
        $ids = array_map(static fn(array $request): int => $rowIds[$request['headers']['webhook-id']] ?? 0, $received);
        self::assertCount(24, $received, 'The receiver did not see every delivery once.');
        self::assertNotContains(0, $ids, 'A webhook-id named no stored delivery.');
        self::assertSame($ids, array_values(array_unique($ids)), 'A delivery was sent twice.');
        foreach ($targets as $index => $targetId) {
            $path = '/target-' . ($index + 1);
            $forTarget = array_values(array_map(
                static fn(array $request): int => $rowIds[$request['headers']['webhook-id']] ?? 0,
                array_filter($received, static fn(array $request): bool => $request['path'] === $path),
            ));
            $sorted = $forTarget;
            sort($sorted);
            self::assertSame($sorted, $forTarget, 'Target ' . $targetId . ' received its deliveries out of order.');
        }
        self::assertSame(24, $this->countRows("state = 'delivered'"));
        $claimed = $this->db->querySingle('SELECT GROUP_CONCAT(DISTINCT claimed_pid) FROM runtime.notification_deliveries');
        self::assertIsString($claimed);
        $claimers = array_map('intval', explode(',', $claimed));
        sort($claimers);
        sort($pids);
        self::assertSame($pids, $claimers, 'Both senders should have claimed deliveries, which means they ran at once.');
    }

    public function testTheWorkerDeliversASignedRequest(): void
    {
        $port = $this->startReceiver(0);
        $target = $this->webhook('Home Automation', 'http://127.0.0.1:' . $port . '/hook');
        $this->queue([$target], 1);

        $this->finish($this->start(dirname(__DIR__, 3) . '/bin/notification-worker.php'));

        $received = $this->received();
        self::assertCount(1, $received);
        $request = $received[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('{"n":1}', $request['body']);
        self::assertSame(RowCast::string($this->db->querySingle('SELECT message_id FROM runtime.notification_deliveries')), $request['headers']['webhook-id']);
        self::assertMatchesRegularExpression('/^msg_[0-9a-f]{32}$/', $request['headers']['webhook-id']);
        self::assertSame(
            WebhookSignature::sign(self::SECRET, $request['headers']['webhook-id'], (int) $request['headers']['webhook-timestamp'], $request['body']),
            $request['headers']['webhook-signature'],
        );
        self::assertSame(1, $this->countRows("state = 'delivered' AND last_status = 204 AND attempts = 1"));
    }

    public function testASecondWorkerExitsWhileTheLockIsHeld(): void
    {
        $port = $this->startReceiver(0);
        $target = $this->webhook('Home Automation', 'http://127.0.0.1:' . $port . '/hook');
        $this->queue([$target], 1);
        $lock = new NotificationSenderLock(AppDataRoot::runtimeDir() . '/' . NotificationSenderLock::FILE_NAME);
        self::assertTrue($lock->tryAcquire());

        $this->finish($this->start(dirname(__DIR__, 3) . '/bin/notification-worker.php'));
        self::assertSame([], $this->received());
        self::assertSame(1, $this->countRows("state = '" . NotificationDeliveryState::Pending->value . "'"));

        $lock->release();
        $this->finish($this->start(dirname(__DIR__, 3) . '/bin/notification-worker.php'));
        self::assertCount(1, $this->received());
    }

    /**
     * Each stored delivery's row id by the message id a receiver reads as `webhook-id`.
     *
     * @return array<string, int>
     */
    private function rowIdsByMessageId(): array
    {
        $rows = $this->db->query('SELECT id, message_id FROM runtime.notification_deliveries');
        self::assertNotFalse($rows);
        $byMessage = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $byMessage[RowCast::string($row['message_id'] ?? null)] = RowCast::int($row['id'] ?? null);
        }

        return $byMessage;
    }

    private function webhook(string $name, string $url): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, WebhookTargetModule::KIND, true, [], ['url' => $url, 'signingSecret' => self::SECRET]);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    /** @param list<int> $targets */
    private function queue(array $targets, int $each): void
    {
        $drafts = [];
        $sequence = 0;
        for ($index = 0; $index < $each; $index++) {
            foreach ($targets as $targetId) {
                $sequence++;
                $drafts[] = new NotificationDeliveryDraft('event-' . $sequence, NotificationEventType::TaskFinished, $targetId, 'Target', '{"n":' . $sequence . '}', null);
            }
        }
        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts($drafts);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(count($drafts), $written->getValue()->written);
    }

    /** @return resource */
    private function start(string $script, string ...$arguments)
    {
        self::assertFileExists($script);
        // A ParaTest worker can carry a variable named with digits alone, which getenv() would
        // hand to CreateProcess as a block it refuses.
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $name = basename($script, '.php') . '-' . uniqid();
        $process = proc_open(
            [PHP_BINARY, $script, ...array_values($arguments)],
            [0 => ['file', $this->nullDevice(), 'r'], 1 => ['file', $this->work . '/' . $name . '.out', 'w'], 2 => ['file', $this->work . '/' . $name . '.err', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * Waits for a sender to exit and returns its pid.
     *
     * @param resource $process
     */
    private function finish($process): int
    {
        $pid = (int) proc_get_status($process)['pid'];
        $until = microtime(true) + 90;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $until) {
                proc_terminate($process);
                self::fail('A sender was still running after 90 seconds.');
            }
            usleep(50_000);
        }
        proc_close($process);
        self::assertSame(0, $status['exitcode'], 'A sender failed: ' . implode("\n", array_map('file_get_contents', glob($this->work . '/*.err') ?: [])));

        return $pid;
    }

    private function startReceiver(int $delayMs, int $together = 0): int
    {
        $script = dirname(__DIR__, 2) . '/Support/Http/webhook_receiver_server.php';
        $process = proc_open(
            [PHP_BINARY, $script, $this->work . '/port', $this->work . '/requests.ndjson', (string) $delayMs, '204', '120', (string) $together],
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

    /** @return list<array{method: string, path: string, headers: array<string, string>, body: string, open: int}> */
    private function received(): array
    {
        $lines = array_filter(explode("\n", (string) @file_get_contents($this->work . '/requests.ndjson')));

        $received = [];
        foreach ($lines as $line) {
            /** @var array{method: string, path: string, headers: array<string, string>, body: string, open: int} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $received[] = $request;
        }

        return $received;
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
