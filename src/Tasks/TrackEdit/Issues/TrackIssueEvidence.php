<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Keeps machine-readable facts and supporting track identities. */
final readonly class TrackIssueEvidence
{
    /**
     * @param array<string,int|float|string|bool|null> $facts
     * @param list<TrackIssueRef> $references
     */
    public function __construct(public array $facts = [], public array $references = []) {}

    /** @return array{facts:array<string,int|float|string|bool|null>,references:list<array{uid:?string,stream_kind:string,source_stream_order:int}>} */
    public function toArray(): array
    {
        $facts = $this->facts;
        ksort($facts);
        return ['facts' => $facts, 'references' => array_map(static fn(TrackIssueRef $ref): array => $ref->toArray(), $this->references)];
    }
}
