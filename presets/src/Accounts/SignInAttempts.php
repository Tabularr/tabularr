<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Database\Database;
use SensitiveParameter;

/**
 * The sign-ins under way. Each has a state that counts once, in the browser that started it, and
 * within ten minutes. The database holds hashes alone.
 *
 * The PKCE verifier is made from the browser's own secret and the state, so it is stored nowhere.
 */
final readonly class SignInAttempts
{
    public const int SECONDS = 600;

    public function __construct(
        private Database $database,
        private int $now,
    ) {}

    /** Starts a sign-in in a browser, to lead to a path of this site, and answers its state. */
    public function start(#[SensitiveParameter] string $browser, string $leadsTo): string
    {
        $this->deleteEnded();
        $state = bin2hex(random_bytes(32));
        $this->database->change('INSERT INTO sign_ins (state_hash, browser_hash, expires_at, leads_to) VALUES (?, ?, ?, ?)', [hash('sha256', $state), hash('sha256', $browser), gmdate('Y-m-d H:i:s', $this->now + self::SECONDS), $leadsTo]);

        return $state;
    }

    /** Uses a state up, and answers where its sign-in leads, or null when it was not this browser's or counts no more. */
    public function finish(#[SensitiveParameter] string $browser, #[SensitiveParameter] string $state): ?string
    {
        if ($browser === '' || preg_match('/^[0-9a-f]{64}$/D', $state) !== 1) {
            return null;
        }
        $stateHash = hash('sha256', $state);

        // The row stays locked until it is deleted, so a second request with the same state finds it gone.
        return $this->database->together(function () use ($stateHash, $browser): ?string {
            $row = $this->database->row('SELECT leads_to FROM sign_ins WHERE state_hash = ? AND browser_hash = ? AND expires_at > ? FOR UPDATE', [$stateHash, hash('sha256', $browser), gmdate('Y-m-d H:i:s', $this->now)]);

            return $row !== null && $this->database->change('DELETE FROM sign_ins WHERE state_hash = ?', [$stateHash]) === 1 ? (string) $row['leads_to'] : null;
        });
    }

    public function deleteEnded(): void
    {
        $this->database->change('DELETE FROM sign_ins WHERE expires_at <= ?', [gmdate('Y-m-d H:i:s', $this->now)]);
    }

    /** The value that proves to GitHub who started the sign-in, of 43 characters. */
    public static function verifier(#[SensitiveParameter] string $browser, #[SensitiveParameter] string $state): string
    {
        return self::base64Url(hash_hmac('sha256', 'verifier.' . $state, $browser, true));
    }

    /** What GitHub is told at the start of the verifier it is told at the end. */
    public static function challenge(#[SensitiveParameter] string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
