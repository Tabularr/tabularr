<?php

declare(strict_types=1);

namespace App\Core\Utils {
    /** Allowed: the authority makes the choice. */
    final class CountFormatter
    {
        public static function noun(int $count, string $singular, string $plural): string
        {
            return $count === 1 ? $singular : $plural;
        }
    }
}

namespace App\Web\Presenters\Fixture {
    /** Allowed: a verb or a pronoun agrees with a count, and a flag that answers 1 is no count. */
    final class NotACountedNoun
    {
        public function verb(int $n): string
        {
            return $n === 1 ? 'is' : 'are';
        }

        public function pronoun(int $n): string
        {
            return $n === 1 ? 'it' : 'them';
        }

        public function flag(string $name, string $single, string $many): string
        {
            return preg_match('/x/', $name) === 1 ? $single . 's' : $single;
        }

        public function otherValues(int $n, string $path, string $label): string
        {
            return $n === 1 ? $path : $label;
        }
    }
}
