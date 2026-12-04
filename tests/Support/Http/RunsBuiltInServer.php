<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use PHPUnit\Framework\Assert;

/**
 * Runs PHP's built-in server on a free loopback port and talks raw HTTP to it.
 *
 * A test reaches the status line and the headers PHP writes only through a real server,
 * because the CLI SAPI writes neither.
 */
trait RunsBuiltInServer
{
    /**
     * Starts `php -S` serving $root through $router, with each of $ini passed as `-d`.
     *
     * The server's output goes to files in $logDirectory, $root when it is null, so a full
     * pipe never stalls it.
     *
     * @param list<string> $ini settings such as `expose_php=1`
     * @return array{0: resource, 1: int} the process and its port
     */
    private function startBuiltInServer(string $root, string $router, array $ini = [], ?string $logDirectory = null): array
    {
        $logDirectory ??= $root;
        $port = $this->freePort();
        $command = [PHP_BINARY];
        foreach ($ini as $setting) {
            $command[] = '-d';
            $command[] = $setting;
        }
        array_push($command, '-S', '127.0.0.1:' . $port, '-t', $root, $router);
        $server = proc_open(
            $command,
            [1 => ['file', $logDirectory . '/server.out', 'w'], 2 => ['file', $logDirectory . '/server.err', 'w']],
            $pipes,
        );
        Assert::assertIsResource($server);

        return [$server, $port];
    }

    /** @param resource $server */
    private function stopBuiltInServer($server): void
    {
        proc_terminate($server);
        proc_close($server);
    }

    /** Sends $request whole and returns the whole answer, head and body. */
    private function exchange(int $port, string $request): string
    {
        $connection = $this->connect($port);
        fwrite($connection, $request);
        $answer = (string) stream_get_contents($connection);
        fclose($connection);

        return $answer;
    }

    /** The status line and headers of a GET for $path, each line ending in CRLF. */
    private function headOfGet(int $port, string $path): string
    {
        $answer = $this->exchange($port, "GET " . $path . " HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

        return (string) strstr($answer, "\r\n\r\n", true) . "\r\n";
    }

    /**
     * Connects to the built-in server, waiting up to 30 seconds for it to listen, because a
     * loaded machine can leave a new `php -S` without processor time for longer than 10.
     *
     * @return resource
     */
    private function connect(int $port)
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
            if (is_resource($connection)) {
                // The connect timeout is also the read timeout, and feof() reads a timeout as the end.
                stream_set_timeout($connection, 30);

                return $connection;
            }
            usleep(50_000);
        }

        Assert::fail('The built-in server did not listen on port ' . $port . '.');
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
