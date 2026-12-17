<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * The cues a person settled by hand in Edit Subtitles, which a run of Clean or Fix leaves as the
 * person left them.
 *
 * `$edits` holds the text a person wrote for a cue, keyed by the cue's identity, which is its start
 * millisecond and the hash of the text the source wrote, as `CleanCueIdentity` gives it. `$undone`
 * holds the changes of Fix a person left out, each as the identities of the source cues the change
 * took, because a merge takes several. Both are the person's word: a cue either names stays as the
 * person left it, whatever the options of a run.
 */
final readonly class CueHolds
{
    /**
     * @param array<string, string> $edits the text of each edited cue, by identity
     * @param list<list<string>> $undone the source cues of each change left out, by identity
     */
    public function __construct(
        public array $edits = [],
        public array $undone = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->edits === [] && $this->undone === [];
    }

    /**
     * The text each held cue is written with: the person's text for an edited cue, and null for
     * a cue of a change left out, which keeps the text its source wrote.
     *
     * @return array<string, string|null>
     */
    public function held(): array
    {
        $held = [];
        foreach ($this->undone as $change) {
            foreach ($change as $identity) {
                $held[$identity] = null;
            }
        }
        foreach ($this->edits as $identity => $text) {
            $held[$identity] = $text;
        }

        return $held;
    }

    /** Whether a person left out the change that took the cue with this identity. */
    public function isUndone(string $identity): bool
    {
        foreach ($this->undone as $change) {
            if (in_array($identity, $change, true)) {
                return true;
            }
        }

        return false;
    }

    /** The identity a cue of a subtitle is held by, as `CleanCueIdentity` gives it for the line it was read from. */
    public static function identity(Cue $cue): string
    {
        return $cue->startMs . ':' . hash('sha256', $cue->markup);
    }
}
