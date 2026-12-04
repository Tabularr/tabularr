<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Database\Database;
use PresetSite\Host\HostConfig;
use SensitiveParameter;

/**
 * The signed-in browsers. The database holds a hash of each session's random value, so whoever reads
 * the table can sign in as nobody.
 */
final readonly class Sessions
{
    public const int SECONDS = 30 * 86_400;

    /** The operator can decide about other people's presets, so the operator's session is shorter. */
    public const int OPERATOR_SECONDS = 12 * 3_600;

    public function __construct(
        private Database $database,
        private HostConfig $config,
        private int $now,
    ) {}

    /** The session of a cookie, or null when there is none or it has ended. */
    public function find(#[SensitiveParameter] string $token): ?Session
    {
        $row = $this->database->row(
            'SELECT s.signed_in_at, s.expires_at, p.github_id, p.login, p.github_since, p.first_day, p.last_day
             FROM sessions s JOIN people p ON p.github_id = s.person WHERE s.token_hash = ? AND s.expires_at > ?',
            [self::hash($token), self::time($this->now)],
        );
        if ($row === null) {
            return null;
        }
        $person  = Person::fromRow($row);
        $isOperator = $person->id === $this->config->operator;

        // Closing the site signs everyone else out at once.
        return $isOperator || $this->config->open
            ? new Session($token, $person, self::seconds($row['signed_in_at'] ?? ''), self::seconds($row['expires_at'] ?? ''), $isOperator)
            : null;
    }

    /** Starts a session for a person and answers its cookie's value. */
    public function start(int $person): string
    {
        $token = bin2hex(random_bytes(32));
        $this->database->change(
            'INSERT INTO sessions (token_hash, person, signed_in_at, expires_at) VALUES (?, ?, ?, ?)',
            [self::hash($token), $person, self::time($this->now), self::time($this->now + $this->secondsFor($person))],
        );

        return $token;
    }

    /** How long a session of a person lasts. */
    public function secondsFor(int $person): int
    {
        return $person === $this->config->operator ? self::OPERATOR_SECONDS : self::SECONDS;
    }

    public function end(#[SensitiveParameter] string $token): void
    {
        $this->database->change('DELETE FROM sessions WHERE token_hash = ?', [self::hash($token)]);
    }

    /** Signs a person out of every browser. */
    public function endAll(int $person): int
    {
        return $this->database->change('DELETE FROM sessions WHERE person = ?', [$person]);
    }

    /**
     * Signs a person out of every browser they signed in on more than `$seconds` ago, and leaves a
     * newer session. GitHub's message that a person took back their permission uses it, because the
     * sign-in itself deletes the person's grant of the App, and a message GitHub may send about that
     * arrives within seconds of the session it would otherwise end.
     */
    public function endAllOlderThan(int $person, int $seconds): int
    {
        return $this->database->change('DELETE FROM sessions WHERE person = ? AND signed_in_at < ?', [$person, self::time($this->now - $seconds)]);
    }

    public function deleteEnded(): int
    {
        return $this->database->change('DELETE FROM sessions WHERE expires_at <= ?', [self::time($this->now)]);
    }

    /**
     * Every session of a person, by when it began.
     *
     * @return list<array{signed_in_at: string, expires_at: string}>
     */
    public function of(int $person): array
    {
        return array_map(
            static fn(array $row): array => ['signed_in_at' => (string) ($row['signed_in_at'] ?? ''), 'expires_at' => (string) ($row['expires_at'] ?? '')],
            $this->database->rows('SELECT signed_in_at, expires_at FROM sessions WHERE person = ? AND expires_at > ? ORDER BY signed_in_at', [$person, self::time($this->now)]),
        );
    }

    private static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private static function time(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $seconds);
    }

    private static function seconds(string|int|null $time): int
    {
        return (int) strtotime($time . ' UTC');
    }
}
