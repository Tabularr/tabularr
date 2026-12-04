<?php

declare(strict_types=1);

namespace App\Config\Automatic;

/**
 * A setting the app derived for this machine, together with the one sentence that says
 * where the number came from.
 *
 * The derivation is not decoration. An automatic setting showing only its outcome is
 * indistinguishable from a hardcoded one. The user cannot tell whether a value was reasoned
 * about or guessed, cannot predict what it would become on a different machine, and has no
 * way to judge whether overriding it is sensible. Carrying the reasoning alongside the
 * value is what makes Automatic a decision the user can audit rather than one they have to
 * trust.
 *
 * Both fields are display-safe plain text: they are escaped at the view like any other
 * string, and they never contain a path, a hostname or anything else install-identifying.
 */
final readonly class AutomaticValue
{
    /**
     * @param string $value      the resolved value, in the same string form the store holds
     *                           it, so a caller can hand it straight back to a setting
     *                           reader without knowing whether the key is an int or a string
     * @param string $derivation one short sentence, such as 32 CPU cores halved and capped
     *                           at 8. It is never empty, because a derivation nobody can
     *                           state is a magic number.
     */
    public function __construct(
        public string $value,
        public string $derivation,
    ) {}

    /** The resolved value as an int, for the int-typed keys. */
    public function asInt(): int
    {
        return (int) $this->value;
    }
}
