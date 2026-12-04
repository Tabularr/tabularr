<?php

declare(strict_types=1);

namespace Tests\Support\Connections\Servarr;

use App\Connections\Servarr\Clients\AbstractServarrClient;
use App\Connections\Servarr\Models\ServarrContext;

/**
 * A concrete {@see AbstractServarrClient} whose only job is to make the shared protected
 * transport reachable from a test. The real subclasses (series, episode, tag, bulk, …)
 * each wrap it in endpoint-specific logic; this one wraps it in nothing, so a test can
 * assert the transport's own behavior without a particular endpoint's shape getting in
 * the way.
 *
 * A named class rather than an anonymous one so its methods are visible to static
 * analysis at the call site.
 */
final class ServarrClientProbe extends AbstractServarrClient
{
    /** @return array<mixed>|null */
    public function fetch(ServarrContext $context, string $url): ?array
    {
        return $this->getJsonArray($context, $url, '[ServarrClientProbe] fetch failed');
    }

    /**
     * @param array<int, string> $urls
     * @return array<int, array<mixed>|null>
     */
    public function fetchBatch(ServarrContext $context, array $urls, bool $trackFailures = true): array
    {
        return $this->getJsonArrayBatch($context, $urls, '[ServarrClientProbe] batch fetch failed', $trackFailures);
    }

    public function fetchRaw(ServarrContext $context, string $url): ?string
    {
        return $this->getRawJsonBody($context, $url, '[ServarrClientProbe] raw fetch failed');
    }

    /** @return resource|null */
    public function fetchStream(ServarrContext $context, string $url)
    {
        return $this->getJsonBodyStream($context, $url, '[ServarrClientProbe] streamed fetch failed');
    }
}
