<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\Repositories\MetadataProviderTokenRepository;

/**
 * A token store held in memory, so a provider client test needs no runtime database. It counts
 * the saves and forgets, and keeps no expiry, because a test reads whether a login happened.
 */
final class InMemoryMetadataProviderTokens extends MetadataProviderTokenRepository
{
    /** @var array<string, string> "service keyHash" => token */
    public array $tokens = [];

    public int $saves = 0;

    public int $forgets = 0;

    public function __construct()
    {
        // No parent constructor: nothing reaches a database.
    }

    public function find(string $service, string $keyHash): Result
    {
        return Result::successWithString($this->tokens[$service . ' ' . $keyHash] ?? '', '', LogLevel::Debug);
    }

    public function save(string $service, string $keyHash, #[\SensitiveParameter] string $token, int $expiresAt): Result
    {
        $this->saves++;
        $this->tokens[$service . ' ' . $keyHash] = $token;

        /** @var Result<null> */
        return Result::success('Saved.', LogLevel::Debug);
    }

    public function forget(string $service, string $keyHash): Result
    {
        $this->forgets++;
        unset($this->tokens[$service . ' ' . $keyHash]);

        /** @var Result<null> */
        return Result::success('Forgotten.', LogLevel::Debug);
    }
}
