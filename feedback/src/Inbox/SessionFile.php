<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use SensitiveParameter;

/**
 * The sign-ins already used and the operator's sessions, in one file of the state folder. It holds
 * hashes alone, so whoever reads it can sign in as nobody.
 *
 * A state names when it ends and is signed with the secret of the browser that started it, so starting
 * a sign-in writes nothing, and no number of sign-ins that others start can push out the operator's. A
 * state counts once, in that browser, for ten minutes, and the file remembers each one used until it
 * ends. A session lasts 12 hours and names the GitHub id it was made for, so a config that names
 * another operator ends it.
 *
 * @phpstan-type Used array<string, int>
 * @phpstan-type Sessions array<string, array{person: int, until: int}>
 * @phpstan-type State array{used: Used, sessions: Sessions}
 */
final readonly class SessionFile
{
    public const int SIGN_IN_SECONDS = 600;

    public const int SESSION_SECONDS = 12 * 3_600;

    /**
     * The used states the file remembers at once, the newest. One pushed out was signed for a browser
     * whose cookie ended with its use, and GitHub takes each code once, so it signs nobody in again.
     */
    public const int MOST_USED = 200;

    /** The operator's browsers signed in at once. */
    public const int MOST_SESSIONS = 5;

    /** The file in the state folder that holds the sign-ins, which the upload checks is not served. */
    public const string FILE = 'inbox.json';

    private const string LOCK = 'inbox.lock';

    /**
     * @param string $folder The state folder, outside the web root. It is made when missing.
     */
    public function __construct(
        private string $folder,
        private int $now,
    ) {}

    /**
     * Starts a sign-in in a browser, and answers its state, or null when the file cannot be kept. The
     * state is 64 hexadecimal characters: when it ends, a random part, and the browser's signature.
     */
    public function startSignIn(#[SensitiveParameter] string $browser): ?string
    {
        // Nothing is written, but a sign-in that could not be finished is not started.
        if ($this->change(static fn(array $file): array => [$file, true]) === null) {
            return null;
        }
        $head = sprintf('%08x', $this->now + self::SIGN_IN_SECONDS) . bin2hex(random_bytes(12));

        return $head . self::signature($browser, $head);
    }

    /** Uses a state up, and answers whether it was this browser's, unused, and still counted. */
    public function finishSignIn(#[SensitiveParameter] string $browser, #[SensitiveParameter] string $state): bool
    {
        if ($browser === '' || preg_match('/^([0-9a-f]{8})[0-9a-f]{24}([0-9a-f]{32})$/D', $state, $part) !== 1) {
            return false;
        }
        $until = (int) hexdec($part[1]);
        if ($until <= $this->now || $until > $this->now + self::SIGN_IN_SECONDS || !hash_equals(self::signature($browser, substr($state, 0, 32)), $part[2])) {
            return false;
        }

        return $this->change(static function (array $file) use ($state, $until): array {
            $key = self::hash($state);
            if (isset($file['used'][$key])) {
                return [$file, false];
            }
            $file['used'][$key] = $until;
            arsort($file['used']);
            $file['used'] = array_slice($file['used'], 0, self::MOST_USED, true);

            return [$file, true];
        }) ?? false;
    }

    /** Starts a session of a person, ends the one the browser had, and answers its cookie's value. */
    public function startSession(int $person, #[SensitiveParameter] string $before): ?string
    {
        $token = bin2hex(random_bytes(32));

        return $this->change(function (array $file) use ($person, $before, $token): array {
            unset($file['sessions'][self::hash($before)]);
            $file['sessions'][self::hash($token)] = ['person' => $person, 'until' => $this->now + self::SESSION_SECONDS];
            uasort($file['sessions'], static fn(array $a, array $b): int => $b['until'] <=> $a['until']);
            $file['sessions'] = array_slice($file['sessions'], 0, self::MOST_SESSIONS, true);

            return [$file, $token];
        });
    }

    /** When the session of a cookie ends, or null when it is not one of this person's or has ended. */
    public function sessionEnds(#[SensitiveParameter] string $token, int $person): ?int
    {
        if ($token === '') {
            return null;
        }
        $session = $this->read()['sessions'][self::hash($token)] ?? null;

        return $session !== null && $session['person'] === $person && $session['until'] > $this->now ? $session['until'] : null;
    }

    public function endSession(#[SensitiveParameter] string $token): void
    {
        $this->change(static function (array $file) use ($token): array {
            unset($file['sessions'][self::hash($token)]);

            return [$file, true];
        });
    }

    /**
     * What the file holds now, without what has ended.
     *
     * @return State
     */
    private function read(): array
    {
        $path = $this->folder . '/' . self::FILE;

        return $this->current(self::parse(is_file($path) ? (string) @file_get_contents($path) : ''));
    }

    /**
     * Changes the file under a lock and returns what the change gives, or null when the file cannot be
     * locked or written. The new text takes the file's place whole, so a cut-off write changes nothing.
     *
     * @template T
     * @param callable(State): array{State, T} $change
     * @return T|null
     */
    private function change(callable $change): mixed
    {
        if (!is_dir($this->folder) && !@mkdir($this->folder, 0o700, true) && !is_dir($this->folder)) {
            return null;
        }
        $lock = @fopen($this->folder . '/' . self::LOCK, 'c');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return null;
            }
            $path            = $this->folder . '/' . self::FILE;
            $before          = is_file($path) ? (string) @file_get_contents($path) : '';
            [$after, $gives] = $change($this->current(self::parse($before)));
            $text            = json_encode($after, JSON_THROW_ON_ERROR);
            $written         = $text === $before
                || (@file_put_contents($path . '.new', $text) === strlen($text) && @rename($path . '.new', $path));

            return $written ? $gives : null;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param State $file
     * @return State
     */
    private function current(array $file): array
    {
        return [
            'used'     => array_filter($file['used'], fn(int $until): bool => $until > $this->now),
            'sessions' => array_filter($file['sessions'], fn(array $entry): bool => $entry['until'] > $this->now),
        ];
    }

    /**
     * The file's text as its state. What is not as this class writes it is left out, so a damaged file
     * signs nobody in.
     *
     * @return State
     */
    private static function parse(string $text): array
    {
        $data  = json_decode($text, true);
        $data  = is_array($data) ? $data : [];
        $state = ['used' => [], 'sessions' => []];
        foreach (is_array($data['used'] ?? null) ? $data['used'] : [] as $key => $until) {
            if (is_string($key) && is_int($until)) {
                $state['used'][$key] = $until;
            }
        }
        foreach (is_array($data['sessions'] ?? null) ? $data['sessions'] : [] as $key => $entry) {
            if (is_string($key) && is_array($entry) && is_int($entry['person'] ?? null) && is_int($entry['until'] ?? null)) {
                $state['sessions'][$key] = ['person' => $entry['person'], 'until' => $entry['until']];
            }
        }

        return $state;
    }

    /** What only the browser's own secret signs a state with, of 32 characters. */
    private static function signature(#[SensitiveParameter] string $browser, string $head): string
    {
        return substr(hash_hmac('sha256', 'state.' . $head, $browser), 0, 32);
    }

    private static function hash(#[SensitiveParameter] string $value): string
    {
        return hash('sha256', $value);
    }
}
