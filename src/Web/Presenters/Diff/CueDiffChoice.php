<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * The Keep, Remove, Undo or Redo a row offers, named by the identity the choice sends.
 * `$chosen` says a choice is already made, which the row shows.
 *
 * `$subject` says what the choice sets: a Keep or Remove choice of a Clean cue, a cue a person
 * edited, which Undo puts back as the run makes it, or a change of a Fix, which Undo leaves out
 * and Redo brings back. A change names the identities of all its source cues, a space apart.
 */
final readonly class CueDiffChoice
{
    public const string KEEP = 'keep';
    public const string REMOVE = 'remove';
    public const string UNDO = 'undo';
    public const string REDO = 'redo';

    public const string LINE = 'line';
    public const string EDIT = 'edit';
    public const string CHANGE = 'change';

    /**
     * @param ''|'keep'|'remove'|'undo'|'redo' $offer
     * @param 'line'|'edit'|'change' $subject
     */
    public function __construct(
        public string $identity,
        public string $offer,
        public bool $chosen,
        public string $subject = self::LINE,
    ) {}

    /** The button's label, or an empty string when the row offers nothing. */
    public function label(): string
    {
        return match ($this->offer) {
            self::KEEP => 'Keep',
            self::REMOVE => 'Remove',
            self::UNDO => 'Undo',
            self::REDO => 'Redo',
            default => '',
        };
    }

    /**
     * The choice the button sends. Undo of a Keep, a Remove or an edit sends none, which clears
     * it, Undo of a change sends `undo`, which leaves the change out, and Redo sends none, which
     * brings it back.
     */
    public function sends(): string
    {
        return match (true) {
            $this->subject === self::CHANGE && $this->offer === self::UNDO => self::UNDO,
            $this->offer === self::UNDO, $this->offer === self::REDO => '',
            default => $this->offer,
        };
    }
}
