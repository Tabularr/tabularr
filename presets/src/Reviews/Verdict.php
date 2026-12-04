<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Http\WebRequest;

/**
 * A reason with the note to the author, as a reviewer's form sends them.
 */
final readonly class Verdict
{
    public const string REASON = 'reason';
    public const string NOTE = 'note';

    /** How many characters a note takes. */
    public const int LENGTH = 500;

    public function __construct(
        public ?Reason $reason,
        public string $note = '',
    ) {}

    public static function fromRequest(WebRequest $request): self
    {
        $reason = Reason::tryFrom($request->field(self::REASON));
        $note   = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', mb_scrub($request->field(self::NOTE), 'UTF-8')));

        return new self(in_array($reason, Reason::choices(), true) ? $reason : null, $note);
    }

    /** What is missing, or null. */
    public function problem(): ?string
    {
        return match (true) {
            $this->reason === null                                => 'Choose a reason.',
            mb_strlen($this->note, 'UTF-8') > self::LENGTH        => 'A note takes at most ' . self::LENGTH . ' characters.',
            $this->reason === Reason::Other && $this->note === '' => 'Say the reason in the note.',
            default                                               => null,
        };
    }
}
