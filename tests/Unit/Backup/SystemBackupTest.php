<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\SystemBackup;
use PHPUnit\Framework\TestCase;

final class SystemBackupTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testFromRowWithAllFields(): void
    {
        $row = [
            'id'                => 7,
            'backup_name'       => 'backup_2025_0101',
            'backup_path'       => '/archive/backups/backup_2025_0101.db',
            'backup_size_bytes' => 1024000,
            'status'            => 'created',
            'metadata_json'     => '{"config_json_path":"/app/config.ini"}',
            'created_at'        => '2025-01-01 12:00:00',
        ];

        $backup = self::assertSucceeded(SystemBackup::fromRow($row));

        $this->assertSame(7, $backup->id);
        $this->assertSame('backup_2025_0101', $backup->backupName);
        $this->assertSame('/archive/backups/backup_2025_0101.db', $backup->backupPath);
        $this->assertSame(1024000, $backup->backupSizeBytes);
        $this->assertSame('created', $backup->status);
        $this->assertSame(['config_json_path' => '/app/config.ini'], $backup->metadata);
        $this->assertSame('2025-01-01 12:00:00', $backup->createdAt);
    }

    public function testFromRowWithNullMetadata(): void
    {
        $row = [
            'id'                => 1,
            'backup_name'       => 'minimal',
            'backup_path'       => '/tmp/b.db',
            'backup_size_bytes' => 0,
            'status'            => 'creating',
            'metadata_json'     => null,
            'created_at'        => '',
        ];

        $backup = self::assertSucceeded(SystemBackup::fromRow($row));

        $this->assertSame([], $backup->metadata);
        $this->assertSame('', $backup->createdAt);
    }

    public function testJsonNeverCarriesTheConfigSnapshot(): void
    {
        $backup = self::assertSucceeded(SystemBackup::fromRow([
            'id'                   => 7,
            'backup_name'          => 'backup_2025_0101',
            'backup_path'          => '/archive/backups/backup_2025_0101.db',
            'backup_size_bytes'    => 1024000,
            'status'               => 'created',
            'metadata_json'        => '{}',
            'config_source_path'   => '/app/config.ini',
            'config_json'           => "[app]\nsecret = do-not-ship\n",
            'config_settings_json' => '{"some.setting":"value"}',
            'created_at'           => '2025-01-01 12:00:00',
        ]));

        $json = json_encode($backup, JSON_THROW_ON_ERROR);

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame(
            ['id', 'backupName', 'backupPath', 'backupSizeBytes', 'status', 'metadata', 'createdAt'],
            array_keys($decoded),
            'The backup-list wire shape is metadata only — the config snapshot must never serialize.',
        );
        $this->assertStringNotContainsString('do-not-ship', $json);
    }

    public function testFromRowWithNumericStringId(): void
    {
        $row = [
            'id'                => '42',
            'backup_name'       => 'test',
            'backup_path'       => '/x',
            'backup_size_bytes' => '0',
            'status'            => 'created',
            'metadata_json'     => '{}',
            'created_at'        => '2025-01-01',
        ];

        $backup = self::assertSucceeded(SystemBackup::fromRow($row));

        $this->assertSame(42, $backup->id);
        $this->assertSame(0, $backup->backupSizeBytes);
        $this->assertSame([], $backup->metadata);
    }
}
