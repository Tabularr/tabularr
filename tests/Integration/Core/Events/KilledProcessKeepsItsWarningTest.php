<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Events;

use App\Config\AppDataRoot;
use App\Core\Process\ProcessEnvironment;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A command-line process lands a warning on the Events page as it logs it, so killing the
 * process later, with no shutdown flush, keeps the row.
 */
final class KilledProcessKeepsItsWarningTest extends ControllerDatabaseTest
{
    public function testAWarningSurvivesAKillRightAfterIt(): void
    {
        $script = dirname(__DIR__, 3) . '/Support/Events/log_warning_then_wait.php';
        $marker = $this->root . '/logged.txt';
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->root]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, $script, $marker],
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
        $logged = is_file($marker);
        // SIGKILL on Linux and TerminateProcess on Windows, so no shutdown function runs.
        proc_terminate($process, 9);
        proc_close($process);
        self::assertTrue($logged, 'The child never logged: ' . (string) @file_get_contents($this->root . '/child.err'));

        $runtime = new \SQLite3($this->root . '/runtime.db', SQLITE3_OPEN_READONLY);
        try {
            $messages = [];
            $rows = $runtime->query("SELECT message FROM events WHERE kind = 'warning'");
            while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
                $messages[] = $row[0];
            }
        } finally {
            $runtime->close();
        }

        self::assertSame(['MediaInfo could not read /music/Zz Broken Artist/Track 1.wav'], $messages);
    }
}
