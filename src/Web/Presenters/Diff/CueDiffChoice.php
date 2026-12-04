<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * The Keep, Remove or Undo a row offers for one cue, named by the identity the choice sends.
 * `$chosen` says a choice is already made, which the row shows.
 */
final readonly class CueDiffChoice
{
    public const string KEEP = 'keep';
    public const string REMOVE = 'remove';
    public const string UNDO = 'undo';

    /** @param ''|'keep'|'remove'|'undo' $offer */
    public function __construct(
        public string $identity,
        public string $offer,
        public bool $chosen,
    ) {}

    /** The button's label, or an empty string when the row offers nothing. */
    public function label(): string
    {
        return match ($this->offer) {
            self::KEEP => 'Keep',
            self::REMOVE => 'Remove',
            self::UNDO => 'Undo',
            default => '',
        };
    }

    /** The choice the button sends: Undo sends none, which clears the choice. */
    public function sends(): string
    {
        return $this->offer === self::UNDO ? '' : $this->offer;
    }
}
