<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Tasks\Scripts\ScriptTaskProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP's own error line, read from what a probe child printed before it died. The outputs are
 * shaped as the packaged runtimes printed them on lab guests on 2026-11-03, where the line
 * came twice, each copy after the probe's stack trace, and the boot error handler repeated it.
 */
final class ScriptTaskProbeErrorTest extends TestCase
{
    private const string DECLARATION = 'Declaration of Tabularr\ScriptTasks\FatalAtLoad::processItem(int $taskRunFile): int must be compatible with App\Tasks\Batch\Processors\AbstractBatchProcessor::processItem(App\MediaProcessing\Pipeline\Models\TaskRunFile $taskRunFile): App\Core\Models\Result';

    /** @return iterable<string, array{string, string|null}> */
    public static function outputs(): iterable
    {
        $trace = "Stack trace:\n#0 /opt/tabularr/src/Tasks/Scripts/ScriptTaskInspector.php(65): App\\Tasks\\Scripts\\ScriptTaskLoader::requireFile('/var/lib/tabula...')\n#1 {main}\n";
        yield 'Linux, cut mid trace' => [
            $trace . 'PHP Fatal error:  ' . self::DECLARATION . " in /var/lib/tabularr/tasks/FatalAtLoad.php on line 31\n" . $trace
                . '[ERROR] 2026-11-04 03:11:02.369 +00:00 [script-task-probe]: [BOOT-ERROR] ' . self::DECLARATION . " :: /var/lib/tabularr/tasks/FatalAtLoad.php:31\n",
            'Fatal error: ' . self::DECLARATION . ' in /var/lib/tabularr/tasks/FatalAtLoad.php on line 31',
        ];
        yield 'Windows, with carriage returns' => [
            "Fatal error: " . self::DECLARATION . " in C:\\ProgramData\\Tabularr\\tasks\\FatalAtLoad.php on line 31\r\n" . str_replace("\n", "\r\n", $trace),
            'Fatal error: ' . self::DECLARATION . ' in C:\ProgramData\Tabularr\tasks\FatalAtLoad.php on line 31',
        ];
        yield 'an uncaught exception' => [
            "PHP Fatal error:  Uncaught RuntimeException: boom in /data/tasks/Throws.php:12\n" . $trace,
            'Fatal error: Uncaught RuntimeException: boom in /data/tasks/Throws.php:12',
        ];
        yield 'a parse error' => [
            "PHP Parse error:  syntax error, unexpected token \"}\" in /data/tasks/Broken.php on line 4\n",
            'Parse error: syntax error, unexpected token "}" in /data/tasks/Broken.php on line 4',
        ];
        yield 'no error line' => ["Killed\n", null];
        yield 'a fatal error named inside a sentence' => ["The log says PHP Fatal error: x\n", null];
    }

    #[DataProvider('outputs')]
    public function testItReadsPhpsOwnLine(string $output, ?string $expected): void
    {
        self::assertSame($expected, ScriptTaskProbe::phpError($output));
    }
}
