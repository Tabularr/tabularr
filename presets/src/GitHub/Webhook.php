<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use JsonException;
use PresetSite\Http\WebRequest;
use SensitiveParameter;

/**
 * Reads GitHub's message that a person took back their permission.
 *
 * GitHub sends it to every App. A message without the App's own signature is not read.
 */
final readonly class Webhook
{
    private const string EVENT = 'github_app_authorization';

    public function __construct(
        #[SensitiveParameter]
        private string $secret,
    ) {}

    public function isSigned(WebRequest $request): bool
    {
        return $request->body !== '' && hash_equals('sha256=' . hash_hmac('sha256', $request->body, $this->secret), $request->header('x-hub-signature-256'));
    }

    /** The number of the account that took back its permission, or null for any other message. */
    public function revoked(WebRequest $request): ?int
    {
        if ($request->header('x-github-event') !== self::EVENT) {
            return null;
        }
        try {
            $data = json_decode($request->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $sender = is_array($data) && ($data['action'] ?? null) === 'revoked' ? $data['sender'] ?? null : null;
        $id     = is_array($sender) ? $sender['id'] ?? null : null;

        return is_int($id) && $id > 0 ? $id : null;
    }
}
