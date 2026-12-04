<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/** The evidence that tied a subtitle file to its video, with the text that proved it. */
final readonly class MatchEvidence
{
    public function __construct(
        public MatchEvidenceKind $kind,
        public string $text = '',
    ) {}

    /** Whether the file's name follows its video's name, which is what media servers read. */
    public function followsVideoName(): bool
    {
        return $this->kind === MatchEvidenceKind::ExactStem;
    }

    /** The evidence as a user reads it, such as "S01E04 in the name". */
    public function label(): string
    {
        return match ($this->kind) {
            MatchEvidenceKind::ExactStem => 'Same name as the video',
            MatchEvidenceKind::UserPlacement => 'Placed by you',
            default => $this->text . ' in the name',
        };
    }
}
