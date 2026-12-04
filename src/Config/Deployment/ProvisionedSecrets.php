<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * The outcome of a {@see SecretProvisioner} pass: the document to persist, and which
 * keys were filled in producing it.
 *
 * It is a carrier rather than a tuple, so the caller cannot mix the two up, and so nothing
 * being minted is expressed as an empty list rather than as a null the caller has to
 * remember to check. `$mintedKeys` is what makes provisioning safely idempotent. An empty
 * list means the document is byte-identical to what came in, so the caller can skip the
 * write entirely, and skipping the write is what makes re-running provision on every
 * service start harmless.
 */
final readonly class ProvisionedSecrets
{
    /**
     * @param array<string, mixed> $document The config document, with any empty secrets filled.
     * @param list<string> $mintedKeys Names (never values) of the keys that were generated.
     */
    public function __construct(
        public array $document,
        public array $mintedKeys,
    ) {}

    /** True when the document was changed and therefore needs writing. */
    public function changed(): bool
    {
        return $this->mintedKeys !== [];
    }
}
