<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * An update feed whose signature was checked.
 */
final readonly class SignedFeed
{
    /**
     * @param string $payload     The signed release list, as JSON text.
     * @param string $issued      The UTC time it was signed, as `YYYY-MM-DDThh:mm:ssZ`.
     * @param string $fingerprint The newest trusted key that signed it.
     */
    public function __construct(
        public string $payload,
        public string $issued,
        public string $fingerprint,
    ) {}
}
