<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use Closure;
use Site\Http\Response;

/**
 * A file the Inbox writes while it is sent, part by part, so a full table never sits in memory.
 *
 * It has the fields of a `Response`, and its body stays empty until it is written.
 */
final readonly class Download
{
    public string $body;

    /** @var array<string, string> */
    public array $headers;

    /** @var list<string> */
    public array $cookies;

    /**
     * @param array<string, string>          $headers
     * @param Closure(Closure(string): void): void $write Writes the file, a part at a time, to the function it is given.
     */
    public function __construct(
        public int $status,
        array $headers,
        private Closure $write,
        private bool $hasBody = true,
    ) {
        $this->headers = $headers + Response::SECURITY_HEADERS;
        $this->body    = '';
        $this->cookies = [];
    }

    public function withoutBody(): self
    {
        return new self($this->status, $this->headers, $this->write, false);
    }

    /** The whole file as text, which a test reads. */
    public function text(): string
    {
        $text = '';
        if ($this->hasBody) {
            ($this->write)(static function (string $part) use (&$text): void {
                $text .= $part;
            });
        }

        return $text;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->hasBody) {
            // A host's PHP may keep all output in a buffer of its own, which flush() leaves alone, so each
            // part is passed on from that buffer too, or a long file would fill PHP's memory.
            ($this->write)(static function (string $part): void {
                print $part;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            });
        }
    }
}
