<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\TlsVerificationPolicy;

/**
 * A {@see TlsVerificationPolicy} that records whether anything asked it, and relaxes if so.
 *
 * The permissive answer is the point rather than a convenience. A caller that reaches this class
 * is told not to verify, so a test using it fails loudly if the strict update transport ever
 * leaks back onto the policy path.
 *
 * It is a named class rather than an anonymous one, because a helper returning
 * `TlsVerificationPolicy` erases the extra property and every reader of `$consulted` then has to
 * be told the type again.
 */
final class RecordingTlsPolicy extends TlsVerificationPolicy
{
    public bool $consulted = false;

    /**
     * There is no `Config` here.
     *
     * The parent takes one only to read the operator's certificate-validation setting, and
     * {@see shouldVerify()} below never consults it. Constructing a real `Config` would drag a
     * container into a test about a single boolean.
     */
    public function __construct() {}

    public function shouldVerify(string $url): bool
    {
        $this->consulted = true;

        return false;
    }
}
