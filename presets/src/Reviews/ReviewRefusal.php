<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * Why a decision was not taken.
 */
enum ReviewRefusal
{
    case Changed;
    case NothingPublic;
    case Yourself;
    case Nobody;
    case Unseen;

    public function sentence(): string
    {
        return match ($this) {
            self::Changed       => 'It is not what that page showed any more. Someone decided it, or its author withdrew or replaced it.',
            self::NothingPublic => 'Nothing of it is public any more, so there is nothing to remove.',
            self::Yourself      => 'This is your own account.',
            self::Nobody        => 'There is no such account any more, or that was done already.',
            self::Unseen        => 'The release has not seen every preset yet. The hourly job goes on with it.',
        };
    }
}
