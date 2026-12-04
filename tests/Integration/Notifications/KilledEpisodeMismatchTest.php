<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\Json;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\System\EpisodeMismatchNotifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A process that is killed between keeping the event of the wrong episodes and recording them as
 * named loses nothing, and the next one sends nothing twice.
 */
final class KilledEpisodeMismatchTest extends ControllerDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    private int $targetId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(Result::successWithBool(false));
        $this->replaceService(NotificationSenderLauncher::class, $launcher);
        $targets = $this->service(NotificationTargetRepository::class);
        $created = $targets->create('Home Automation', 'webhook', true, [], ['url' => 'https://hooks.invalid/abc']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $this->targetId = $created->getValue();
        self::assertTrue($targets->replaceSubscriptions($this->targetId, [NotificationEventType::EpisodeMismatch->value => []])->isSuccess());
        $this->insert('connections', ['id' => 2, 'config_key' => 'plex-2', 'name' => 'Plex', 'type' => 'plex']);
        $this->insert('media_volumes', ['id' => 11, 'media_title_id' => 1, 'number' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->wrong(1);
        $this->wrong(2);
    }

    #[DataProvider('steps')]
    public function testTheEventSurvivesTheKillAndIsSentOnce(string $step, int $keptBeforeTheKill): void
    {
        $this->killAt($step);

        self::assertCount($keptBeforeTheKill, $this->deliveries());
        self::assertSame([[null, 1], [null, 1]], $this->state(), 'No file counts as named, and each holds its event.');

        // A file found wrong after the kill is in an event of its own.
        $this->wrong(3);
        $this->service(EpisodeMismatchNotifier::class)->notify();

        $sent = $this->deliveries();
        self::assertSame(
            ['Plex shows the wrong episode for 2 files: Example & Friends S01E01, Example & Friends S01E02.', 'Plex shows the wrong episode for 1 file: Example & Friends S01E03.'],
            array_map(static fn(NotificationDelivery $delivery): mixed => Json::decodeObjectOrEmpty($delivery->body)['message'] ?? null, $sent),
        );
        self::assertNotSame($sent[0]->eventId, $sent[1]->eventId);
        self::assertSame([[1, null], [1, null], [1, null]], $this->state());

        $this->service(EpisodeMismatchNotifier::class)->notify();
        self::assertCount(2, $this->deliveries(), 'Each file is named once.');
    }

    /** @return iterable<string, array{string, int}> */
    public static function steps(): iterable
    {
        yield 'before the event is kept' => ['before-keep', 0];
        yield 'after it is kept and before its files are named' => ['after-keep', 1];
    }

    private function killAt(string $step): void
    {
        $marker = $this->root . '/reached.txt';
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/Notifications/run_episode_mismatch_until.php', $step, $marker],
            [0 => ['file', $null, 'r'], 1 => ['file', $this->root . '/child.out', 'w'], 2 => ['file', $this->root . '/child.err', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $until = microtime(true) + 60;
        while (!is_file($marker) && proc_get_status($process)['running'] && microtime(true) < $until) {
            usleep(20_000);
        }
        $reached = is_file($marker);
        // SIGKILL on Linux and TerminateProcess on Windows, so no shutdown function runs.
        proc_terminate($process, 9);
        proc_close($process);
        self::assertTrue($reached, 'The child never got there: ' . file_get_contents($this->root . '/child.err') . file_get_contents($this->root . '/child.out'));
    }

    private function wrong(int $number): void
    {
        $entry = 100 + $number;
        $this->insert('media_entries', ['id' => $entry, 'media_volume_id' => 11, 'media_title_id' => 1, 'number' => $number, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('mediaserver_entries', [
            'media_entry_id' => $entry, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '7', 'remote_id' => (string) $entry,
            'shown_episode'  => 'another', 'shown_episode_since' => '2020-01-01 00:00:00', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @return list<NotificationDelivery> The oldest first. */
    private function deliveries(): array
    {
        $read = $this->service(NotificationDeliveryRepository::class)->listForTarget($this->targetId, 50);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return array_reverse($read->getValue());
    }

    /** @return list<array{0: int|null, 1: int|null}> Whether each file was named, and whether it holds an event. */
    private function state(): array
    {
        $state = [];
        $rows = $this->db->query('SELECT shown_episode_notified_at IS NOT NULL AS named, shown_episode_event_id IS NOT NULL AS held FROM mediaserver_entries ORDER BY media_entry_id');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $state[] = [($row['named'] ?? 0) === 1 ? 1 : null, ($row['held'] ?? 0) === 1 ? 1 : null];
        }

        return $state;
    }
}
