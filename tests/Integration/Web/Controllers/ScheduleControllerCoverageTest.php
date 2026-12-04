<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Events\EventBuffer;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Web\Controllers\ScheduleController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Pins schedule pages, deletion, and storage refusals using disposable SQLite.
 */
final class ScheduleControllerCoverageTest extends SettingsControllerFixture
{
    /** Seeds one user schedule without starting any worker. */
    private function seedSchedule(): void
    {
        $this->db->exec("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES (1, 'Coverage schedule', '" . TaskKeys::of(ConvertToMkv::class) . "', '2099-01-01 00:00:00')");
    }

    public function testIndexSeedsSchedulesAndOffersTaskTypesAndPresets(): void
    {
        $this->db->exec('DELETE FROM task_presets');
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_key) VALUES (50, 'Coverage preset', '" . TaskKeys::of(ConvertToMkv::class) . "')");
        $response = $this->service(ScheduleController::class)->index(new Request('GET', '/settings/schedules'));
        $page = $this->rendered['pages/settings/schedules.php'];
        $layout = $this->rendered['layout.php'];
        $offered = [];
        foreach ($this->arrayValue($page['taskKinds']) as $kind) {
            $kind = $this->arrayValue($kind);
            foreach ($this->arrayValue($kind['services']) as $service) {
                $value = $this->arrayValue($service)['value'];
                self::assertIsString($value);
                $offered[$value] = $kind['key'];
            }
        }
        self::assertSame([200, 'rendered:layout.php', 'Schedule Settings', 'schedules', 'rendered:pages/settings/schedules.php',
            'rendered:partials/settings/schedules/schedule-list.php', 'convert', true, [['value' => '50', 'label' => 'Coverage preset (Convert to MKV)', 'taskKey' => TaskKeys::of(ConvertToMkv::class)]]], [
                $response->getStatusCode(), $response->getBody(), $layout['pageTitle'], $layout['activeNav'], $layout['contentHtml'],
                $page['listHtml'], $offered[TaskKeys::of(ConvertToMkv::class)] ?? null,
                in_array('system', $offered, true), $page['presetOptions'],
            ]);
    }

    public function testDeleteRemovesTheScheduleAndRecordsItsName(): void
    {
        $this->seedSchedule();
        $response = $this->service(ScheduleController::class)->delete($this->post('/settings/schedules/delete', ['id' => 1]));
        self::assertSame([200, 'rendered:partials/settings/schedules/schedule-list.php', 0, ['Removed the schedule "Coverage schedule".']], [
            $response->getStatusCode(), $response->getBody(), $this->db->querySingle('SELECT COUNT(*) FROM schedules'),
            $this->scheduleEvents(),
        ]);
    }

    /** @return array<string, array{string, array<string, mixed>, string, string}> */
    public static function dialogRefusals(): array
    {
        return [
            'edit missing row' => ['upsert', ['id' => 2], '', 'This schedule no longer exists.'],
            'invalid mode' => ['upsert', ['interval_mode' => 'hourly'], '', 'Invalid interval mode.'],
            'insert write' => ['upsert', ['schedule_name' => 'New schedule', 'task_key' => TaskKeys::of(ConvertToMkv::class)], "CREATE TRIGGER refuse_insert BEFORE INSERT ON schedules BEGIN SELECT RAISE(ABORT, 'insert refused'); END", 'Schedule could not be created.'],
        ];
    }

    /** @return array<string, array{string, array<string, mixed>, string, string}> */
    public static function rowRefusals(): array
    {
        return [
            'delete invalid id' => ['delete', [], '', 'Invalid schedule ID.'],
            'run invalid id' => ['runNow', [], '', 'Invalid schedule ID.'],
            'run missing row' => ['runNow', ['id' => 2], '', 'This schedule no longer exists.'],
            'delete write' => ['delete', ['id' => 1], "CREATE TRIGGER refuse_delete BEFORE DELETE ON schedules BEGIN SELECT RAISE(ABORT, 'delete refused'); END", 'Schedule could not be deleted.'],
            'toggle write' => ['toggle', ['id' => 1, 'enabled' => true], "CREATE TRIGGER refuse_update BEFORE UPDATE ON schedules BEGIN SELECT RAISE(ABORT, 'update refused'); END", 'Schedule could not be updated.'],
        ];
    }

    /** @param array<string, mixed> $body */
    private function refuse(string $action, array $body, string $sql): Response
    {
        $this->seedSchedule();
        if ($sql !== '') {
            $this->db->exec($sql);
        }
        $controller = $this->service(ScheduleController::class);
        $request = $this->post('/settings/schedules', $body);

        return match ($action) {
            'delete' => $controller->delete($request),
            'runNow' => $controller->runNow($request),
            'upsert' => $controller->upsert($request),
            'toggle' => $controller->toggle($request),
            default => self::fail('Unknown schedule refusal fixture.'),
        };
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('dialogRefusals')]
    public function testDialogRefusalsReturnJsonAndPreserveTheRow(string $action, array $body, string $sql, string $message): void
    {
        $response = $this->refuse($action, $body, $sql);
        self::assertArrayNotHasKey('partials/settings/schedules/schedule-list.php', $this->rendered);
        self::assertSame([400, ['ok' => false, 'error' => $message], 1, []], [
            $response->getStatusCode(), json_decode($response->getBody(), true),
            $this->db->querySingle('SELECT COUNT(*) FROM schedules'),
            $this->scheduleEvents(),
        ]);
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('rowRefusals')]
    public function testRowRefusalsReturnTheWholeListWithTheError(string $action, array $body, string $sql, string $message): void
    {
        $response = $this->refuse($action, $body, $sql);
        $list = $this->rendered['partials/settings/schedules/schedule-list.php'];
        self::assertIsArray($list['schedules']);
        self::assertSame([200, 'rendered:partials/settings/schedules/schedule-list.php', 1, $message, 1, []], [
            $response->getStatusCode(), $response->getBody(), count($list['schedules']), $list['error'],
            $this->db->querySingle('SELECT COUNT(*) FROM schedules'),
            $this->scheduleEvents(),
        ]);
    }

    public function testRunStateWriteFailureReturnsTheWholeListWithTheError(): void
    {
        $this->seedSchedule();
        $launcher = self::createStub(ScheduledTaskLauncher::class);
        $launcher->method('launch')->willReturn(Result::successWithInt(0));
        $this->replace(ScheduledTaskLauncher::class, $launcher);
        $this->db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON schedules BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        $response = $this->service(ScheduleController::class)->runNow($this->post('/settings/schedules/run', ['id' => 1]));
        $list = $this->rendered['partials/settings/schedules/schedule-list.php'];
        self::assertIsArray($list['schedules']);
        self::assertSame([200, 'Schedule run state could not be updated.', 1, '2099-01-01 00:00:00'], [
            $response->getStatusCode(), $list['error'], count($list['schedules']),
            $this->db->querySingle('SELECT next_due_at FROM schedules WHERE id = 1'),
        ]);
    }

    public function testFailedBackupWriteReturnsJsonAndPreservesTheCard(): void
    {
        $controller = $this->service(ScheduleController::class);
        $controller->backupScheduleCard(new Request('GET', '/settings/schedules/backup-card'));
        $this->db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON schedules BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        $response = $controller->saveBackupSchedule($this->post('/settings/schedules/backup-card-save', ['interval_value' => 2, 'interval_unit' => 'days']));
        self::assertSame([400, ['ok' => false, 'error' => 'Backup schedule could not be updated.'], ''], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $this->rendered['partials/backup-schedule-card.php']['error'],
        ]);
    }

    public function testIndexKeepsRenderingWhenScheduleAndPresetReadsFail(): void
    {
        $this->db->exec('DROP TABLE schedules');
        $this->db->exec('DROP TABLE task_presets');
        $response = $this->service(ScheduleController::class)->index(new Request('GET', '/settings/schedules'));
        $list = $this->rendered['partials/settings/schedules/schedule-list.php'];
        self::assertSame([200, 'rendered:layout.php', [], [], ReaderMessage::DATABASE_ERROR], [
            $response->getStatusCode(), $response->getBody(), $list['schedules'],
            $this->rendered['pages/settings/schedules.php']['presetOptions'],
            $list['error'],
        ]);
    }

    /** @return list<string> */
    private function scheduleEvents(): array
    {
        $messages = [];
        foreach ($this->service(EventBuffer::class)->drain() as $event) {
            if ($event->type === 'schedule.changed') {
                $messages[] = $event->message;
            }
        }
        return $messages;
    }
}
