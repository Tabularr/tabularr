<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * The keys an export gives the tags and groups of this library inside a set: a slug of the name,
 * with a number when two names make the same slug. The first name asked for an id decides its key.
 */
final class TagSetKeys
{
    private const int LENGTH = 60;

    /** @var array<string, string> each key by `tag:` or `group:` and the row id */
    private array $keys = [];

    /** @var array<string, true> */
    private array $taken = [];

    public function tag(int $id, string $label): string
    {
        return $this->key('tag:' . $id, $label, 'tag');
    }

    public function group(int $id, string $name): string
    {
        return $this->key('group:' . $id, $name, 'group');
    }

    private function key(string $row, string $name, string $fallback): string
    {
        if (isset($this->keys[$row])) {
            return $this->keys[$row];
        }
        $ascii = (string) preg_replace('~\p{M}~u', '', (string) (normalizer_normalize($name, \Normalizer::FORM_KD) ?: $name));
        $base = rtrim(substr(trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower($ascii)), '-'), 0, self::LENGTH - 4), '-');
        $base = $base === '' ? $fallback : $base;
        $key = $base;
        for ($number = 2; isset($this->taken[$key]); $number++) {
            $key = $base . '-' . $number;
        }
        $this->taken[$key] = true;

        return $this->keys[$row] = $key;
    }
}
