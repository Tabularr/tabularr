<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\StopRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The stop record is a contract with the two supervisor scripts, so the file name and the
 * timestamp shape they write are pinned here against the scripts themselves.
 */
final class StopRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('stop-record') . '/' . StopRecord::FILE_NAME;
    }

    public function testTheTimeTheShellSupervisorWritesIsRead(): void
    {
        file_put_contents($this->path, "2026-10-11T14:03:09Z\n");

        self::assertSame(gmmktime(14, 3, 9, 10, 11, 2026), new StopRecord($this->path)->requestedAt());
    }

    public function testTheTimeTheWindowsSupervisorWritesIsRead(): void
    {
        file_put_contents($this->path, "2026-10-11T14:03:09Z\r\n");

        self::assertSame(gmmktime(14, 3, 9, 10, 11, 2026), new StopRecord($this->path)->requestedAt());
    }

    public function testNoRecordAndAnUnreadableRecordAreNoStop(): void
    {
        self::assertNull(new StopRecord($this->path)->requestedAt());

        file_put_contents($this->path, "yesterday\n");
        self::assertNull(new StopRecord($this->path)->requestedAt());
    }

    /** run-app.sh writes the record on a stop signal and on a power intent, each before it stops the server. */
    public function testTheShellSupervisorWritesTheRecordBeforeEachRequestedStop(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/run-app.sh');

        self::assertStringContainsString('STOP_RECORD="$RUNTIME_DIR/' . StopRecord::FILE_NAME . '"', $script);
        self::assertStringContainsString("date -u '+%Y-%m-%dT%H:%M:%SZ' > \"\$STOP_RECORD\"", $script);
        self::assertMatchesRegularExpression('/on_stop_signal\(\) \{\n    record_stop\n/', $script);
        self::assertMatchesRegularExpression('/intent="\$\(read_and_clear_intent\)"\n\s+record_stop\n\s+log "intent \'\$intent\' received; stopping server/', $script);
    }

    /** run-app.ps1 writes it on a power intent, before the stop ends the task workers. */
    public function testTheWindowsSupervisorWritesTheRecordOnAPowerIntent(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/run-app.ps1');

        self::assertStringContainsString("\$stopRecordFile = Join-Path \$runtimeDir '" . StopRecord::FILE_NAME . "'", $script);
        self::assertMatchesRegularExpression(
            '/Write-Log "intent \'\$intent\' received"\n(?:\s+#.*\n)*\s+try \{\n\s+Set-Content -LiteralPath \$stopRecordFile -Value \(\[DateTime\]::UtcNow\.ToString\("yyyy-MM-dd\'T\'HH:mm:ss\'Z\'", \[Globalization\.CultureInfo\]::InvariantCulture\)\) -Encoding ASCII/',
            $script,
        );
    }
}
