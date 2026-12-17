<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Library\Files\DeleteReason;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Config\TrashLedgerSort;
use PHPUnit\Framework\TestCase;

/** Verifies navigation labels and the trash ledger's filter and sort vocabulary. */
final class NavigationAndTrashConfigTest extends TestCase
{
    public function testAppDestinationsExposeTheirNavigationLabels(): void
    {
        self::assertSame('Task Dashboard', AppDestination::Tasks->label());
        self::assertSame('Tasks', AppDestination::Tasks->shortLabel());
        self::assertSame('Staged Files', AppDestination::Staged->label());
    }

    public function testSettingsDestinationsExposeTheirNavigationLabels(): void
    {
        $labels = [
            '' => 'Settings', 'media-table' => 'Media Table', 'libraries' => 'Libraries',
            'scanning' => 'Scanning', 'connections' => 'Connections', 'metadata' => 'Metadata', 'tags' => 'Title Tags',
            'file-naming' => 'File Naming', 'trash' => 'Trash',
            'tasks' => 'Tasks', 'subtitles' => 'Subtitles', 'task-presets' => 'Task Presets', 'script-tasks' => 'Script Tasks', 'schedules' => 'Schedules', 'triggers' => 'Triggers',
            'general' => 'General', 'keyboard' => 'Keyboard', 'desktop' => 'Desktop', 'security' => 'Security', 'notifications' => 'Notifications',
            'tools' => 'Media Tools', 'database' => 'Database', 'backups' => 'Backups', 'system-schedules' => 'System Schedules',
            'status' => 'Status', 'events' => 'Events', 'logs' => 'Logs', 'developer' => 'Developer', 'about' => 'About',
        ];
        $actual = [];
        foreach (SettingsDestination::cases() as $destination) {
            $actual[$destination->value] = $destination->label();
        }
        self::assertSame($labels, $actual);
    }

    public function testTrashSourcesPreserveEveryDeletionReasonAndOption(): void
    {
        self::assertSame([], TrashLedgerSource::All->deleteReasons());
        self::assertSame([DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED, DeleteReason::UPLOAD_REPLACED], TrashLedgerSource::User->deleteReasons());
        self::assertSame([DeleteReason::PROCESSED, DeleteReason::ROLLED_BACK], TrashLedgerSource::Task->deleteReasons());
        self::assertSame([
            ['value' => '', 'label' => 'All Sources'],
            ['value' => 'user', 'label' => 'Deleted by User'],
            ['value' => 'task', 'label' => 'Replaced by a Task'],
            ['value' => 'backup-copies', 'label' => 'Backup Copies'],
        ], TrashLedgerSource::options());
        self::assertSame([], TrashLedgerSource::BackupCopies->deleteReasons());
        self::assertSame([null, 'file', 'file', 'copy'], array_map(static fn(TrashLedgerSource $source): ?string => $source->rowKind(), TrashLedgerSource::cases()));
    }

    public function testTrashStatesSelectPresentAndRemovedCopies(): void
    {
        self::assertNull(TrashLedgerState::All->condition());
        self::assertSame('removed_at IS NULL', TrashLedgerState::InTrash->condition());
        self::assertSame('removed_at IS NOT NULL', TrashLedgerState::Removed->condition());
        self::assertSame([
            ['value' => '', 'label' => 'All States'],
            ['value' => 'in-trash', 'label' => 'In Trash'],
            ['value' => 'removed', 'label' => 'Removed'],
        ], TrashLedgerState::options());
    }

    public function testTrashSortsUseTheirFixedSqlExpressions(): void
    {
        self::assertSame('filename COLLATE NOCASE', TrashLedgerSort::File->expression());
        self::assertSame('file_size', TrashLedgerSort::Size->expression());
        self::assertSame('COALESCE(deleted_at, removed_at)', TrashLedgerSort::Trashed->expression());
        self::assertSame('trash_reason_label(kind, role, deleted_at, deleted_reason, change_task_key) COLLATE NOCASE', TrashLedgerSort::Why->expression());
        self::assertSame('COALESCE(file_extension, trash_extension(filename)) COLLATE NOCASE', TrashLedgerSort::Extension->expression());
    }
}
