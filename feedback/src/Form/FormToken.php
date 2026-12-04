<?php

declare(strict_types=1);

namespace FeedbackSite\Form;

/**
 * The proof of when this website drew a form, which the form carries in place of a cookie.
 *
 * It holds the time, a random id, and their signature. The id says nothing about the person.
 */
final readonly class FormToken
{
    /** Nobody reads the form and writes a message faster. */
    public const int SHORTEST_SECONDS = 3;

    public const int LONGEST_SECONDS = 86_400;

    private function __construct(
        public int $time,
        public string $id,
        public string $text,
    ) {}

    public static function issue(string $secret, int $now): self
    {
        return self::signed($secret, $now, bin2hex(random_bytes(12)));
    }

    /** The token a form sent, or null when this website did not draw it or drew it over a day ago. */
    public static function read(string $text, string $secret, int $now): ?self
    {
        if (preg_match('/^(\d{1,12})\.([0-9a-f]{24})\.[0-9a-f]{64}$/D', $text, $m) !== 1) {
            return null;
        }
        $token = self::signed($secret, (int) $m[1], $m[2]);
        $age   = $now - $token->time;

        return hash_equals($token->text, $text) && $age >= 0 && $age <= self::LONGEST_SECONDS ? $token : null;
    }

    public function isTooFast(int $now): bool
    {
        return $now - $this->time < self::SHORTEST_SECONDS;
    }

    private static function signed(string $secret, int $time, string $id): self
    {
        return new self($time, $id, $time . '.' . $id . '.' . hash_hmac('sha256', $time . '.' . $id, $secret));
    }
}
