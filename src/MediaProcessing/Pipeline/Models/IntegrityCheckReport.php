<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * What an integrity check saw in one file.
 *
 * The check stops at the first error that counts, so a damaged file reports one error.
 * Ignored lines are counted, and the first few are kept so a reader can judge them.
 */
final readonly class IntegrityCheckReport
{
    /** How many ignored lines a report keeps. */
    public const int IGNORED_SAMPLE_LIMIT = 3;

    /**
     * @param list<string> $errors
     * @param list<string> $ignoredSamples
     */
    public function __construct(
        public array $errors = [],
        public int $ignoredCount = 0,
        public array $ignoredSamples = [],
        public ?float $decodedSeconds = null,
        public ?float $durationSeconds = null,
    ) {}

    /** A report for a file the timeline already showed as damaged, before any decode. */
    public static function damaged(string $error, ?float $durationSeconds = null): self
    {
        return new self(errors: [$error], durationSeconds: $durationSeconds);
    }

    public function isDamaged(): bool
    {
        return $this->errors !== [];
    }

    public function firstError(): ?string
    {
        return $this->errors[0] ?? null;
    }
}
