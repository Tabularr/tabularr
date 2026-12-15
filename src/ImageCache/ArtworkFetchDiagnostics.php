<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * Collects source errors for one artwork lookup without treating an absent image as an error. A
 * `quiet` lookup, such as a page's, is one nobody waits on a report of, so its errors are traced
 * rather than warned about.
 */
final class ArtworkFetchDiagnostics
{
    public function __construct(public readonly bool $quiet = false) {}

    /** @var list<string> */
    public array $errors = [];

    /**
     * The connections that gave no answer, by their ids in the configuration. A folder that gave none
     * is no connection, so it stands in the errors alone.
     *
     * @var array<string, true>
     */
    public array $unansweredConnections = [];

    /**
     * Records transport and response errors without exposing upstream addresses or credentials.
     *
     * A 304 says the held image is still the one. A 406 is a miss like a 404. Sonarr and Radarr answer a missing cover with 406 when the
     * request accepts only images, because their 404 body is JSON.
     */
    public function record(int $status, string $body, string $contentType): void
    {
        if ($status === 304 || $status === 404 || $status === 406) {
            return;
        }
        if ($status < 200 || $status >= 300) {
            $this->errors[] = $status === 0 ? 'Artwork request failed' : 'Artwork request returned HTTP ' . $status;
            return;
        }
        if ($body === '' || ($contentType !== '' && !str_starts_with(strtolower(trim($contentType)), 'image/'))) {
            $this->errors[] = 'Artwork request returned no image';
        }
    }

    /**
     * Records a source that gave no answer, such as an album folder on a share that does not
     * answer, so the image it may hold is asked about again as an unanswered request's is.
     */
    public function recordUnanswered(string $error): void
    {
        $this->errors[] = $error;
    }

    /** Adds what another lookup collected. */
    public function add(self $other): void
    {
        $this->errors = [...$this->errors, ...$other->errors];
        $this->unansweredConnections += $other->unansweredConnections;
    }
}
