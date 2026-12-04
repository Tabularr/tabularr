<?php

declare(strict_types=1);

namespace App\Web\Api\V1;

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;

/**
 * Who made a v1 request: a token with its scopes, or the browser session, which holds every
 * scope a user can grant. See docs/API.md "Authentication".
 */
final readonly class V1Caller
{
    public const string KIND_TOKEN = 'token';

    public const string KIND_SESSION = 'session';

    /**
     * @param list<string> $scopes
     * @param ApiToken|null $token The token, whose path mappings translate the caller's paths, or null for the session.
     */
    private function __construct(
        public string $kind,
        public string $name,
        public array $scopes,
        #[\SensitiveParameter]
        public ?ApiToken $token = null,
    ) {}

    public static function token(#[\SensitiveParameter] ApiToken $token): self
    {
        return new self(self::KIND_TOKEN, $token->label, $token->scopes, $token);
    }

    public static function session(): self
    {
        return new self(self::KIND_SESSION, '', ApiTokenService::SCOPES);
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** @return array{type: string, name: string, scopes: list<string>} */
    public function toArray(): array
    {
        return ['type' => $this->kind, 'name' => $this->name, 'scopes' => $this->scopes];
    }
}
