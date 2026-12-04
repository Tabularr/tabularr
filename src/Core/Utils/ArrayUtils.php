<?php

declare(strict_types=1);

namespace App\Core\Utils;

class ArrayUtils
{
    /**
     * Returns true if every element in the array, after trimming, is an empty string.
     *
     * @param array<mixed> $array
     */
    public function isArrayReallyEmpty(array $array): bool
    {
        return array_all($array, fn($value) => trim(Cast::toString($value)) === '');
    }
}
