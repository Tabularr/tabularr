<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `Response::send()` through PHP's built-in server, which writes the status line, applies
 * `max_execution_time` and adds `X-Powered-By`, all of which the CLI SAPI skips.
 *
 * PHP turns any status but 201 and 3xx into 302 when a Location header is written, and a
 * job's 202 carries a Location.
 */
final class ResponseThroughServerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    /** @return iterable<string, array{int, string}> */
    public static function statusesWithALocation(): iterable
    {
        yield 'a queued job' => [202, 'HTTP/1.1 202 Accepted'];
        yield 'a created row' => [201, 'HTTP/1.1 201 Created'];
        yield 'a redirect' => [303, 'HTTP/1.1 303 See Other'];
    }

    #[DataProvider('statusesWithALocation')]
    public function testTheStatusSurvivesALocationHeader(int $status, string $statusLine): void
    {
        $root = $this->createTemporaryDirectory('response-server');
        $this->writeScript($root, '(new App\Web\Http\Response("{}", ' . $status . ', ["Location" => "/api/v1/jobs/7"]))->send();');
        [$server, $port] = $this->startBuiltInServer($root, $root . '/index.php');

        try {
            $answer = $this->exchange($port, "POST / HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        } finally {
            $this->stopBuiltInServer($server);
        }
        $head = (string) strstr($answer, "\r\n\r\n", true) . "\r\n";

        self::assertSame($statusLine, strtok($head, "\r\n"));
        self::assertStringContainsString("\r\nLocation: /api/v1/jobs/7\r\n", $head);
    }

    /** @return iterable<string, array{string}> */
    public static function answersTheAppSends(): iterable
    {
        yield 'a page' => ['App\Web\Http\Response::html("<p>hi</p>")->send();'];
        yield 'a JSON refusal' => ['App\Web\Http\Response::json(["ok" => false], 403)->send();'];
        yield 'a streamed file' => ['App\Web\Http\Response::serveFile(__FILE__, "text/plain")->send();'];
    }

    /**
     * No answer names the PHP version, under a server whose ini turns `expose_php` on.
     *
     * The control is a script that echoes past `Response`, which proves the server adds the
     * header here, so its absence from the app's answers is the app's doing.
     */
    #[DataProvider('answersTheAppSends')]
    public function testNoAnswerNamesThePhpVersion(string $send): void
    {
        $root = $this->createTemporaryDirectory('response-server');
        $this->writeScript($root, $send);
        file_put_contents($root . '/control.php', '<?php echo "plain";');
        [$server, $port] = $this->startBuiltInServer($root, $root . '/index.php', ['expose_php=1']);

        try {
            $head = $this->headOfGet($port, '/');
        } finally {
            $this->stopBuiltInServer($server);
        }
        [$controlServer, $controlPort] = $this->startBuiltInServer($root, $root . '/control.php', ['expose_php=1']);
        try {
            $controlHead = $this->headOfGet($controlPort, '/');
        } finally {
            $this->stopBuiltInServer($controlServer);
        }

        self::assertStringContainsStringIgnoringCase("\r\nX-Powered-By: PHP/", $controlHead, 'The server added no version header, so this proves nothing.');
        self::assertStringStartsWith('HTTP/1.1 ', $head);
        self::assertStringNotContainsStringIgnoringCase('X-Powered-By', $head);
    }

    /**
     * An answer that says how long the browser may keep it carries none of the headers the session
     * adds to forbid every cache, because Chromium asks again at every look for an answer with
     * `Pragma: no-cache`, whatever its max-age says.
     *
     * The control is an answer that names no caching of its own, which keeps the session's headers,
     * so their absence from the other is the app's doing.
     */
    public function testAnAnswerThatNamesItsOwnCachingKeepsNoneOfTheSessionsNoCacheHeaders(): void
    {
        $root = $this->createTemporaryDirectory('response-server');
        $this->writeScript(
            $root,
            'session_save_path(__DIR__); session_start();'
            . ' $headers = isset($_GET["own"]) ? ["Content-Type" => "image/jpeg", "Cache-Control" => "public, max-age=86400"] : ["Content-Type" => "text/html"];'
            . ' (new App\Web\Http\Response("x", 200, $headers))->send();',
        );
        [$server, $port] = $this->startBuiltInServer($root, $root . '/index.php', ['session.cache_limiter=nocache']);

        try {
            $own = $this->headOfGet($port, '/?own=1');
            $control = $this->headOfGet($port, '/');
        } finally {
            $this->stopBuiltInServer($server);
        }

        self::assertStringContainsStringIgnoringCase("\r\nPragma: no-cache\r\n", $control, 'The session added no Pragma header, so this proves nothing.');
        self::assertStringContainsStringIgnoringCase("\r\nExpires: ", $control);
        self::assertStringContainsString("\r\nCache-Control: public, max-age=86400\r\n", $own);
        self::assertStringNotContainsStringIgnoringCase("\r\nPragma:", $own);
        self::assertStringNotContainsStringIgnoringCase("\r\nExpires:", $own);
    }

    /**
     * A file streamed past `max_execution_time` arrives whole, because each chunk restarts the timer.
     *
     * The server paces itself at 52 ms per megabyte, about 3 s against a 1 s limit. A slow reader
     * cannot pace it, because Windows buffers 13 to 45 MB of a loopback stream.
     */
    public function testAStreamOutlivesTheExecutionTimeLimitWhileItMoves(): void
    {
        $root = $this->createTemporaryDirectory('response-server');
        $payload = str_repeat(random_bytes(1024 * 1024), 48);
        file_put_contents($root . '/payload.bin', $payload);
        $this->writeScript(
            $root,
            '$unpaced = 0;'
            . ' ob_start(static function (string $chunk) use (&$unpaced): string {'
            . ' $unpaced += strlen($chunk);'
            . ' if ($unpaced >= 1048576) { $unpaced -= 1048576; usleep(52_000); }'
            . ' return $chunk; });'
            . ' App\Web\Http\Response::serveFile(__DIR__ . "/payload.bin", "application/octet-stream")->send();',
        );
        [$server, $port] = $this->startBuiltInServer($root, $root . '/index.php', ['max_execution_time=1']);

        try {
            $started = microtime(true);
            $answer = $this->exchange($port, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $elapsed = microtime(true) - $started;
        } finally {
            $this->stopBuiltInServer($server);
        }
        $body = substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);

        self::assertSame(strlen($payload), strlen($body), 'The stream was cut before its end.');
        self::assertSame(hash('sha256', $payload), hash('sha256', $body));
        self::assertGreaterThan(2.0, $elapsed, 'The stream ended before it ran past the limit twice.');
    }

    /** Writes $root/index.php, which loads the autoloader and then runs $code. */
    private function writeScript(string $root, string $code): void
    {
        $autoload = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);
        file_put_contents($root . '/index.php', '<?php require ' . $autoload . '; ' . $code);
    }
}
