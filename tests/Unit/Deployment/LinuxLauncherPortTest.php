<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The PHP fragment deploy/linux/tabularr-ui.sh writes to read `server.port`, run against
 * real config.json documents.
 *
 * The script prints the fragment one single-quoted line at a time, so the test takes each
 * literal as the shell would print it and runs the result. A line printed with `echo` must
 * carry no backslash, because dash's `echo` reads escapes, so the test refuses one.
 */
final class LinuxLauncherPortTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, string}> */
    public static function documents(): iterable
    {
        yield 'a moved port' => ['{"global_config":{"server.port":9191}}', '9191'];
        yield 'a byte order mark' => ["\xEF\xBB\xBF" . '{"global_config":{"server.port":9191}}', '9191'];
        yield 'no port set' => ['{"global_config":{}}', '0'];
        yield 'a document that does not parse' => ['{"global_config":', '0'];
    }

    #[DataProvider('documents')]
    public function testTheFragmentReadsTheFlatPortKey(string $document, string $expected): void
    {
        $dir = $this->createTemporaryDirectory('launcher-port');
        file_put_contents($dir . '/config.json', $document);
        file_put_contents($dir . '/fragment.php', $this->fragment());

        $process = proc_open(
            [PHP_BINARY, '-n', $dir . '/fragment.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['TABULARR_CONFIG_PATH' => $dir . '/config.json', 'SystemRoot' => (string) getenv('SystemRoot')],
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame('', $stderr);
        self::assertSame($expected, $stdout);
    }

    private function fragment(): string
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/linux/tabularr-ui.sh');
        if (preg_match('/^\s*\{\n(.*?)^\s*\} >"\$script"$/ms', $script, $block) !== 1) {
            self::fail('tabularr-ui.sh no longer writes the fragment in a { ... } >"$script" block.');
        }

        $lines = [];
        foreach (explode("\n", $block[1]) as $line) {
            if (preg_match("/^\\s*echo '([^']*)'$/", $line, $echo) === 1) {
                self::assertStringNotContainsString('\\', $echo[1], 'dash would read the escape in: ' . $line);
                $lines[] = $echo[1];
            } elseif (preg_match("/^\\s*printf '%s\\\\n' '([^']*)'$/", $line, $printf) === 1) {
                $lines[] = $printf[1];
            }
        }
        self::assertNotSame([], $lines);

        return implode("\n", $lines) . "\n";
    }
}
