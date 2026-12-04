<?php

declare(strict_types=1);

namespace Site\Http;

/**
 * One answer: a status, its headers and its body. Every answer of the three websites carries the security headers.
 */
final readonly class Response
{
    /** The policy forbids inline script and style, so the theme script is a file. */
    public const string CONTENT_SECURITY_POLICY = "default-src 'self'; img-src 'self' data:; "
        . "frame-ancestors 'none'; base-uri 'none'; form-action 'self'";

    /**
     * A browser that was here once over HTTPS asks over HTTPS alone for a year, so nobody in between can answer a
     * plain address. A browser ignores the header on an answer over plain HTTP, so a local preview sends it too.
     */
    public const string STRICT_TRANSPORT_SECURITY = 'max-age=31536000';

    /** @var array<string, string> */
    public const array SECURITY_HEADERS = [
        'Content-Security-Policy'   => self::CONTENT_SECURITY_POLICY,
        'X-Content-Type-Options'    => 'nosniff',
        'Referrer-Policy'           => 'strict-origin-when-cross-origin',
        'Strict-Transport-Security' => self::STRICT_TRANSPORT_SECURITY,
    ];

    /** @var array<string, string> */
    public array $headers;

    /**
     * @param array<string, string> $headers
     * @param list<string>          $cookies The lines that set a cookie. The preset website alone sets one.
     */
    public function __construct(
        public int $status,
        public string $body,
        array $headers = [],
        public array $cookies = [],
    ) {
        $this->headers = $headers + self::SECURITY_HEADERS;
    }

    public static function html(int $status, string $body): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function redirect(int $status, string $location): self
    {
        return new self($status, '', ['Location' => $location]);
    }

    public static function methodNotAllowed(): self
    {
        return new self(405, "Method not allowed\n", [
            'Allow'        => 'GET, HEAD',
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /**
     * The same answer without its body, for a `HEAD` request.
     */
    public function withoutBody(): self
    {
        return new self($this->status, '', $this->headers, $this->cookies);
    }

    /**
     * The same answer with more headers and cookies.
     *
     * @param array<string, string> $headers Headers that replace those of their name.
     * @param list<string>          $cookies
     */
    public function with(array $headers, array $cookies = []): self
    {
        return new self($this->status, $this->body, $headers + $this->headers, [...$this->cookies, ...$cookies]);
    }

    /**
     * Writes the status, the headers and the body to the client.
     */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }

        print $this->body;
    }
}
