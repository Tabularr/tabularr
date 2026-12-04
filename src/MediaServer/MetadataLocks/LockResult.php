<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Models\Result;

/** What came of one series, in sentences a person reads. */
final readonly class LockResult
{
    /**
     * @param list<string> $details
     * @param array<string, list<array{text: string, title: string}>> $episodes Episodes left as they are, by why.
     * @param array<string, string> $preview What each item is that a dry run would lock.
     * @param Result<mixed>|null $failure
     * @param string $fields What was done, as "52 titles and 52 summaries".
     */
    public function __construct(
        public LockResultKind $kind,
        public string $summary = '',
        public array $details = [],
        public array $episodes = [],
        public array $preview = [],
        public ?LockRefusal $refusal = null,
        public string $server = '',
        public ?Result $failure = null,
        public string $fields = '',
    ) {}

    /** @param Result<mixed> $failure */
    public static function failed(Result $failure): self
    {
        return new self(LockResultKind::Failed, failure: $failure);
    }

    /** @param list<string> $details */
    public static function refused(LockRefusal $refusal, array $details = [], string $server = ''): self
    {
        return new self(LockResultKind::Refused, details: $details, refusal: $refusal, server: $server);
    }
}
