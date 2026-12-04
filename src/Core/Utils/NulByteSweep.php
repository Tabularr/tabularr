<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Models\Result;

/**
 * A value Tabularr takes in from outside, with every text that holds a NUL byte left out, and the
 * refusal of each one, so the reader keeps the rest and logs what was left out.
 *
 * No path, file name, or other text that a person, a file, or another program hands Tabularr
 * holds a NUL byte honestly, and a path that holds one names no file, as
 * {@see PathNormalizer::holdsNulByte()} says. A request, the JSON inside it, and an imported file
 * are swept here where they come in, so neither database ever stores such a text and no read of a
 * stored path needs a check of its own. A text in a list is left out of the list, which keeps its
 * order and is numbered again, and a text in a map is left out with its key. A key that holds the
 * byte is left out with its value. Each refusal is {@see PathNormalizer::refuseNulByte()}'s failed
 * Result at Warning, and names where the text was, as `files[0][path]`.
 *
 * A value that holds no such text is answered as it was given, without a copy, because a request
 * can carry the ids of a whole library.
 */
final readonly class NulByteSweep
{
    /**
     * @param list<Result<string>> $refusals
     * @param list<string> $places Where each text left out was, as `files[0][path]`, in the order
     *                             of the refusals, and empty for a text at the root.
     */
    private function __construct(
        public mixed $value,
        public array $refusals,
        public array $places = [],
    ) {}

    /**
     * Sweeps `$value`, a string, a list or a map of them, or an object a JSON decode made.
     * `$whose` names where the value came from as a sentence starts it, such as "A field of the
     * request POST /ui/upload", and each refusal adds where in the value the text was. A string
     * that holds the byte at the root is answered as null.
     */
    public static function of(mixed $value, string $whose): self
    {
        if (!self::holdsAny($value)) {
            return new self($value, []);
        }
        $refusals = [];
        $places = [];
        $kept = self::without($value, $whose, '', $refusals, $places);

        return new self($kept === self::class ? null : $kept, $refusals, $places);
    }

    /** Whether nothing was left out. */
    public function isClean(): bool
    {
        return $this->refusals === [];
    }

    /** Whether a text anywhere in `$value`, a key included, holds a NUL byte. */
    private static function holdsAny(mixed $value): bool
    {
        if (is_string($value)) {
            return PathNormalizer::holdsNulByte($value);
        }
        if (!is_array($value) && !$value instanceof \stdClass) {
            return false;
        }
        foreach ((array) $value as $key => $item) {
            if ((is_string($key) && PathNormalizer::holdsNulByte($key)) || ((is_string($item) || is_array($item) || $item instanceof \stdClass) && self::holdsAny($item))) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$value` without its texts that hold the byte, or this class's name for a text that is left
     * out itself, which no text a reader keeps can be, because it holds no NUL byte to be left out.
     *
     * @param list<Result<string>> $refusals
     * @param list<string> $places
     */
    private static function without(mixed $value, string $whose, string $at, array &$refusals, array &$places): mixed
    {
        if (is_string($value)) {
            $refused = PathNormalizer::refuseNulByte($value, self::where($whose, $at));
            if ($refused->isSuccess()) {
                return $value;
            }
            $refusals[] = $refused;
            $places[] = $at;

            return self::class;
        }
        if ($value instanceof \stdClass) {
            $kept = new \stdClass();
            foreach (self::withoutEach(get_object_vars($value), $whose, $at, $refusals, $places) as $key => $item) {
                $kept->{$key} = $item;
            }

            return $kept;
        }
        if (!is_array($value)) {
            return $value;
        }
        $kept = self::withoutEach($value, $whose, $at, $refusals, $places);

        return array_is_list($value) ? array_values($kept) : $kept;
    }

    /**
     * @param array<array-key, mixed> $items
     * @param list<Result<string>> $refusals
     * @param list<string> $places
     * @return array<array-key, mixed>
     */
    private static function withoutEach(array $items, string $whose, string $at, array &$refusals, array &$places): array
    {
        $kept = [];
        foreach ($items as $key => $item) {
            $here = $at === '' ? (string) $key : $at . '[' . $key . ']';
            if (is_string($key) && PathNormalizer::holdsNulByte($key)) {
                $refusals[] = PathNormalizer::refuseNulByte($key, 'The name of ' . lcfirst(self::where($whose, $at)));
                $places[] = str_replace("\0", '\0', $here);

                continue;
            }
            $swept = self::without($item, $whose, $here, $refusals, $places);
            if ($swept !== self::class) {
                $kept[$key] = $swept;
            }
        }

        return $kept;
    }

    private static function where(string $whose, string $at): string
    {
        return $at === '' ? $whose : $whose . ' at `' . str_replace("\0", '\0', $at) . '`';
    }
}
