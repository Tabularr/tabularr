<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Core\Utils\Json;

/**
 * What a source said an image was when it served it, so a later request can ask whether it
 * changed instead of fetching it again. See docs/CACHING.md "The artwork cache".
 *
 * `address` is a digest of the image's address without its host or credential, and `etag` and
 * `lastModified` are the answer's own. A source that names each picture by a version of its own,
 * as Plex does, puts that name into the address and sends neither.
 */
final readonly class ImageValidator
{
    private function __construct(
        public string $address,
        public string $etag,
        public string $lastModified,
    ) {}

    /**
     * @param string $path The image's address without host and credential.
     * @param array<string, string> $headers The answer's headers by their lowercase names.
     */
    public static function of(string $path, array $headers = []): self
    {
        return new self(
            substr(sha1($path), 0, 20),
            self::headerValue($headers['etag'] ?? ''),
            self::headerValue($headers['last-modified'] ?? ''),
        );
    }

    /** Whether this is the same address, so its dates and tags speak for it. */
    public function names(string $path): bool
    {
        return $this->address === substr(sha1($path), 0, 20);
    }

    /**
     * The request headers that ask whether the image at `$path` changed, or none for another
     * address or an answer that carried neither a tag nor a date.
     *
     * @return list<string>
     */
    public function conditions(string $path): array
    {
        if (!$this->names($path)) {
            return [];
        }

        return array_values(array_filter([
            $this->etag === '' ? '' : 'If-None-Match: ' . $this->etag,
            $this->lastModified === '' ? '' : 'If-Modified-Since: ' . $this->lastModified,
        ], static fn(string $header): bool => $header !== ''));
    }

    /** One line of text a cache entry keeps beside the image. */
    public function toLine(): string
    {
        return Json::encodeValue([$this->address, $this->etag, $this->lastModified]) ?? '';
    }

    public static function fromLine(string $line): ?self
    {
        $parts = $line === '' ? null : Json::decodeValue($line, $problem);
        if (!is_array($parts) || count($parts) !== 3) {
            return null;
        }
        [$address, $etag, $lastModified] = array_values($parts);

        return is_string($address) && is_string($etag) && is_string($lastModified) ? new self($address, $etag, $lastModified) : null;
    }

    /** A header value with nothing that could end its line when it is sent back. */
    private static function headerValue(string $value): string
    {
        return preg_match('/^[\x20-\x7E]{1,200}$/D', trim($value)) === 1 ? trim($value) : '';
    }
}
