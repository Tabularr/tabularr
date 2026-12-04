<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Config\Config;
use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Health\DatabaseFilesystemHealthCheck;
use App\Core\Health\HealthSeverity;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The other half of the decision to let NFS boot.
 *
 * Booting with a known risk is only defensible if the risk is stated somewhere the
 * operator will still see it after the startup line has scrolled away. So the NFS case
 * that {@see DatabaseDirectoryPreflight} lets through has to arrive on Settings → Status.
 */
final class DatabaseFilesystemHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $mountsPath = '';

    protected function setUp(): void
    {
        $this->mountsPath = $this->createTemporaryDirectory('db-fs-health') . '/db-fs-health';
    }

    public function testAnNfsDatabaseDirectoryGetsAWarningRow(): void
    {
        $issues = $this->check('nfs4')->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Databases are on a NFS4 mount', $issues[0]->title);
        self::assertTrue($issues[0]->hasAction());
    }

    /**
     * A refused type reaching here means the app booted past a check that should have
     * stopped it, and that is worth more than a yellow row.
     */
    public function testARefusedTypeSeenAtRuntimeIsAnError(): void
    {
        $issues = $this->check('cifs')->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
    }

    /** The ordinary install says nothing. A list that reports healthy installs is unread. */
    public function testALocalDatabaseDirectoryIsSilent(): void
    {
        self::assertSame([], $this->check('ext4')->issues());
    }

    private function check(string $type): DatabaseFilesystemHealthCheck
    {
        file_put_contents($this->mountsPath, implode("\n", [
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/share /mnt/nas ' . $type . ' rw 0 0',
        ]) . "\n");

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($type === 'ext4' ? '/var/lib/tabularr/databases' : '/mnt/nas/databases');

        return new DatabaseFilesystemHealthCheck(
            $config,
            new DatabaseDirectoryPreflight(new FilesystemTypeReader($this->mountsPath, HostPlatform::Linux)),
        );
    }
}
