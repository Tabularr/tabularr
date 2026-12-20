<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Utils\Json;

class Response
{
    /** The header PHP itself adds to name its version, which no answer carries. */
    public const string RUNTIME_VERSION_HEADER = 'X-Powered-By';

    /** @var callable|null */
    private $streamCallback = null;

    /** The whole file the web server may stream in place of the callback, when it takes files. */
    private ?OpenedFile $wholeFile = null;

    /** @var list<\Closure(): void> The work {@see \App\Web\WebKernel::runAfterSend()} runs once the client has the answer. */
    private array $afterSend = [];

    public function __construct(
        private readonly string $body,
        private readonly int    $statusCode = 200,
        /** @var array<string, string> */
        private readonly array  $headers = [],
    ) {}

    /**
     * Creates a streaming response that serves a file directly from disk.
     *
     * Range support follows one rule rather than a per-caller argument. A response that
     * hands back the whole file supports ranges, and a truncated preview does not. Pass
     * $previewLimit greater than 0 to cap the streamed bytes, as a text preview does.
     * Such a response withholds `Accept-Ranges`, because its Content-Length describes
     * the excerpt rather than the resource, and a client asking for `bytes=N-` would be
     * answered from a different notion of the file's length.
     *
     * Deriving the answer here is what keeps a media type from being served without
     * `Accept-Ranges`, which leaves a browser unable to seek in it.
     *
     * The file is opened here, proved to be the one its path names, and streamed from that
     * handle, so the bytes sent are the file the caller checked. See {@see OpenedFile}. A file
     * that changed as it opened answers 404. A whole file is handed to the web server when it
     * takes files, so no PHP thread waits on the stream. See {@see FileHandoff}. A preview is
     * always streamed here.
     *
     * @param bool $resolved Whether the caller resolved every link in `$filePath`, as
     *        {@see \App\Web\Services\Files\PlayableFileLocator} does, so a link found at its end
     *        means the path changed after the check.
     * @param int $partBytes The most bytes a range is answered with, or 0 for all of it. Such a part
     *        is read and the file closed before it is sent, for {@see PlayedFile}.
     */
    public static function serveFile(
        string  $filePath,
        string  $contentType,
        int     $previewLimit = 0,
        ?string $rangeHeader = null,
        bool    $resolved = false,
        int     $partBytes = 0,
    ): self {
        $file = OpenedFile::open($filePath, $resolved);
        if ($file === false) {
            return new self('The file changed as it was opened, so it was not sent.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $fileSize = $file === null ? 0 : $file->size;
        $acceptRanges = ($previewLimit <= 0);

        $headers = ['Content-Type' => $contentType];
        $statusCode = 200;
        $start = 0;
        $end = ($fileSize > 0) ? ($fileSize - 1) : -1;

        if ($acceptRanges) {
            $headers['Accept-Ranges'] = 'bytes';
            if ($rangeHeader !== null && $fileSize > 0) {
                $parsed = self::parseRangeHeader($rangeHeader, $fileSize);
                if ($parsed !== null) {
                    if ($parsed['unsatisfiable']) {
                        $statusCode = 416;
                        $headers['Content-Range'] = 'bytes */' . $fileSize;
                        $headers['Content-Length'] = '0';
                        $start = 0;
                        $end = -1;
                    } else {
                        $start = $parsed['start'];
                        $end = $partBytes > 0 ? min($parsed['end'], $start + $partBytes - 1) : $parsed['end'];
                        $statusCode = 206;
                        $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $fileSize;
                        $headers['Content-Length'] = (string) max(0, $end - $start + 1);
                    }
                }
            }

            if (!isset($headers['Content-Length'])) {
                $headers['Content-Length'] = (string) $fileSize;
            }
        } else {
            $limit = min($fileSize, $previewLimit);
            $end = ($limit > 0) ? ($start + $limit - 1) : -1;
            $headers['Content-Length'] = (string) $limit;
        }

        if ($partBytes > 0 && $statusCode === 206 && $file !== null) {
            $part = (string) stream_get_contents($file->handle, max(0, $end - $start + 1), $start);
            fclose($file->handle);

            return new self($part, $statusCode, $headers);
        }

        $instance = new self('', $statusCode, $headers);
        $instance->wholeFile = $acceptRanges ? $file : null;
        $instance->streamCallback = static function () use ($file, $start, $end): void {
            if ($file === null) {
                return;
            }
            $fp = $file->handle;
            fseek($fp, $start);
            $remaining = max(0, $end - $start + 1);
            $chunkSize = 65536; // 64 KB chunks
            $timeLimit = (int) ini_get('max_execution_time');
            while ($remaining > 0 && !feof($fp)) {
                if (connection_aborted()) {
                    break;
                }
                // Each chunk restarts the execution timer at its configured value, so a stream
                // that keeps moving outlives the limit and a stalled one still ends.
                if ($timeLimit > 0) {
                    set_time_limit($timeLimit);
                }
                $chunk = fread($fp, min($chunkSize, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
                if (connection_aborted()) {
                    break;
                }
            }
            fclose($fp);
        };

        return $instance;
    }

    /**
     * The one Range shape a whole file answers: a single range in lowercase `bytes`, from an
     * offset or counting back from the end, with no number Go's parser cannot hold.
     *
     * The Caddyfile drops every other Range header before the web server streams a handed-off
     * file, because Go answers 416 to a form this parser ignores and an empty 206 to `-0`. So
     * a range answers the same from PHP and from the web server.
     */
    public const string ONE_RANGE = '^bytes=(?:(\d{1,18})-(\d{0,18})|-(0{0,17}[1-9]\d{0,17}))$';

    /**
     * Parses the one byte range {@see ONE_RANGE} names. Returns null for any other header, so
     * the caller ignores it and serves the whole file, as RFC 9110 lets a server do.
     *
     * @return array{start:int,end:int,unsatisfiable:bool}|null
     */
    private static function parseRangeHeader(string $rangeHeader, int $fileSize): ?array
    {
        if (preg_match('/' . self::ONE_RANGE . '/', trim($rangeHeader), $m) !== 1) {
            return null;
        }

        if (($m[3] ?? '') !== '') {
            return ['start' => max(0, $fileSize - (int) $m[3]), 'end' => $fileSize - 1, 'unsatisfiable' => false];
        }

        $start = (int) $m[1];
        $end = min($m[2] !== '' ? (int) $m[2] : $fileSize - 1, $fileSize - 1);
        if ($start >= $fileSize || $end < $start) {
            return ['start' => 0, 'end' => -1, 'unsatisfiable' => true];
        }

        return ['start' => $start, 'end' => $end, 'unsatisfiable' => false];
    }

    /**
     * Creates a streaming response driven by a callable, such as one piping ffmpeg
     * output. The callback echoes all of the output.
     */
    /** @param array<string, string> $headers */
    public static function withStream(callable $streamCallback, array $headers = [], int $statusCode = 200): self
    {
        $instance = new self('', $statusCode, $headers);
        $instance->streamCallback = $streamCallback;
        return $instance;
    }

    public static function html(string $html, int $statusCode = 200): self
    {
        return new self($html, $statusCode, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function redirect(string $url, int $statusCode = 302): self
    {
        return new self('', $statusCode, ['Location' => $url]);
    }

    /**
     * The payload as JSON, with each byte that is not UTF-8 as U+FFFD.
     *
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $statusCode = 200): self
    {
        $json = Json::encodeDisplayValue($payload);
        if ($json === null) {
            $json = '{"ok":false,"error":"Failed to encode JSON response"}';
            $statusCode = 500;
        }

        return new self($json, $statusCode, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        $instance = new self($this->body, $this->statusCode, $headers);
        // Carry the stream across. Without this, serveFile()->withHeader(...) replaces
        // the streamed file with an empty body. The web server keeps the added header.
        $instance->streamCallback = $this->streamCallback;
        $instance->wholeFile = $this->wholeFile;
        $instance->afterSend = $this->afterSend;
        return $instance;
    }

    /**
     * Adds work that runs after the client has the whole answer, such as a write a busy
     * database could hold. The work runs on the same PHP thread, so it never outlives the
     * process, and the client never waits for it.
     *
     * @param \Closure(): void $work
     */
    public function afterSend(\Closure $work): self
    {
        $this->afterSend[] = $work;

        return $this;
    }

    /** @return list<\Closure(): void> */
    public function afterSendWork(): array
    {
        return $this->afterSend;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** The file the web server would stream in place of PHP, or null. */
    public function fileHandoff(): ?FileHandoff
    {
        return $this->wholeFile === null ? null : FileHandoff::forOpened($this->wholeFile);
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Writes the status, the headers and the body.
     *
     * PHP adds `X-Powered-By` with its version before the app runs whenever `expose_php` is
     * on, so it is withdrawn here, ahead of every other header, whatever ini the server read.
     */
    public function send(): void
    {
        $writesHeaders = PHP_SAPI !== 'cli' && !headers_sent();
        if ($writesHeaders) {
            header_remove(self::RUNTIME_VERSION_HEADER);
            if ($this->namesItsOwnCaching()) {
                // PHP's session adds Expires and Pragma headers that forbid every cache, and the
                // answer's Cache-Control replaces only its own namesake. Chromium asks the server
                // again for an answer with `Pragma: no-cache` whatever its max-age says, so a
                // poster kept for a day would be asked about at every look.
                header_remove('Pragma');
                header_remove('Expires');
            }
        }
        $handoff = $this->wholeFile !== null && $writesHeaders && FileHandoff::serverTakesFiles($_SERVER)
            ? FileHandoff::forOpened($this->wholeFile)
            : null;
        if ($handoff !== null) {
            foreach ($handoff->headers($this->headers) as $name => $value) {
                header($name . ': ' . $value);
            }
            http_response_code(200);

            return;
        }
        if ($writesHeaders) {
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            // The built-in server closes the connection only when the script ends, so a client
            // reads the answer as whole before the after-send work starts only by its length. A
            // 204 and a 304 have no body to measure.
            if ($this->afterSend !== [] && $this->streamCallback === null && !isset($this->headers['Content-Length'])
                && $this->statusCode !== 204 && $this->statusCode !== 304) {
                header('Content-Length: ' . strlen($this->body));
            }
            // After the headers, because PHP turns a status other than 201 or 3xx into 302
            // when a Location header is written, and a job's 202 carries one.
            http_response_code($this->statusCode);
        }

        if ($this->streamCallback !== null) {
            ($this->streamCallback)();
            return;
        }

        echo $this->body;
    }

    /** Whether the answer says itself how it is cached, by a Cache-Control header of its own. */
    private function namesItsOwnCaching(): bool
    {
        foreach (array_keys($this->headers) as $name) {
            if (strcasecmp($name, 'Cache-Control') === 0) {
                return true;
            }
        }

        return false;
    }
}
