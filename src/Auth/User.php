<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Utils\RowCast;

/**
 * Typed model for a row in the users table, a local account for the browser login.
 *
 * It is not {@see \JsonSerializable}. Nothing about a user belongs in a JSON response,
 * least of all the password hash, and a model that cannot be serialized cannot be leaked
 * by an `ApiResponder::ok($user)`.
 *
 * {@see $sessionGeneration} is the server-side session revocation counter. Every
 * authenticated session carries the value it was minted with, and
 * {@see \App\Web\Security\SessionAuthenticator} rejects a session whose stamp is older
 * than the row's. Bumping it on a password change or an auth-method change logs every
 * browser out without a session store to sweep.
 */
final readonly class User
{
    public function __construct(
        public int     $id,
        public string  $username,
        #[\SensitiveParameter]
        public string  $passwordHash,
        public int     $sessionGeneration,
        public ?string $lastLoginAt,
        public string  $createdAt,
        public string  $updatedAt,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id               : RowCast::int($row['id'] ?? null),
            username         : RowCast::string($row['username'] ?? null),
            passwordHash     : RowCast::string($row['password_hash'] ?? null),
            sessionGeneration: RowCast::int($row['session_generation'] ?? null),
            lastLoginAt      : RowCast::nullableString($row['last_login_at'] ?? null),
            createdAt        : RowCast::string($row['created_at'] ?? null),
            updatedAt        : RowCast::string($row['updated_at'] ?? null),
        );
    }
}
