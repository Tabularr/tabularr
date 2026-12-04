<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Http\Request;

/**
 * An {@see ApiAuthGuard} that refuses every token and records the scope each call asked for.
 *
 * It reads no token, no database and no clock, so a handler behind it stops at its own refusal.
 */
final class RecordingApiAuthGuard extends ApiAuthGuard
{
    /** @var list<string> every scope asked for, in order */
    private array $asked = [];

    public function __construct()
    {
        // No parent::__construct(). Neither method below reads the parent's collaborators.
    }

    public function authenticate(
        Request $request,
        string $requiredScope,
        bool $allowBasicToken = false,
        ?\Closure $subject = null,
    ): ApiAuthResult {
        $this->asked[] = $requiredScope;

        return ApiAuthResult::unauthenticated('refused by the test guard');
    }

    public function logRefusal(Request $request, ApiAuthResult $auth, string $advice = ''): void {}

    /** @return list<string> the scopes asked for since the last {@see forget()} */
    public function asked(): array
    {
        return $this->asked;
    }

    public function forget(): void
    {
        $this->asked = [];
    }
}
