<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\Result;

/** What came of one series, in sentences a person reads. */
final readonly class PlexmatchResult
{
    /**
     * @param list<string> $details
     * @param Result<mixed>|null $failure
     */
    private function __construct(
        public PlexmatchResultKind $kind,
        public string $summary,
        public array $details = [],
        /** The whole file as it is or would be written. */
        public string $file = '',
        public ?PlexmatchRefusal $refusal = null,
        public string $orderName = '',
        public ?Result $failure = null,
        /** Why a refusal for want of a line found none, see {@see PlexmatchPlan::noLine()}. */
        public ?PlexmatchNoLine $noLine = null,
    ) {}

    public static function refused(PlexmatchRefusal $refusal, string $orderName = ''): self
    {
        return new self(PlexmatchResultKind::Refused, '', refusal: $refusal, orderName: $orderName);
    }

    /** @param list<string> $details */
    public static function would(string $summary, array $details, string $file = ''): self
    {
        return new self(PlexmatchResultKind::Would, $summary, $details, $file);
    }

    /** @param list<string> $details */
    public static function done(string $summary, array $details, string $file = ''): self
    {
        return new self(PlexmatchResultKind::Done, $summary, $details, $file);
    }

    /** @param Result<mixed> $failure */
    public static function failed(Result $failure): self
    {
        return new self(PlexmatchResultKind::Failed, $failure->getMessage(), failure: $failure);
    }

    /** @param Result<mixed> $why The caller's own answer, which it gives back as it is. */
    public static function held(Result $why): self
    {
        return new self(PlexmatchResultKind::Held, '', failure: $why);
    }

    /** @param list<string> $details */
    public function withDetails(array $details): self
    {
        return new self($this->kind, $this->summary, [...$this->details, ...$details], $this->file, $this->refusal, $this->orderName, $this->failure, $this->noLine);
    }

    public function withNoLine(?PlexmatchNoLine $noLine): self
    {
        return new self($this->kind, $this->summary, $this->details, $this->file, $this->refusal, $this->orderName, $this->failure, $noLine);
    }
}
