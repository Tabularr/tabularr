<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Core\Utils\Json;

/** Describes one actionable finding without markup or modal state. */
final readonly class TrackIssue
{
    public string $identity;
    public string $evidenceFingerprint;

    /**
     * @param list<TrackIssueRef> $tracks
     * @param list<TrackIssueSource> $sources
     * @param list<string> $actions
     * @param array<string,string> $labels Output labels such as S2 by track identity. Display only, so outside identity and fingerprint.
     */
    public function __construct(
        public TrackIssueCode $code,
        public ?int $mediaFileId,
        public array $tracks,
        public string $message,
        public TrackIssueEvidence $evidence = new TrackIssueEvidence(),
        public array $sources = [],
        public TrackIssueConfidence $confidence = TrackIssueConfidence::Factual,
        public array $actions = [],
        public string $discriminator = '',
        public array $labels = [],
    ) {
        $keys = array_map(static fn(TrackIssueRef $ref): string => $ref->identity(), $tracks);
        sort($keys);
        $this->identity = $code->value . ':' . ($mediaFileId ?? 'selection') . ':' . implode(',', $keys) . ':' . $discriminator;
        $this->evidenceFingerprint = hash('sha256', (Json::encodeValue($evidence->toArray()) ?? serialize($evidence->toArray())));
    }

    public function scope(): TrackIssueScope
    {
        return $this->mediaFileId === null ? TrackIssueScope::Selection : ($this->tracks === [] ? TrackIssueScope::File : TrackIssueScope::Tracks);
    }
}
