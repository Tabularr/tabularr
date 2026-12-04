<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\TlsVerificationPolicy;

/**
 * A {@see TlsVerificationPolicy} whose answer is given rather than read from configuration.
 *
 * {@see RecordingTlsPolicy} answers "do not verify" so that a leak onto the policy path is loud.
 * This one answers whichever way the test needs, because the strict direction is a branch too.
 * `CURLOPT_SSL_VERIFYHOST` is 2 when the policy verifies and 0 when it does not, and both are
 * set explicitly rather than left to cURL's defaults.
 */
final class ScriptedTlsPolicy extends TlsVerificationPolicy
{
    /** @var list<string> Every URL the policy was asked about, in order. */
    public array $asked = [];

    /** There is no `Config` here, because {@see shouldVerify()} never consults one. */
    public function __construct(private readonly bool $verify) {}

    public function shouldVerify(string $url): bool
    {
        $this->asked[] = $url;

        return $this->verify;
    }
}
