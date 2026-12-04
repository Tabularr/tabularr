<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\AppDataRoot;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\BootError;
use App\Core\Logging\BootErrorHealthCheck;
use App\Core\Logging\BootErrorLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The badge for the one log Settings, Logs cannot enumerate.
 *
 * It runs against a real last-resort file under a temporary data root rather than a double,
 * because {@see BootErrorLog} is final for the same reason {@see BootError} is: the boot
 * floor takes no dependencies it could be handed a substitute for.
 */
final class BootErrorHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dataRoot = $this->createTemporaryDirectory('booterror') . '/data';
        mkdir($this->dataRoot . '/runtime', 0777, true);

        putenv(AppDataRoot::ENV_VAR . '=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

        parent::tearDown();
    }

    public function testItSaysNothingWhileTheLastResortLogIsEmpty(): void
    {
        self::assertSame([], (new BootErrorHealthCheck(new BootErrorLog()))->issues());
    }

    public function testItReportsAnErrorNamingTheFileOnceSomethingIsThere(): void
    {
        file_put_contents(BootError::fallbackLogPath(), "boot failed\n");

        $issues = (new BootErrorHealthCheck(new BootErrorLog()))->issues();

        self::assertCount(1, $issues);
        self::assertSame('boot.errors', $issues[0]->key);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
        self::assertStringContainsString(BootError::fallbackLogPath(), $issues[0]->message);
        self::assertSame('/settings/status#health', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->hasAction());
    }

    /**
     * It is sticky rather than dismissable, because the file is append-only and nothing
     * rotates it: the Status page's clear control is the acknowledgment, and it removes the
     * condition rather than hiding the row.
     */
    public function testItIsNotDismissable(): void
    {
        file_put_contents(BootError::fallbackLogPath(), "boot failed\n");

        self::assertFalse((new BootErrorHealthCheck(new BootErrorLog()))->issues()[0]->dismissable);
    }

    /** An empty file is not an entry, so a cleared record clears the badge. */
    public function testAnEmptyFileReadsAsCleared(): void
    {
        file_put_contents(BootError::fallbackLogPath(), '');

        self::assertSame([], (new BootErrorHealthCheck(new BootErrorLog()))->issues());
    }
}
