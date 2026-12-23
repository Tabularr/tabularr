<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\CurlToolDownloader;
use App\Tools\Provisioning\DownloadedPart;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\AwaitsProcessOutput;
use Tests\Support\Outbound\MadeUpServerCertificate;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a tool download does with the part an earlier try left, against a server over TLS that gives
 * each answer a download server can give to a request for the rest of a file.
 */
#[CoversClass(CurlToolDownloader::class)]
#[CoversClass(DownloadedPart::class)]
final class ContinuedDownloadTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use AwaitsProcessOutput;
    use CreatesTemporaryDirectories;

    private const int BYTES = 60_000;

    private const int PART = 25_000;

    /**
     * Each case: the bytes of an earlier try, the server's answers in order, the ranges asked for,
     * whether the download succeeds and was continued, and the bytes the file holds afterwards.
     *
     * @return iterable<string, array{int, list<array{head: list<string>, from: int, to: int}>, list<string>, bool, bool, int}>
     */
    public static function answers(): iterable
    {
        $whole = ['head' => ['HTTP/1.1 200 OK', 'Content-Length: ' . self::BYTES], 'from' => 0, 'to' => self::BYTES];
        $rest = self::part(self::PART, self::BYTES);
        $range = 'bytes=' . self::PART . '-';

        yield 'nothing is here yet' => [0, [$whole], [''], true, false, self::BYTES];
        yield 'the connection drops' => [0, [['to' => self::PART] + $whole], [''], false, false, self::PART];
        yield 'the answer names no length and ends early' => [0, [['head' => ['HTTP/1.1 200 OK'], 'from' => 0, 'to' => self::PART]], [''], false, false, self::PART];
        yield 'the server goes on' => [self::PART, [$rest], [$range], true, true, self::BYTES];
        yield 'the server goes on behind a redirect' => [self::PART, [
            ['head' => ['HTTP/1.1 302 Found', 'Location: https://127.0.0.1:@PORT@/there', 'Content-Range: bytes 0-9/10', 'Content-Length: 0'], 'from' => 0, 'to' => 0],
            $rest,
        ], [$range, $range], true, true, self::BYTES];
        yield 'the connection drops again' => [self::PART, [['to' => 40_000] + $rest], [$range], false, false, 40_000];
        yield 'the server knows no ranges' => [self::PART, [$whole], [$range], true, false, self::BYTES];
        yield 'the server has nothing past that byte' => [self::PART, [self::error('416 Range Not Satisfiable'), $whole], [$range, ''], true, false, self::BYTES];
        yield 'the server refuses the range' => [self::PART, [self::error('501 Not Implemented'), $whole], [$range, ''], true, false, self::BYTES];
        yield 'the server offers a file of another size' => [self::PART, [self::part(self::PART, 50_000), $whole], [$range, ''], true, false, self::BYTES];
        yield 'the server goes on elsewhere' => [self::PART, [self::part(0, self::BYTES), $whole], [$range, ''], true, false, self::BYTES];
        yield 'the server is down' => [self::PART, [self::error('503 Service Unavailable')], [$range], false, false, self::PART];
        yield 'the file is gone from the server' => [self::PART, [self::error('404 Not Found'), self::error('404 Not Found')], [$range, ''], false, false, self::PART];
    }

    /**
     * @param list<array{head: list<string>, from: int, to: int}> $answers
     * @param list<string> $ranges
     */
    #[DataProvider('answers')]
    public function testADownloadGoesOnOrStartsOverAsTheServerAnswers(int $here, array $answers, array $ranges, bool $success, bool $continued, int $left): void
    {
        $body = random_bytes(self::BYTES);
        $folder = $this->createTemporaryDirectory('download-stand-in');
        $file = $folder . '/file.part';
        if ($here > 0) {
            file_put_contents($file, substr($body, 0, $here));
        }

        $said = $this->download($folder, $body, $answers, self::BYTES, $file);

        self::assertSame($ranges, file($folder . '/ranges', FILE_IGNORE_NEW_LINES));
        self::assertSame([$success, $continued], [$said['success'], $said['continued']]);
        self::assertSame(substr($body, 0, $left), file_get_contents($file), 'The file holds the first bytes of the whole one.');
        if ($success) {
            self::assertSame(self::BYTES, $said['last'], 'The progress counts the bytes that were here.');
        }
    }

    /** A server that sends more than the pinned size has another file, so nothing of it is kept. */
    public function testAFileThatIsFarTooLargeIsNotKept(): void
    {
        $body = str_repeat(random_bytes(1024), 2048);
        $folder = $this->createTemporaryDirectory('download-stand-in');

        $said = $this->download($folder, $body, [['head' => ['HTTP/1.1 200 OK'], 'from' => 0, 'to' => strlen($body)]], 1000, $folder . '/file.part');

        self::assertFalse($said['success']);
        self::assertIsString($said['message']);
        self::assertStringContainsString('exceeded its expected size (1000 bytes)', $said['message']);
        self::assertFileDoesNotExist($folder . '/file.part');
    }

    /**
     * Downloads the stand-in's file once, in a process that trusts the stand-in's authority.
     *
     * @param list<array{head: list<string>, from: int, to: int}> $answers
     * @return array<array-key, mixed>
     */
    private function download(string $folder, string $body, array $answers, int $pinned, string $file): array
    {
        $certificate = new MadeUpServerCertificate($folder);
        file_put_contents($folder . '/body', $body);
        file_put_contents($folder . '/answers.json', json_encode($answers, JSON_THROW_ON_ERROR));
        $server = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/Support/Outbound/download-stand-in.php', $folder]);
        $server->setTimeout(60);
        $server->start();
        try {
            $this->awaitOutput($server, "\n");
            $port = (int) substr(trim($server->getOutput()), 5);
            $client = new Process([
                PHP_BINARY, '-d', 'curl.cainfo=' . $certificate->authority, dirname(__DIR__, 3) . '/Support/Outbound/run-tool-downloader.php',
                'https://127.0.0.1:' . $port . '/model.tar.bz2', (string) $pinned, $file,
            ]);
            $client->setTimeout(60);
            $client->mustRun();
        } finally {
            $server->stop(1);
        }
        $said = json_decode($client->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($said);

        return $said;
    }

    /** @return array{head: list<string>, from: int, to: int} */
    private static function part(int $from, int $of): array
    {
        return [
            'head' => ['HTTP/1.1 206 Partial Content', 'Content-Range: bytes ' . $from . '-' . ($of - 1) . '/' . $of, 'Content-Length: ' . ($of - $from)],
            'from' => $from,
            'to'   => $of,
        ];
    }

    /** @return array{head: list<string>, from: int, to: int} */
    private static function error(string $status): array
    {
        return ['head' => ['HTTP/1.1 ' . $status, 'Content-Length: 0'], 'from' => 0, 'to' => 0];
    }
}
