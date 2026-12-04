<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `web/router.php` under `php -S`, for the answers it gives without reaching index.php.
 *
 * A route through index.php leaves by `Response::send()`, which ResponseThroughServerTest covers.
 */
final class DevRouterThroughServerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    private const string WEB_ROOT = __DIR__ . '/../../../web';

    /** @return iterable<string, array{string, string}> */
    public static function answersTheRouterGivesItself(): iterable
    {
        yield 'a cover the router short-circuits' => ['/MediaCover/7/poster.jpg', 'HTTP/1.1 204 No Content'];
        yield 'a static stylesheet' => ['/assets/css/app/auth.css', 'HTTP/1.1 200 OK'];
    }

    /**
     * No answer names the PHP version, under a server whose ini turns `expose_php` on.
     *
     * The control is a router that echoes, which proves the server adds the header here.
     */
    #[DataProvider('answersTheRouterGivesItself')]
    public function testNoAnswerNamesThePhpVersion(string $path, string $statusLine): void
    {
        $webRoot = (string) realpath(self::WEB_ROOT);
        $scratch = $this->createTemporaryDirectory('dev-router');
        file_put_contents($scratch . '/control.php', '<?php echo "plain";');

        [$server, $port] = $this->startBuiltInServer($webRoot, $webRoot . '/router.php', ['expose_php=1'], $scratch);
        try {
            $head = $this->headOfGet($port, $path);
        } finally {
            $this->stopBuiltInServer($server);
        }
        [$controlServer, $controlPort] = $this->startBuiltInServer($scratch, $scratch . '/control.php', ['expose_php=1']);
        try {
            $controlHead = $this->headOfGet($controlPort, '/');
        } finally {
            $this->stopBuiltInServer($controlServer);
        }

        self::assertStringContainsStringIgnoringCase("\r\nX-Powered-By: PHP/", $controlHead, 'The server added no version header, so this proves nothing.');
        self::assertSame($statusLine, strtok($head, "\r\n"));
        self::assertStringNotContainsStringIgnoringCase('X-Powered-By', $head);
    }

    /**
     * Under any other SAPI the router stops before index.php, so a packaged server that runs
     * it for `/router.php/<path>` boots no second app for an anonymous caller.
     */
    public function testAnotherServerNeverReachesIndex(): void
    {
        $router = (string) realpath(self::WEB_ROOT . '/router.php');
        $code = '$_SERVER["REQUEST_URI"] = "/router.php/settings"; include ' . var_export($router, true) . ';'
            . ' echo "\n", json_encode(array_map("basename", get_included_files()));';
        // A router that went on would boot the app, so it gets a data root of its own.
        // forChild() leaves out a digit-named variable a ParaTest worker can carry, which
        // Windows refuses the whole environment over.
        $env = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->createTemporaryDirectory('dev-router-data')]);
        self::assertTrue($env->isSuccess(), $env->getMessage());
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env->getValue());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $output);
        $lines = explode("\n", $output);
        self::assertSame('', $lines[0], 'The router wrote a body.');
        self::assertSame(['router.php'], json_decode($lines[1] ?? '[]', true), 'The router went on to another file.');
    }
}
