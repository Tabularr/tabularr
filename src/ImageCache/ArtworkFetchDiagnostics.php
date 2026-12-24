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

    /** @var list<string> The name of each connection whose error is in {@see $errors}, once each. */
    public array $sources = [];

    /**
     * Pictures that were there and could not be used, such as the cover embedded in a damaged music
     * file. They are no errors, because the file answered, and asking again gives the same answer.
     *
     * @var list<string>
     */
    public array $unreadable = [];

    /**
     * The connections that gave no answer, by their ids in the configuration, each with whether it
     * reached nothing at all, rather than an answer that held no image. A folder that gave none is
     * no connection, so it stands in the errors alone.
     *
     * @var array<string, bool>
     */
    public array $unansweredConnections = [];

    /** Whether an answer came back to a request that gave no image. */
    public bool $answered = false;

    /**
     * Whether a request failed in a way that passes: nothing answered it, or the source answered that
     * it is busy or that it failed itself. Any other error is the source's answer for this image, which
     * asking again soon would only give again.
     */
    public bool $mayAnswerLater = false;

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
        $this->answered = $this->answered || $status !== 0;
        $this->mayAnswerLater = $this->mayAnswerLater || $status === 0 || $status === 408 || $status === 425 || $status === 429 || $status >= 500;
        if ($status < 200 || $status >= 300) {
            $this->errors[] = $status === 0 ? 'Artwork request failed' : 'Artwork request returned HTTP ' . $status;
            return;
        }
        if ($body === '' || ($contentType !== '' && !str_starts_with(strtolower(trim($contentType)), 'image/'))) {
            $this->errors[] = 'Artwork request returned no image';
        }
    }

    /**
     * Records the error of a connection under its name, so a report says which one it was.
     */
    public function recordFrom(string $source, string $error): void
    {
        $this->errors[] = $source . ': ' . $error;
        if (!in_array($source, $this->sources, true)) {
            $this->sources[] = $source;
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
        $this->sources = array_values(array_unique([...$this->sources, ...$other->sources]));
        $this->unreadable = [...$this->unreadable, ...$other->unreadable];
        $this->unansweredConnections += $other->unansweredConnections;
        $this->mayAnswerLater = $this->mayAnswerLater || $other->mayAnswerLater;
    }
}
