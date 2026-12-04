<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;

final class UnredactedUrlLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /** Line 20: the shape the leak actually took in HttpClient::request(). */
    public function logsRawUrl(string $url): void
    {
        $this->logger->debug('[Client] request: GET ' . $url);
    }

    /** Line 26: a URL laundered through sprintf() is still a URL in the log line. */
    public function logsRawUrlViaSprintf(string $endpoint): void
    {
        $this->logger->error(\sprintf('[Client] failed: %s', $endpoint));
    }

    /** Line 32: a Result failure message is logged before the Result dies. */
    public function failsWithRawUrl(string $requestUri): Result
    {
        return Result::runtimeFailure('[Client] unreachable: ' . $requestUri);
    }

    /** Line 38: a property is as leaky as a local. */
    public function logsPropertyUrl(): void
    {
        $this->logger->warning('[Client] stale: ' . $this->baseUrl);
    }

    private string $baseUrl = '';
}

final class RedactedUrlLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function logsRedactedUrl(string $url): void
    {
        $this->logger->debug('[Client] request: GET ' . UrlRedactor::redact($url));
    }

    /** Redacted inside sprintf(). The walk must see through the wrapper. */
    public function logsRedactedUrlViaSprintf(string $endpoint): void
    {
        $this->logger->error(\sprintf('[Client] failed: %s', UrlRedactor::redact($endpoint)));
    }

    public function failsWithRedactedUrl(string $requestUri): Result
    {
        return Result::runtimeFailure('[Client] unreachable: ' . UrlRedactor::redact($requestUri));
    }

    /** A non-URL string is none of the rule's business, redacted or not. */
    public function logsSomethingElse(string $filename, int $ratingKey): void
    {
        $this->logger->debug('[Client] wrote ' . $filename . ' for ' . $ratingKey);
    }

    /** Not a logging sink. A URL may be passed around freely. */
    public function usesUrl(string $url): string
    {
        return \strtoupper($url);
    }
}
